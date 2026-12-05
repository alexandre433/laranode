<?php

/*
 * Web shell (admin page /admin/shell). OFF by default.
 *
 * The node list is CODE (App\Services\Shell\ShellNodes::ALLOWED), not config: this file only
 * carries per-node connection details. A node that is not in ALLOWED is refused where the ssh
 * argv is built, whatever this file or the request says. The production box (DS) is never allowed.
 */
return [
    'enabled' => (bool) env('WEB_SHELL_ENABLED', false),

    // Seconds a password re-entry stays valid. It is consumed by the first session it opens.
    'reauth_seconds' => (int) env('WEB_SHELL_REAUTH_SECONDS', 60),
    // Session ends after this long without input from the user.
    'idle_seconds' => (int) env('WEB_SHELL_IDLE_SECONDS', 300),
    // Hard cap on one session.
    'max_seconds' => (int) env('WEB_SHELL_MAX_SECONDS', 3600),
    // Session ends when the browser stopped polling for this long (tab closed).
    'orphan_seconds' => (int) env('WEB_SHELL_ORPHAN_SECONDS', 45),
    'max_open_sessions' => (int) env('WEB_SHELL_MAX_OPEN', 2),

    // Optional: also require the header `tailscale serve` adds (Tailscale-User-Login). Off because the
    // SSH-tunnel path has no such header. REMOTE_ADDR is always loopback/tailnet-checked.
    'require_tailscale_header' => (bool) env('WEB_SHELL_REQUIRE_TS_HEADER', false),

    // Hard cap on terminal output per session (a `yes`/`cat bigfile` must not fill the disk).
    'max_output_bytes' => (int) env('WEB_SHELL_MAX_OUTPUT_BYTES', 64 * 1024 * 1024),

    // Scratch dir for live sessions (0700, deleted at session end). The unix socket path must stay under 107 bytes.
    'dir' => env('WEB_SHELL_DIR'),

    // CLI php used to run the long-lived bridge (PHP_BINARY under FPM is php-fpm).
    'php_binary' => env('WEB_SHELL_PHP', '/usr/bin/php8.4'),
    'ssh_binary' => env('WEB_SHELL_SSH', '/usr/bin/ssh'),

    // Private key file readable by the panel user (never in the repo), and a pinned known_hosts file.
    'ssh_key' => env('WEB_SHELL_SSH_KEY'),
    'known_hosts' => env('WEB_SHELL_KNOWN_HOSTS'),

    // Extra hostnames/addresses that must never be reachable (added to the built-in DS refusal).
    'deny_hosts' => array_filter(array_map('trim', explode(',', (string) env('WEB_SHELL_DENY_HOSTS', '')))),

    // Connection details per allowed node. user must be a normal user (root and uid 0 names are refused).
    'nodes' => [
        'pve' => [
            'label' => 'pve (this host)',
            'host' => env('WEB_SHELL_PVE_HOST', '127.0.0.1'),
            'port' => (int) env('WEB_SHELL_PVE_PORT', 22),
            'user' => env('WEB_SHELL_PVE_USER'),
        ],
        'laptop' => [
            'label' => 'laptop (Windows, tailnet)',
            'host' => env('WEB_SHELL_LAPTOP_HOST'),
            'port' => (int) env('WEB_SHELL_LAPTOP_PORT', 22),
            'user' => env('WEB_SHELL_LAPTOP_USER'),
        ],
    ],
];
