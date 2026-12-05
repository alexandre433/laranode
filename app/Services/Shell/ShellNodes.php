<?php

namespace App\Services\Shell;

use Closure;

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

    private const DENIED_USERS = ['root', 'toor', 'administrator', 'system', 'localsystem'];

    /** @var Closure(string):list<string> */
    private Closure $resolver;

    /** @param ?Closure(string):list<string> $resolver name -> IPs (injectable for tests) */
    public function __construct(private readonly array $config, ?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static fn (string $h): array => self::dnsLookup($h);
    }

    /** A, AAAA and the system resolver (MagicDNS answers there). */
    public static function dnsLookup(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        foreach (@gethostbynamel($host) ?: [] as $ip) {
            $ips[] = $ip;
        }

        return array_values(array_unique(array_filter($ips)));
    }

    /** @return list<string> IP literals as-is; names resolved (empty = unresolvable) */
    private function ipsOf(string $host): array
    {
        return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);
    }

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

    /** @return array{key:string,host:string,ip:string,port:int,user:string} */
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
        // Names (*.ts.net) are resolved NOW; every address must be loopback/tailnet and not a denied machine's
        // address, so an alias of the production box is refused. ssh then connects to this checked address.
        $ips = $this->ipsOf($host);
        if ($ips === []) {
            throw new ShellNodeException('Node host does not resolve.');
        }
        $deniedIps = $this->deniedIps((array) ($this->config['deny_hosts'] ?? []));
        foreach ($ips as $ip) {
            if (! self::isLoopbackOrTailnetIp($ip) || in_array(self::normIp($ip), $deniedIps, true)) {
                throw new ShellNodeException('Node address refused (must be loopback or tailnet, and not a denied machine).');
            }
        }
        // Positive identity pin in code: pve is this host (loopback) only; anything else is not pve.
        if ($key === 'pve') {
            foreach ($ips as $ip) {
                if (! self::isLoopbackIp($ip)) {
                    throw new ShellNodeException('Node pve must be loopback.');
                }
            }
        }
        if (! preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user) || in_array(strtolower($user), self::DENIED_USERS, true)) {
            throw new ShellNodeException('Node user refused (must be a normal, non-root user).');
        }
        if ($port < 1 || $port > 65535) {
            throw new ShellNodeException('Node port refused.');
        }

        return ['key' => $key, 'host' => $host, 'ip' => $ips[0], 'port' => $port, 'user' => $user];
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

    /** Canonical text form (IPv6 case / zero compression) so string compares cannot be dodged. */
    public static function normIp(string $ip): string
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return strtolower($ip);
        }
        // IPv4-mapped IPv6 (::ffff:a.b.c.d) is the same host as a.b.c.d
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            $bin = substr($bin, 12);
        }

        return (string) inet_ntop($bin);
    }

    public static function isLoopbackIp(string $ip): bool
    {
        $bin = @inet_pton($ip);

        return $bin !== false && ($bin === inet_pton('::1') || (strlen($bin) === 4 && ord($bin[0]) === 127));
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

    /** @return list<string> addresses of every denied host (incl. the Redis monitor's DS target) */
    private function deniedIps(array $extra): array
    {
        $names = array_merge(self::ALWAYS_DENIED_HOSTS, array_map('strval', $extra));
        $redisTarget = (string) config('redis_monitor.ssh.target', '');
        if ($redisTarget !== '') {
            $names[] = substr(strrchr('@'.$redisTarget, '@'), 1);
        }
        $ips = [];
        foreach ($names as $n) {
            foreach ($this->ipsOf(trim($n)) as $ip) {
                $ips[] = self::normIp($ip);
            }
        }

        return array_values(array_unique($ips));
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
            // Connect to the address that was checked; the pinned known_hosts entry is under the configured name.
            '-o', 'HostKeyAlias='.$n['host'],
            '-l', $n['user'],
            '--',
            $n['ip'],
        ];
    }
}
