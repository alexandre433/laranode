<?php

use App\Services\Shell\ShellNodeException;
use App\Services\Shell\ShellNodes;

/** ShellNodes with a fake resolver (name => ips); unknown names do not resolve. */
function shellNodes(array $cfg, array $dns = []): ShellNodes
{
    return new ShellNodes($cfg, fn (string $h): array => $dns[$h] ?? []);
}

function shellCfg(array $over = []): array
{
    return array_replace_recursive([
        'ssh_binary' => '/usr/bin/ssh', 'ssh_key' => '/k/id', 'known_hosts' => '/k/kh', 'deny_hosts' => [],
        'nodes' => [
            'pve' => ['label' => 'pve', 'host' => '127.0.0.1', 'port' => 22, 'user' => 'sky'],
            'laptop' => ['label' => 'laptop', 'host' => '100.101.102.103', 'port' => 22, 'user' => 'sky'],
        ],
    ], $over);
}

test('only pve and laptop are allowed; the production box and anything else is refused', function (string $key) {
    $cfg = shellCfg(['nodes' => [$key => ['host' => '127.0.0.1', 'port' => 22, 'user' => 'sky']]]);
    expect(fn () => (shellNodes($cfg))->resolve($key))->toThrow(ShellNodeException::class);
})->with(['ds', 'DS', 'prod', '', '../pve', 'pve ', 'pve;id']);

test('non-string node key is refused', function () {
    expect(fn () => (shellNodes(shellCfg()))->resolve(['pve']))->toThrow(ShellNodeException::class);
});

test('allowed nodes resolve', function () {
    expect((shellNodes(shellCfg()))->resolve('pve'))->toMatchArray(['host' => '127.0.0.1', 'user' => 'sky'])
        ->and(array_keys((shellNodes(shellCfg()))->available()))->toBe(['pve', 'laptop']);
});

test('host must be loopback or tailnet, even for an allowed node', function (string $host) {
    $cfg = shellCfg(['nodes' => ['pve' => ['host' => $host]]]);
    expect(fn () => (shellNodes($cfg))->resolve('pve'))->toThrow(ShellNodeException::class);
})->with(['51.210.3.107', '8.8.8.8', '10.0.0.5', '100.128.0.1', 'example.com', 'evil.ts.net.evil.com', '-oProxyCommand=x', '', '1.2.3.4']);

test('the DS address is refused even when the host check would pass it', function () {
    config(['redis_monitor.ssh.target' => 'agent@100.100.100.100']);
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => '100.100.100.100']]]);
    expect(fn () => (shellNodes($cfg))->resolve('laptop'))->toThrow(ShellNodeException::class);
    config(['redis_monitor.ssh.target' => 'agent@51.210.3.107']);
    expect(fn () => (shellNodes(shellCfg(['deny_hosts' => ['100.101.102.103']])))->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('tailnet hosts are accepted', function (string $host) {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => $host]]]);
    expect((shellNodes($cfg, ['skytop.tail37713b.ts.net' => ['100.88.1.2']]))->resolve('laptop')['host'])->toBe($host);
})->with(['100.64.0.1', '100.127.255.254', 'skytop.tail37713b.ts.net', 'fd7a:115c:a1e0::1', '127.0.0.1']);

test('root and bad user names are refused (no root shell from a panel login)', function (string $user) {
    $cfg = shellCfg(['nodes' => ['pve' => ['user' => $user]]]);
    expect(fn () => (shellNodes($cfg))->resolve('pve'))->toThrow(ShellNodeException::class);
})->with(['root', 'ROOT', '', 'a b', 'x;id', '-oFoo=1', '$(id)', 'toor']);

test('unconfigured node (no user) is not offered', function () {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => null, 'user' => null]]]);
    expect(array_keys((shellNodes($cfg))->available()))->toBe(['pve']);
});

test('ssh argv: array form, tty, pinned host key, no forwarding, no agent, host after --', function () {
    $argv = (shellNodes(shellCfg()))->sshArgv('pve');
    expect($argv[0])->toBe('/usr/bin/ssh')
        ->and($argv)->toContain('-tt', '-F', 'IdentitiesOnly=yes', 'StrictHostKeyChecking=yes', 'ClearAllForwardings=yes', 'ForwardAgent=no', 'UserKnownHostsFile=/k/kh')
        ->and(array_slice($argv, -2))->toBe(['--', '127.0.0.1'])
        ->and($argv)->not->toContain('root');
    $i = array_search('-l', $argv, true);
    expect($argv[$i + 1])->toBe('sky');
});

