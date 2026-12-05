<?php

namespace App\Http\Middleware;

use App\Services\Shell\ShellReauth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Opening a shell needs a password re-entry made within web_shell.reauth_seconds. The controller consumes it atomically. */
class WebShellReauth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ShellReauth::valid((int) $request->user()->id)) {
            return response()->json(['message' => 'Re-enter your password.', 'reauth' => true], 423);
        }

        return $next($request);
    }
}
