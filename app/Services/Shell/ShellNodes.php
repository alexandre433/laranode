<?php

namespace App\Services\Shell;

class ShellNodeException extends \RuntimeException {}

/**
 * Allow-list of machines the web shell may open and the ONLY place an ssh argv is built.
 * The request supplies a node KEY; host/user/port always come from config and are re-validated here.
 */
class ShellNodes
{
    /** Code constant on purpose: adding a machine is a code change reviewed in a PR, never an env edit. */
    public const ALLOWED = ['pve', 'laptop'];

    /** Never reachable even if config/env points a node at it (the production box). */
    private const ALWAYS_DENIED_HOSTS = ['51.210.3.107'];

    private const DENIED_USERS = ['root', 'toor'];

    public function __construct(private readonly array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('web_shell'));
    }

    /** @return array<string,string> key => label, only nodes that are allowed AND configured. */
    public function available(): array
    {
        $out = [];
        foreach (self::ALLOWED as $key) {
            try {
                $this->resolve($key);
                $out[$key] = (string) ($this->config['nodes'][$key]['label'] ?? $key);
            } catch (ShellNodeException) {
                // not configured / invalid: not offered
            }
        }

        return $out;
    }

    /** @return array{key:string,host:string,port:int,user:string} */
    public function resolve(mixed $key): array
    {
        if (! is_string($key) || ! in_array($key, self::ALLOWED, true)) {
            throw new ShellNodeException('Node not allowed.');
        }
        $n = $this->config['nodes'][$key] ?? null;
        if (! is_array($n)) {
            throw new ShellNodeException('Node not configured.');
        }
        $host = trim((string) ($n['host'] ?? ''));
        $user = trim((string) ($n['user'] ?? ''));
        $port = (int) ($n['port'] ?? 22);

        if (! self::validHost($host) || self::hostDenied($host, (array) ($this->config['deny_hosts'] ?? []))) {
            throw new ShellNodeException('Node host refused (must be loopback or tailnet, and not a denied host).');
        }
        if (! preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user) || in_array(strtolower($user), self::DENIED_USERS, true)) {
            throw new ShellNodeException('Node user refused (must be a normal, non-root user).');
        }
        if ($port < 1 || $port > 65535) {
            throw new ShellNodeException('Node port refused.');
        }

        return ['key' => $key, 'host' => $host, 'port' => $port, 'user' => $user];
    }

    /** Loopback, tailnet CGNAT 100.64.0.0/10, tailnet IPv6 fd7a:115c:a1e0::/48, or a *.ts.net name. */
    public static function validHost(string $host): bool
    {
        if ($host === '' || str_starts_with($host, '-')) {
            return false;
        }
        if ($host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isLoopbackOrTailnetIp($host);
        }

        return (bool) preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.ts\.net$/i', $host);
    }

    public static function isLoopbackOrTailnetIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $l = ip2long($ip);

            return $l !== false && (
                ($l >> 24) === 127
                || ($l & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)
            );
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        return $bin === inet_pton('::1') || str_starts_with($bin, substr(inet_pton('fd7a:115c:a1e0::'), 0, 6));
    }

    private static function hostDenied(string $host, array $extra): bool
    {
        $deny = array_merge(self::ALWAYS_DENIED_HOSTS, array_map('strtolower', array_map('strval', $extra)));
        // The Redis monitor already names the DS box: refuse that host too, whatever it is set to.
        $redisTarget = (string) config('redis_monitor.ssh.target', '');
        if ($redisTarget !== '') {
            $deny[] = strtolower(substr(strrchr('@'.$redisTarget, '@'), 1));
        }

        return in_array(strtolower($host), $deny, true);
    }

    /**
     * The ssh argv (array, no shell string). Pure: the bridge passes it straight to proc_open.
     *
     * @return list<string>
     */
    public function sshArgv(string $key): array
    {
        $n = $this->resolve($key);
        $keyFile = (string) ($this->config['ssh_key'] ?? '');
        $known = (string) ($this->config['known_hosts'] ?? '');
        if ($keyFile === '' || $known === '') {
            throw new ShellNodeException('ssh key and pinned known_hosts must be configured.');
        }

        return [
            (string) $this->config['ssh_binary'],
            '-F', '/dev/null',
            '-tt',
            '-p', (string) $n['port'],
            '-i', $keyFile,
            '-o', 'IdentitiesOnly=yes',
            '-o', 'IdentityAgent=none',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='.$known,
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'PasswordAuthentication=no',
            '-o', 'KbdInteractiveAuthentication=no',
            '-o', 'BatchMode=yes',
            '-o', 'ClearAllForwardings=yes',
            '-o', 'ForwardAgent=no',
            '-o', 'ForwardX11=no',
            '-o', 'PermitLocalCommand=no',
            '-o', 'ConnectTimeout=10',
            '-o', 'ServerAliveInterval=15',
            '-l', $n['user'],
            '--',
            $n['host'],
        ];
    }
}
