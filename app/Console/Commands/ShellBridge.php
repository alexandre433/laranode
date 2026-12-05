<?php

namespace App\Console\Commands;

use App\Models\ShellSession;
use App\Services\Shell\ShellNodeException;
use App\Services\Shell\ShellNodes;
use App\Services\Shell\ShellStore;
use Illuminate\Console\Command;

/**
 * Long-lived bridge for ONE web shell session (spawned detached by ShellController). Runs ssh with a
 * remote tty (-tt) over plain pipes, appends its output to the session `out` file and takes input over
 * a unix socket (input never touches disk). The bridge, not the browser, enforces idle / max / orphan timeouts.
 */
class ShellBridge extends Command
{
    /** Hard cap on terminal output per session (`yes`/`cat bigfile` must not fill the disk). */
    public const MAX_OUTPUT_BYTES = 64 * 1024 * 1024;

    protected $signature = 'laranode:shell-bridge {uid}';

    protected $description = 'Internal: run one web shell session (spawned by the panel)';

    protected $hidden = true;

    public function handle(): int
    {
        $uid = (string) $this->argument('uid');
        $store = ShellStore::make();
        if ($this->bridge($uid) === null) {
            return 1;
        }

        // Keep the output for the browser's last poll, then delete everything.
        $grace = time() + 30;
        while (time() < $grace) {
            usleep(500000);
            clearstatcache(true, $store->path($uid, 'poll'));
            if (time() - (int) @filemtime($store->path($uid, 'poll')) > 8) {
                break;
            }
        }
        $store->remove($uid);

        return 0;
    }

    /** Runs the session to its end. Returns the end reason, or null when there is nothing to run. */
    public function bridge(string $uid): ?string
    {
        $store = ShellStore::make();
        if (! ShellStore::validUid($uid) || ! $store->exists($uid)) {
            return null;
        }
        $session = ShellSession::where('uid', $uid)->whereNull('ended_at')->first();
        if (! $session) {
            $store->remove($uid);

            return null;
        }

        $cfg = config('web_shell');
        $reason = 'error';
        $proc = null;
        $server = null;
        try {
            // First heartbeat before anything slow (DNS in sshArgv, proc_open): a >30 s stall there must not get a live session reaped.
            $session->heartbeat();
            // Re-resolved here: the allow-list and root refusal apply in the process that execs ssh.
            $argv = ShellNodes::fromConfig()->sshArgv($session->node);
            file_put_contents($store->path($uid, 'pid'), (string) getmypid());
            $sock = $store->path($uid, 'sock');
            $server = stream_socket_server('unix://'.$sock, $errno, $errstr);
            if (! $server) {
                throw new \RuntimeException('socket: '.$errstr);
            }
            chmod($sock, 0600);

            $proc = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
                'PATH' => '/usr/bin:/bin', 'TERM' => 'xterm-256color', 'LANG' => 'C.UTF-8',
            ]);
            if (! is_resource($proc)) {
                throw new \RuntimeException('ssh did not start');
            }
            foreach ($pipes as $p) {
                stream_set_blocking($p, false);
            }
            $out = fopen($store->path($uid, 'out'), 'ab');
            $start = $lastInput = time();
            $lastBeat = 0;
            $written = 0;
            ShellReap::sweep(); // bridge runs as the web user: it can delete what the scheduler user cannot
            $reason = 'exit';

            while (true) {
                $now = time();
                if ($now - $lastBeat >= 10) {
                    $session->heartbeat();
                    $lastBeat = $now;
                }
                if ($written > (int) ($cfg['max_output_bytes'] ?? self::MAX_OUTPUT_BYTES)) {
                    $reason = 'output-cap';
                    break;
                }
                if ($now - $lastInput > $cfg['idle_seconds']) {
                    $reason = 'idle';
                    break;
                }
                if ($now - $start > $cfg['max_seconds']) {
                    $reason = 'max-time';
                    break;
                }
                clearstatcache(true, $store->path($uid, 'poll'));
                if ($now - (int) @filemtime($store->path($uid, 'poll')) > $cfg['orphan_seconds']) {
                    $reason = 'orphan';
                    break;
                }
                if (is_file($store->path($uid, 'close'))) {
                    $reason = 'closed';
                    break;
                }

                $read = [$server, $pipes[1], $pipes[2]];
                $w = $e = null;
                if (@stream_select($read, $w, $e, 0, 200000)) {
                    foreach ($read as $r) {
                        if ($r === $server) {
                            if ($c = @stream_socket_accept($server, 0)) {
                                stream_set_timeout($c, 1);
                                $data = (string) stream_get_contents($c, 65536);
                                fclose($c);
                                if ($data !== '') {
                                    @fwrite($pipes[0], $data);
                                    $lastInput = time();
                                }
                            }
                        } else {
                            $chunk = (string) fread($r, 8192);
                            if ($chunk !== '') {
                                fwrite($out, $chunk);
                                fflush($out);
                                $written += strlen($chunk);
                            }
                        }
                    }
                }
                if (! proc_get_status($proc)['running']) {
                    foreach ([$pipes[1], $pipes[2]] as $r) {
                        $chunk = (string) stream_get_contents($r);
                        if ($chunk !== '') {
                            fwrite($out, $chunk);
                        }
                    }
                    break;
                }
            }
        } catch (ShellNodeException|\Throwable $e) {
            $reason = 'error';
            \Illuminate\Support\Facades\Log::warning('web shell bridge: '.get_class($e).': '.$e->getMessage());
            file_put_contents('php://stderr', get_class($e).': '.$e->getMessage().PHP_EOL);
        } finally {
            if (is_resource($proc)) {
                proc_terminate($proc);
                for ($i = 0; $i < 20 && (proc_get_status($proc)['running'] ?? false); $i++) {
                    usleep(100000);
                }
                if (proc_get_status($proc)['running'] ?? false) {
                    proc_terminate($proc, 9); // ssh ignored SIGTERM: proc_close would block
                }
                proc_close($proc);
            }
            if (is_resource($server)) {
                fclose($server);
            }
            @unlink($store->path($uid, 'sock'));
            file_put_contents($store->path($uid, 'done'), $reason);
            $session->finish($reason);
        }

        return $reason;
    }
}
