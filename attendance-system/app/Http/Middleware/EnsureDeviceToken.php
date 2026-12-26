<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EnsureDeviceToken
{
    private const TOKEN_FILE = 'device_token';

    public function handle(Request $request, Closure $next)
    {
        // Health check is always public
        if ($request->is('api/health') || $request->is('up')) {
            return $next($request);
        }

        $token = $this->resolveToken();

        $provided = $request->header('X-Device-Token', '');

        if (!hash_equals($token, $provided)) {
            return response()->json([
                'message' => __('app.device_token_invalid'),
                'code'    => 'DEVICE_TOKEN_INVALID',
            ], 401);
        }

        return $next($request);
    }

    public static function resolveToken(): string
    {
        // Allow override via env in local dev
        if (app()->environment('local') && env('DEVICE_TOKEN')) {
            return env('DEVICE_TOKEN');
        }

        $path = storage_path('app/' . self::TOKEN_FILE);

        if (!file_exists($path)) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            $token = bin2hex(random_bytes(32)); // 64 hex chars
            file_put_contents($path, $token);
        }

        return trim(file_get_contents($path));
    }
}
