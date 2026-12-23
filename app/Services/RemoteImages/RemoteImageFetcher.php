<?php

namespace App\Services\RemoteImages;

use DOMDocument;
use DOMElement;
use finfo;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Mengambil logo dari URL yang ditempel user: langsung ke gambarnya, atau
 * halaman website yang ikonnya dicari.
 *
 * URL-nya dari user dan server ini satu jaringan dengan database, Redis, dan
 * layanan internal lain, jadi setiap permintaan (termasuk tiap redirect dan
 * ikon yang disebut halaman) harus:
 * - http/https di port standar, ke nama domain — bukan alamat IP;
 * - menuju IP publik, dan koneksinya dikunci ke IP yang sudah diperiksa itu
 *   supaya DNS yang berubah di antara keduanya tidak bisa membelokkannya.
 */
class RemoteImageFetcher
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    private const MAX_REDIRECTS = 4;

    private const MAX_CANDIDATES = 4;

    /** Batas waktu total, supaya satu permintaan tidak menahan worker PHP. */
    private const TIME_BUDGET = 15.0;

    private const IMAGE_TYPES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/bmp',
        'image/x-icon',
        'image/vnd.microsoft.icon',
        'image/svg+xml',
    ];

    private float $deadline = 0.0;

    public function __construct(private readonly HostResolver $hosts) {}

    /**
     * @return array{mime: string, body: string}
     *
     * @throws RemoteImageException
     */
    public function fetch(string $url): array
    {
        $this->deadline = microtime(true) + self::TIME_BUDGET;

        $url = trim($url);

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) !== 1) {
            $url = 'https://'.$url;
        }

        $failure = null;
        $finalUrl = $url;
        $candidates = [];

        try {
            [$response, $finalUrl] = $this->get($url);

            if (($image = $this->asImage($response->body())) !== null) {
                return $image;
            }

            $candidates = $this->iconLinks($response->body(), $finalUrl);
        } catch (RemoteImageException $exception) {
            // Halamannya menolak atau terlalu besar; ikon standarnya mungkin
            // tetap bisa diambil.
            $failure = $exception;
        }

        $candidates = array_slice($candidates, 0, self::MAX_CANDIDATES);
        $candidates[] = (string) UriResolver::resolve($this->uri($finalUrl), new Uri('/favicon.ico'));

        foreach (array_unique($candidates) as $candidate) {
            try {
                [$response] = $this->get($candidate);

                if (($image = $this->asImage($response->body())) !== null) {
                    return $image;
                }
            } catch (RemoteImageException) {
                continue;
            }
        }

        throw $failure ?? new RemoteImageException(__('Logo tidak ditemukan di alamat itu. Coba tempel URL gambarnya langsung.'));
    }

    /**
     * @return array{0: Response, 1: string} respons dan URL akhirnya
     */
    private function get(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $uri = $this->uri($url);
            $response = $this->send($uri);

            if ($response->redirect() && $response->header('Location') !== '') {
                try {
                    $url = (string) UriResolver::resolve($uri, new Uri($response->header('Location')));
                } catch (Throwable) {
                    break;
                }

                continue;
            }

            if (! $response->successful()) {
                throw new RemoteImageException(__('Situs itu menolak permintaan (kode :kode). Coba unggah logonya.', [
                    'kode' => $response->status(),
                ]));
            }

            return [$response, $url];
        }

        throw new RemoteImageException(__('Alamat itu terlalu banyak dialihkan.'));
    }

    private function send(Uri $uri): Response
    {
        $host = $uri->getHost();
        $port = $uri->getScheme() === 'https' ? 443 : 80;
        $ip = $this->publicAddress($host);
        $remaining = $this->deadline - microtime(true);

        if ($remaining <= 0.5) {
            throw new RemoteImageException(__('Situs itu terlalu lama merespons.'));
        }

        try {
            return Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (compatible; LogoFetcher/1.0)',
                'Accept' => 'text/html,image/*;q=0.9,*/*;q=0.5',
                'Accept-Encoding' => 'identity',
            ])
                ->connectTimeout(4)
                ->timeout((int) ceil(min(6, $remaining)))
                ->withOptions([
                    'allow_redirects' => false,
                    'decode_content' => false,
                    'proxy' => '',
                    'progress' => static function (int|float $total, int|float $received): void {
                        if ($total > self::MAX_BYTES || $received > self::MAX_BYTES) {
                            throw new RemoteImageException(__('Berkas di alamat itu terlalu besar (maksimal 2 MB).'));
                        }
                    },
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                ])
                ->get((string) $uri);
        } catch (RemoteImageException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $exception->getPrevious() instanceof RemoteImageException
                ? $exception->getPrevious()
                : new RemoteImageException(__('Situs itu tidak bisa dihubungi.'), 0, $exception);
        }
    }

    /**
     * Uraikan & periksa bentuk URL.
     */
    private function uri(string $url): Uri
    {
        try {
            $uri = new Uri($url);
        } catch (Throwable) {
            throw new RemoteImageException(__('Alamat URL tidak valid.'));
        }

        $host = rtrim($uri->getHost(), '.');
        $host = $host === '' ? '' : (string) idn_to_ascii($host);

        // Akhiran wajib diawali huruf: ini menolak semua bentuk alamat IP,
        // termasuk 2130706433 dan 0x7f.1 yang diterjemahkan curl sendiri.
        if (! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getPort() !== null
            || $uri->getUserInfo() !== ''
            || preg_match('/^([a-z0-9_-]+\.)+[a-z][a-z0-9-]+$/i', $host) !== 1) {
            throw new RemoteImageException(__('Alamat URL tidak valid.'));
        }

        return $uri->withHost($host)->withFragment('');
    }

    private function publicAddress(string $host): string
    {
        $addresses = $this->hosts->resolve($host);

        if ($addresses === []) {
            throw new RemoteImageException(__('Situs itu tidak ditemukan.'));
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new RemoteImageException(__('Alamat URL tidak diizinkan.'));
            }
        }

        return $addresses[0];
    }

    private function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Rentang khusus yang tidak dicakup filter PHP: CGNAT, penugasan IETF,
        // dokumentasi, uji jaringan, dan multicast.
        $value = ip2long($address);

        foreach ([
            ['100.64.0.0', 10], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24],
            ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4],
        ] as [$network, $bits]) {
            if (($value >> (32 - $bits)) === (ip2long($network) >> (32 - $bits))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Jenis berkas ditentukan dari isinya, bukan dari header situsnya.
     *
     * @return array{mime: string, body: string}|null
     */
    private function asImage(string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($body);

        // SVG tanpa deklarasi XML sering terbaca sebagai teks biasa.
        if (in_array($mime, ['text/plain', 'text/xml', 'application/xml', 'text/html'], true)
            && preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/is', $body) === 1) {
            $mime = 'image/svg+xml';
        }

        return in_array($mime, self::IMAGE_TYPES, true) ? ['mime' => $mime, 'body' => $body] : null;
    }

    /**
     * Ikon yang disebut halaman, dari yang paling layak jadi logo.
     *
     * @return array<int, string>
     */
    private function iconLinks(string $html, string $pageUrl): array
    {
        if ($html === '') {
            return [];
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $base = $this->uri($pageUrl);
        $icons = [];

        /** @var DOMElement $link */
        foreach ($document->getElementsByTagName('link') as $link) {
            $rel = preg_split('/\s+/', strtolower($link->getAttribute('rel'))) ?: [];
            $href = trim($link->getAttribute('href'));
            $isTouchIcon = array_intersect($rel, ['apple-touch-icon', 'apple-touch-icon-precomposed']) !== [];

            if ($href === '' || (! $isTouchIcon && ! in_array('icon', $rel, true))) {
                continue;
            }

            try {
                $url = (string) UriResolver::resolve($base, new Uri($href));
            } catch (Throwable) {
                continue;
            }

            // Tanpa atribut `sizes`, apple-touch-icon lazimnya 180px.
            $size = preg_match('/(\d+)x\d+/i', $link->getAttribute('sizes'), $match) === 1
                ? (int) $match[1]
                : ($isTouchIcon ? 180 : 16);

            $icons[$url] = max($icons[$url] ?? 0, str_ends_with(strtolower($href), '.svg') ? 512 : $size);
        }

        arsort($icons);

        return array_map('strval', array_keys($icons));
    }
}
