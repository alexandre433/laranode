<?php

namespace App\Http\Middleware;

use App\Services\Shell\ShellNodes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every shell.* route carries this. Off by default (404 so the feature is invisible), never while
 * impersonating, and only for a client that reached the panel over loopback/tailnet.
 * Admin + auth are separate middleware on the same routes (see routes/web.php, ShellRoutesTest).
 */
class WebShellGate
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('web_shell.enabled'), 404);
        abort_if($request->user()?->isImpersonated(), 403, 'Web shell is not available while impersonating.');

        // REMOTE_ADDR is the proxy for `tailscale serve` / the SSH tunnel (both loopback): this refuses a
        // panel exposed on a public address. It is NOT a tailnet identity check; see docs/web-shell.md.
        $ip = (string) $request->server('REMOTE_ADDR', '');
        abort_unless(ShellNodes::isLoopbackOrTailnetIp($ip), 403, 'Web shell only over loopback or tailnet.');

        if (config('web_shell.require_tailscale_header')) {
            abort_unless(filled($request->header('Tailscale-User-Login')), 403, 'Tailscale identity header missing.');
        }

        return $next($request);
    }
}
