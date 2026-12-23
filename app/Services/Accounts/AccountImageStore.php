<?php

namespace App\Services\Accounts;

use App\Models\Account;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Simpan & baca logo dan background kartu akun di disk privat.
 */
final class AccountImageStore
{
    /**
     * Jenis gambar di URL => kolom nama berkasnya.
     */
    public const COLUMNS = [
        'logo' => 'card_logo',
        'background' => 'card_background',
    ];

    /**
     * Hanya format raster: SVG bisa memuat script, jadi browser yang mengubahnya
     * ke PNG sebelum dikirim.
     */
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    /**
     * Ganti gambar akun; null berarti gambarnya dihapus.
     */
    public function replace(Account $account, string $kind, ?UploadedFile $file): void
    {
        $column = self::COLUMNS[$kind];
        $previous = $this->path($account, $kind);
        $filename = null;

        if ($file !== null) {
            $extension = self::EXTENSIONS[$file->getMimeType()]
                ?? throw new RuntimeException('Format gambar kartu tidak didukung.');
            $filename = $kind.'-'.Str::uuid()->toString().'.'.$extension;

            if (Storage::disk('local')->putFileAs($this->directory($account), $file, $filename) === false) {
                throw new RuntimeException("Gagal menyimpan gambar kartu akun {$account->id}.");
            }
        }

        $account->forceFill([$column => $filename])->save();

        // Dihapus terakhir: kalau penyimpanan di atas gagal, gambar lama utuh.
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }
    }

    /**
     * Path gambar di disk privat, atau null kalau akun tidak memilikinya.
     */
    public function path(Account $account, string $kind): ?string
    {
        $filename = $account->getAttribute(self::COLUMNS[$kind]);

        return is_string($filename) && preg_match('/^[a-z0-9-]+\.(png|jpg|webp)$/', $filename) === 1
            ? $this->directory($account).'/'.$filename
            : null;
    }

    public function url(Account $account, string $kind): ?string
    {
        if ($this->path($account, $kind) === null) {
            return null;
        }

        // Nama berkas ikut di URL supaya gambar baru tidak tertahan cache.
        return route('accounts.images.show', [
            'account' => $account,
            'kind' => $kind,
            'v' => $account->getAttribute(self::COLUMNS[$kind]),
        ], false);
    }

    private function directory(Account $account): string
    {
        return sprintf('workspaces/%d/accounts/%d', $account->workspace_id, $account->id);
    }
}
