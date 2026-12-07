<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->getAttribute('must_change_password') && ! $request->routeIs('change-password', 'change-password.post', 'logout')) {
            return redirect()->route('change-password')->with(
                'password_change_required',
                'Change your temporary password before accessing your account.'
            );
        }

        return $next($request);
    }
}
