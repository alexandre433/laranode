<?php

use App\Services\Shell\ShellNodeException;
use App\Services\Shell\ShellNodes;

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
    expect(fn () => (new ShellNodes($cfg))->resolve($key))->toThrow(ShellNodeException::class);
})->with(['ds', 'DS', 'prod', '', '../pve', 'pve ', 'pve;id']);

test('non-string node key is refused', function () {
    expect(fn () => (new ShellNodes(shellCfg()))->resolve(['pve']))->toThrow(ShellNodeException::class);
});

test('allowed nodes resolve', function () {
    expect((new ShellNodes(shellCfg()))->resolve('pve'))->toMatchArray(['host' => '127.0.0.1', 'user' => 'sky'])
        ->and(array_keys((new ShellNodes(shellCfg()))->available()))->toBe(['pve', 'laptop']);
});

test('host must be loopback or tailnet, even for an allowed node', function (string $host) {
    $cfg = shellCfg(['nodes' => ['pve' => ['host' => $host]]]);
    expect(fn () => (new ShellNodes($cfg))->resolve('pve'))->toThrow(ShellNodeException::class);
})->with(['51.210.3.107', '8.8.8.8', '10.0.0.5', '100.128.0.1', 'example.com', 'evil.ts.net.evil.com', '-oProxyCommand=x', '', '1.2.3.4']);

test('the DS address is refused even when the host check would pass it', function () {
    config(['redis_monitor.ssh.target' => 'agent@100.100.100.100']);
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => '100.100.100.100']]]);
    expect(fn () => (new ShellNodes($cfg))->resolve('laptop'))->toThrow(ShellNodeException::class);
    config(['redis_monitor.ssh.target' => 'agent@51.210.3.107']);
    expect(fn () => (new ShellNodes(shellCfg(['deny_hosts' => ['100.101.102.103']])))->resolve('laptop'))->toThrow(ShellNodeException::class);
});

test('tailnet hosts are accepted', function (string $host) {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => $host]]]);
    expect((new ShellNodes($cfg))->resolve('laptop')['host'])->toBe($host);
})->with(['100.64.0.1', '100.127.255.254', 'skytop.tail37713b.ts.net', 'fd7a:115c:a1e0::1', '127.0.0.1']);

test('root and bad user names are refused (no root shell from a panel login)', function (string $user) {
    $cfg = shellCfg(['nodes' => ['pve' => ['user' => $user]]]);
    expect(fn () => (new ShellNodes($cfg))->resolve('pve'))->toThrow(ShellNodeException::class);
})->with(['root', 'ROOT', '', 'a b', 'x;id', '-oFoo=1', '$(id)', 'toor']);

test('unconfigured node (no user) is not offered', function () {
    $cfg = shellCfg(['nodes' => ['laptop' => ['host' => null, 'user' => null]]]);
    expect(array_keys((new ShellNodes($cfg))->available()))->toBe(['pve']);
});

test('ssh argv: array form, tty, pinned host key, no forwarding, no agent, host after --', function () {
    $argv = (new ShellNodes(shellCfg()))->sshArgv('pve');
    expect($argv[0])->toBe('/usr/bin/ssh')
        ->and($argv)->toContain('-tt', '-F', 'IdentitiesOnly=yes', 'StrictHostKeyChecking=yes', 'ClearAllForwardings=yes', 'ForwardAgent=no', 'UserKnownHostsFile=/k/kh')
        ->and(array_slice($argv, -2))->toBe(['--', '127.0.0.1'])
        ->and($argv)->not->toContain('root');
    $i = array_search('-l', $argv, true);
    expect($argv[$i + 1])->toBe('sky');
});

test('ssh argv needs the key and the pinned known_hosts', function () {
    expect(fn () => (new ShellNodes(shellCfg(['known_hosts' => ''])))->sshArgv('pve'))->toThrow(ShellNodeException::class);
    expect(fn () => (new ShellNodes(shellCfg(['ssh_key' => ''])))->sshArgv('pve'))->toThrow(ShellNodeException::class);
    expect(fn () => (new ShellNodes(shellCfg()))->sshArgv('ds'))->toThrow(ShellNodeException::class);
});
