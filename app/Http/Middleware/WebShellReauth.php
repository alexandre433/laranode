<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Opening a shell needs a password re-entry made within web_shell.reauth_seconds. The first session consumes it. */
class WebShellReauth
{
    public const KEY = 'web_shell.reauth_at';

    public function handle(Request $request, Closure $next): Response
    {
        $at = (int) $request->session()->get(self::KEY, 0);
        if ($at === 0 || time() - $at > (int) config('web_shell.reauth_seconds')) {
            $request->session()->forget(self::KEY);

            return response()->json(['message' => 'Re-enter your password.', 'reauth' => true], 423);
        }

        return $next($request);
    }
}