test('ssh argv needs the key and the pinned known_hosts', function () {
    expect(fn () => (shellNodes(shellCfg(['known_hosts' => ''])))->sshArgv('pve'))->toThrow(ShellNodeException::class);
    expect(fn () => (shellNodes(shellCfg(['ssh_key' => ''])))->sshArgv('pve'))->toThrow(ShellNodeException::class);
    expect(fn () => (shellNodes(shellCfg()))->sshArgv('ds'))->toThrow(ShellNodeException::class);
});

test('a tailnet NAME that resolves to the DS address (alias) is refused', function () {
    config(['redis_monitor.ssh.target' => 'agent@100.100.100.100']);
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => 'alias.tail1.ts.net']]]);
    expect(fn () => shellNodes($cfg, ['alias.tail1.ts.net' => ['100.100.100.100']])->resolve('laptop'))->toThrow(ShellNodeException::class);
    config(['redis_monitor.ssh.target' => 'agent@51.210.3.107']);
});

test('a denied NAME is refused by the address it resolves to, even under another name', function () {
    $cfg = shellCfg(['deny_hosts' => ['ds.tail1.ts.net'], 'nodes' => ['laptop' => ['host' => 'other.tail1.ts.net']]]);
    $dns = ['ds.tail1.ts.net' => ['100.70.0.9'], 'other.tail1.ts.net' => ['100.70.0.9']];
    expect(fn () => shellNodes($cfg, $dns)->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('a name that resolves outside loopback/tailnet, or not at all, is refused', function () {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => 'x.tail1.ts.net']]]);
    expect(fn () => shellNodes($cfg, ['x.tail1.ts.net' => ['100.70.0.9', '8.8.8.8']])->resolve('laptop'))->toThrow(ShellNodeException::class);
    expect(fn () => shellNodes($cfg, [])->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('ssh connects to the checked address, key pinned under the configured name', function () {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => 'x.tail1.ts.net']]]);
    $argv = shellNodes($cfg, ['x.tail1.ts.net' => ['100.70.0.9']])->sshArgv('laptop');
    expect(array_slice($argv, -2))->toBe(['--', '100.70.0.9'])->and($argv)->toContain('HostKeyAlias=x.tail1.ts.net');
});

test('the production address is a hard-coded refusal, independent of config', function () {
    $c = (new ReflectionClass(ShellNodes::class))->getReflectionConstant('ALWAYS_DENIED_HOSTS')->getValue();
    expect($c)->toContain('51.210.3.107');
});

test('pve is pinned to loopback in code: a tailnet address is not pve', function () {
    $cfg = shellCfg(['nodes' => ['pve' => ['host' => '100.64.1.2']]]);
    expect(fn () => (shellNodes($cfg))->resolve('pve'))->toThrow(ShellNodeException::class);
    expect((shellNodes(shellCfg(['nodes' => ['laptop' => ['host' => '100.64.1.2']]])))->resolve('laptop')['ip'])->toBe('100.64.1.2');
});

test('IPv6 spellings of a denied address are the same address (case, zero compression)', function () {
    $cfg = shellCfg(['deny_hosts' => ['ds.tail1.ts.net'], 'nodes' => ['laptop' => ['host' => 'alias.tail1.ts.net']]]);
    $dns = ['ds.tail1.ts.net' => ['fd7a:115c:a1e0::5'], 'alias.tail1.ts.net' => ['FD7A:115C:A1E0:0:0:0:0:5']];
    expect(fn () => shellNodes($cfg, $dns)->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('the denied side is normalised too (non-canonical denied spelling vs canonical node address)', function () {
    $cfg = shellCfg(['deny_hosts' => ['ds.tail1.ts.net'], 'nodes' => ['laptop' => ['host' => 'alias.tail1.ts.net']]]);
    $dns = ['ds.tail1.ts.net' => ['FD7A:115C:A1E0:0:0:0:0:5'], 'alias.tail1.ts.net' => ['fd7a:115c:a1e0::5']];
    expect(fn () => shellNodes($cfg, $dns)->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('an IPv4-mapped IPv6 spelling of a denied address is the denied address', function () {
    $cfg = shellCfg(['deny_hosts' => ['ds.tail1.ts.net'], 'nodes' => ['laptop' => ['host' => 'alias.tail1.ts.net']]]);
    $dns = ['ds.tail1.ts.net' => ['100.70.0.9'], 'alias.tail1.ts.net' => ['::ffff:100.70.0.9']];
    expect(fn () => shellNodes($cfg, $dns)->resolve('laptop'))->toThrow(ShellNodeException::class);
    expect(\App\Services\Shell\ShellNodes::normIp('::FFFF:51.210.3.107'))->toBe('51.210.3.107');
});
