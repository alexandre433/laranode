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
        // Liveness is the DB heartbeat only: this runs as the scheduler user and cannot read the web user's 0700 dir.
        foreach (ShellSession::whereNull('ended_at')->get() as $s) {
            $last = $s->seen_at ?? $s->started_at;
            if ($last->diffInSeconds(now()) < 30) {
                continue;
            }
            $s->finish('crashed');
            $store->remove($s->uid); // best effort; the bridge's own startup sweep also removes leftovers
            $n++;
        }
        $n += self::sweep();
        $this->line("reaped {$n}");

        return 0;
    }

    /** Delete scratch dirs of ended/unknown sessions. Only works for the dir owner (the web user): bridge calls it too. */
    public static function sweep(): int
    {
        $store = ShellStore::make();
        $base = (string) (config('web_shell.dir') ?: storage_path('app/shell'));
        $n = 0;
        foreach (glob($base.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $uid = basename($dir);
            if (! ShellStore::validUid($uid)) {
                continue;
            }
            $row = ShellSession::where('uid', strtolower($uid))->first();
            if ((! $row || ! $row->isOpen()) && time() - (int) @filemtime($dir) > 120) {
                $store->remove($uid);
                $n++;
            }
        }

        return $n;
    }
}
