<?php

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsNotSuspended;
use App\Http\Middleware\EnsureWorkspaceSelected;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetActiveWorkspaceScope;
use App\Http\Middleware\TrackUserActivity;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Di production aplikasi berada di belakang Cloudflare Tunnel
        // (cloudflared → nginx → php-fpm). Tanpa ini Laravel mengira request
        // datang lewat `http` (URL/redirect salah, cookie Secure bermasalah).
        // Mempercayai semua proxy HANYA aman karena port app tidak di-publish
        // ke publik (lihat docker-compose.prod.yml), sehingga header
        // X-Forwarded-* hanya bisa berasal dari cloudflared.
        //
        // X-Forwarded-For sengaja TIDAK dipercaya: Cloudflare menambahkan IP
        // ke nilai yang dikirim klien, jadi entri paling kiri bisa dipalsukan
        // untuk melewati throttle login. IP klien diambil nginx dari header
        // CF-Connecting-IP (selalu ditimpa Cloudflare) lewat modul realip dan
        // sampai ke Laravel sebagai REMOTE_ADDR (lihat nginx/conf.d/app.conf).
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            EnsureUserIsNotSuspended::class,
            TrackUserActivity::class,
            SetActiveWorkspaceScope::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'workspace.selected' => EnsureWorkspaceSelected::class,
            'admin' => EnsureUserIsAdmin::class,
        ]);

        // `SetActiveWorkspaceScope` harus jalan SETELAH StartSession (butuh
        // session `workspace_id`) dan SEBELUM SubstituteBindings — route model
        // binding untuk model tenant-aware (Account, Category, Tag, dst) sudah
        // membaca WorkspaceScope saat resolve, sehingga tanpa workspace aktif
        // record-nya tidak akan ketemu dan request berakhir 404.
        //
        // Posisi ini aman terhadap middleware `auth`: user dibaca dari session
        // lewat auth guard, bukan dari hasil middleware `auth`.
        //
        // `EnsureUserIsNotSuspended` sengaja berada paling awal di antara
        // ketiganya supaya akun yang ditangguhkan tidak sempat menyentuh
        // workspace apa pun, dan `TrackUserActivity` menyusul agar aktivitas
        // yang dicatat hanya milik sesi yang masih sah.
        $middleware->priority([
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            EnsureUserIsNotSuspended::class,
            TrackUserActivity::class,
            SetActiveWorkspaceScope::class,
            AuthenticatesRequests::class,
            ThrottleRequests::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Semua error 400–504 di halaman web (bukan API/JSON) ditampilkan
        // lewat satu halaman Inertia (`resources/js/pages/errors/Show.vue`)
        // berisi alert beranimasi + penjelasan + solusi, bukan halaman error
        // bawaan Laravel yang polos. Dimatikan di local/testing supaya
        // Ignition tetap tampil untuk debugging.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            $shouldRenderErrorPage = $status >= 400
                && $status <= 504
                && ! $request->is('api/*')
                && ! $request->expectsJson()
                && ! app()->environment(['local', 'testing']);

            if (! $shouldRenderErrorPage) {
                return $response;
            }

            return Inertia::render('errors/Show', ['status' => $status])
                ->toResponse($request)
                ->setStatusCode($status);
        });
    })->create();
