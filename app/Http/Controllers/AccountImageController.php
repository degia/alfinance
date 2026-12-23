<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesWorkspaceData;
use App\Models\Account;
use App\Services\Accounts\AccountImageStore;
use App\Services\RemoteImages\RemoteImageException;
use App\Services\RemoteImages\RemoteImageFetcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Logo dan background kartu akun.
 */
class AccountImageController extends Controller
{
    use AuthorizesWorkspaceData;

    /**
     * Tampilkan gambar kartu. Akun di-scope ke workspace aktif, jadi gambar
     * milik workspace lain tidak bisa dibuka meski tahu ID-nya.
     */
    public function show(Account $account, string $kind, AccountImageStore $images): StreamedResponse
    {
        $this->authorizeViewData();

        $path = $images->path($account, $kind);

        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Ambil logo dari URL gambar atau website untuk pratinjau di form.
     *
     * Tidak ada yang disimpan di sini: browser mengubahnya ke PNG lalu
     * mengirimnya bersama form, sama seperti logo yang diunggah.
     */
    public function fetchLogo(Request $request, RemoteImageFetcher $fetcher): JsonResponse
    {
        $this->authorizeEditData();

        $validated = $request->validate(
            ['url' => ['required', 'string', 'max:2000']],
            ['url.required' => __('Tempel alamat gambar atau website dulu.')],
        );

        try {
            $image = $fetcher->fetch($validated['url']);
        } catch (RemoteImageException $exception) {
            throw ValidationException::withMessages(['url' => $exception->getMessage()]);
        }

        return response()->json([
            'image' => sprintf('data:%s;base64,%s', $image['mime'], base64_encode($image['body'])),
        ]);
    }
}
