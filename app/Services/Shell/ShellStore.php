<?php

namespace App\Services\Shell;

/** Per-session scratch dir (0700): out (terminal output, 0600), sock (input), poll, pid, done. Deleted at session end. */
class ShellStore
{
    public function __construct(private readonly string $base) {}

    public static function make(): self
    {
        return new self((string) (config('web_shell.dir') ?: storage_path('app/shell')));
    }

    public static function validUid(string $uid): bool
    {
        return (bool) preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $uid);
    }

    public function dir(string $uid): string
    {
        if (! self::validUid($uid)) {
            throw new \InvalidArgumentException('bad session id');
        }

        return $this->base.'/'.strtolower($uid);
    }

    public function path(string $uid, string $name): string
    {
        return $this->dir($uid).'/'.$name;
    }

    public function create(string $uid): void
    {
        if (! is_dir($this->base)) {
            mkdir($this->base, 0700, true);
        }
        if (fileowner($this->base) === posix_geteuid()) {
            chmod($this->base, 0700); // a pre-existing looser dir is tightened
        }
        $d = $this->dir($uid);
        mkdir($d, 0700);
        touch($d.'/out');
        chmod($d.'/out', 0600);
        touch($d.'/poll');
    }

    public function exists(string $uid): bool
    {
        return is_dir($this->dir($uid));
    }

    public function touchPoll(string $uid): void
    {
        @touch($this->path($uid, 'poll'));
    }

    /** @return array{0:string,1:int} bytes + new offset */
    public function readOut(string $uid, int $offset, int $max = 65536): array
    {
        $f = $this->path($uid, 'out');
        if (! is_file($f)) {
            return ['', $offset];
        }
        $fh = fopen($f, 'rb');
        fseek($fh, $offset);
        $data = (string) fread($fh, $max);
        fclose($fh);

        return [$data, $offset + strlen($data)];
    }

    public function outSize(string $uid): int
    {
        clearstatcache(true, $this->path($uid, 'out'));

        return is_file($this->path($uid, 'out')) ? (int) filesize($this->path($uid, 'out')) : 0;
    }

    public function done(string $uid): ?string
    {
        $f = $this->path($uid, 'done');

        return is_file($f) ? trim((string) file_get_contents($f)) : null;
    }

    /** Send raw input to the bridge over its unix socket. Never written to disk. */
    public function sendInput(string $uid, string $data): bool
    {
        $s = @stream_socket_client('unix://'.$this->path($uid, 'sock'), $errno, $errstr, 2);
        if (! $s) {
            return false;
        }
        $ok = @fwrite($s, $data) !== false;
        fclose($s);

        return $ok;
    }

    public function remove(string $uid): void
    {
        $d = $this->dir($uid);
        if (! is_dir($d)) {
            return;
        }
        foreach (glob($d.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($d);
    }
}
