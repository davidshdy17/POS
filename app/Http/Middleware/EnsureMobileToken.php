<?php

namespace App\Http\Middleware;

use App\Support\Store;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        abort_unless($request->bearerToken() && $token instanceof PersonalAccessToken && str_starts_with($token->name, 'mobile:'), 401);
        $device = Store::table('mobile_devices')->where('id', substr($token->name, 7))->where('user_id', $request->user()->id)
            ->where('enabled', true)->where('primary_slot', 'primary')->first();
        abort_unless($device, 403, 'Perangkat tidak lagi diizinkan sebagai kasir utama.');
        $request->attributes->set('mobile_device', $device);

        return $next($request);
    }
}
