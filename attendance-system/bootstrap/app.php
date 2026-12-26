<?php

use App\Exceptions\ApiException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'device.token' => \App\Http\Middleware\EnsureDeviceToken::class,
        ]);

        // Apply device token check to all API routes
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureDeviceToken::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'code'    => 'VALIDATION_ERROR',
                    'errors'  => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => __('app.not_found'),
                    'code'    => 'NOT_FOUND',
                ], 404);
            }
        });

        $exceptions->render(function (ApiException $e, Request $request) {
            return $e->render();
        });
    })->create();

// Packaged desktop build: Electron points the bootstrap caches
// (APP_PACKAGES_CACHE etc.) at an absolute Windows path in userData
// (e.g. C:\\Users\\...\\bootstrap-cache\\packages.php). Laravel's
// normalizeCachePath() only treats paths starting with "/" or "\\" as
// absolute, so a plain drive-letter path would be prefixed with the
// backend dir and PackageManifest would fail to write. Register every
// drive letter as an absolute cache path prefix so the userData path
// is respected as-is.
foreach (range('A', 'Z') as $drive) {
    $app->addAbsoluteCachePathPrefix($drive.':\\');
    $app->addAbsoluteCachePathPrefix($drive.':/');
}

// Packaged desktop build: Electron passes LARAVEL_STORAGE_PATH (userData)
// as a process env var. env() sees it via getenv(), but storagePath()
// only checks $_ENV/$_SERVER, which are empty in the php -S server
// process when variables_order lacks "E" — so pin it explicitly here.
$storagePath = getenv('LARAVEL_STORAGE_PATH');
if ($storagePath) {
    $app->useStoragePath($storagePath);
}

return $app;
