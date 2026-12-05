<?php

namespace App\Console\Commands;

use App\Models\ShellSession;
use App\Services\Shell\ShellStore;
use Illuminate\Console\Command;

/**
 * Closes sessions whose bridge died without ending them (crash, fpm/host restart, OOM) so they stop counting
 * against the open-shell cap, and deletes scratch dirs (terminal output) that have no live session.
 */
class ShellReap extends Command
{
    protected $signature = 'laranode:shell-reap';

    protected $description = 'Close web shell sessions whose bridge process is gone and delete their scratch files';

    public function handle(): int
    {
        $store = ShellStore::make();
        $n = 0;
        foreach (ShellSession::whereNull('ended_at')->get() as $s) {
            if ($this->bridgeAlive($store, $s->uid) || $s->started_at->diffInSeconds(now()) < 30) {
                continue;
            }
            $s->finish('crashed');
            $store->remove($s->uid);
            $n++;
        }
        // scratch dirs of ended / unknown sessions
        $base = (string) (config('web_shell.dir') ?: storage_path('app/shell'));
        foreach (glob($base.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $uid = basename($dir);
            if (! ShellStore::validUid($uid) || $this->bridgeAlive($store, $uid)) {
                continue;
            }
            $row = ShellSession::where('uid', $uid)->first();
            $age = time() - (int) @filemtime($dir);
            if ((! $row || ! $row->isOpen()) && $age > 120) {
                $store->remove($uid);
                $n++;
            }
        }
        $this->line("reaped {$n}");

        return 0;
    }

    private function bridgeAlive(ShellStore $store, string $uid): bool
    {
        $f = $store->path($uid, 'pid');
        $pid = is_file($f) ? (int) trim((string) file_get_contents($f)) : 0;
        if ($pid < 2) {
            return false;
        }
        if (is_dir('/proc')) {
            return is_dir('/proc/'.$pid) && str_contains((string) @file_get_contents('/proc/'.$pid.'/cmdline'), 'laranode:shell-bridge');
        }

        return function_exists('posix_kill') && posix_kill($pid, 0);
    }
}
