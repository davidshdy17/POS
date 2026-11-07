<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(($request->user()?->mobile_role ?? 'owner') === 'owner', 403, 'Halaman administrasi hanya untuk pemilik.');

        return $next($request);
    }
}
