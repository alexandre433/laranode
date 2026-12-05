<?php

namespace App\Services\Shell;

use Illuminate\Support\Facades\Cache;

/**
 * Password re-entry stamp, per user, in the cache (not the browser session) so it can be consumed atomically
 * under a lock: one re-entry opens exactly ONE shell even when two open requests race.
 */
class ShellReauth
{
    private static function key(int $userId): string
    {
        return 'web_shell.reauth.'.$userId;
    }

    public static function grant(int $userId): void
    {
        $ttl = (int) config('web_shell.reauth_seconds');
        Cache::put(self::key($userId), time(), $ttl);
    }

    /** Peek only (middleware fast-fail). */
    public static function valid(int $userId): bool
    {
        $at = (int) Cache::get(self::key($userId), 0);

        return $at > 0 && time() - $at <= (int) config('web_shell.reauth_seconds');
    }

    /** True once per grant. Call inside the open lock. */
    public static function consume(int $userId): bool
    {
        $at = (int) Cache::pull(self::key($userId), 0);

        return $at > 0 && time() - $at <= (int) config('web_shell.reauth_seconds');
    }
}
