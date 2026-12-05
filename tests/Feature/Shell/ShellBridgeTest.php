<?php

use App\Console\Commands\ShellBridge;
use App\Models\ShellSession;
use App\Models\User;
use App\Services\Shell\ShellStore;

test('bridge runs ssh over a pipe, writes output, ends the row with exit', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    config([
        'web_shell.dir' => sys_get_temp_dir().'/lnshell-test',
        'web_shell.ssh_binary' => base_path('tests/Fixtures/fake-ssh.sh'),
        'web_shell.ssh_key' => '/k/id', 'web_shell.known_hosts' => '/k/kh',
        'web_shell.nodes.pve.user' => 'sky', 'web_shell.nodes.pve.host' => '127.0.0.1',
    ]);
    $user = User::factory()->create(['role' => 'admin']);
    $uid = strtolower((string) \Illuminate\Support\Str::ulid());
    ShellSession::create(['uid' => $uid, 'user_id' => $user->id, 'node' => 'pve', 'remote_user' => 'sky', 'started_at' => now()]);
    $store = ShellStore::make();
    $store->create($uid);

    $reason = (new ShellBridge)->bridge($uid);

    expect($reason)->toBe('exit')
        ->and(file_get_contents($store->path($uid, 'out')))->toContain('hello-from-fake-ssh')
        ->and($store->done($uid))->toBe('exit')
        ->and(ShellSession::where('uid', $uid)->first()->end_reason)->toBe('exit');
    $store->remove($uid);
});

test('bridge refuses a node outside the allow-list even if the row says so', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    config(['web_shell.dir' => sys_get_temp_dir().'/lnshell-test', 'web_shell.ssh_key' => '/k/id', 'web_shell.known_hosts' => '/k/kh']);
    $user = User::factory()->create(['role' => 'admin']);
    $uid = strtolower((string) \Illuminate\Support\Str::ulid());
    ShellSession::create(['uid' => $uid, 'user_id' => $user->id, 'node' => 'ds', 'remote_user' => 'sky', 'started_at' => now()]);
    $store = ShellStore::make();
    $store->create($uid);

    expect((new ShellBridge)->bridge($uid))->toBe('error')
        ->and(file_get_contents($store->path($uid, 'out')))->toBe('');
    $store->remove($uid);
});

test('bridge ends an idle session (timeouts live in the bridge, not the browser)', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    $fake = sys_get_temp_dir().'/fake-ssh-sleep-'.uniqid().'.sh';
    file_put_contents($fake, "#!/bin/sh\nsleep 30\n");
    chmod($fake, 0755);
    config([
        'web_shell.dir' => sys_get_temp_dir().'/lnshell-test',
        'web_shell.ssh_binary' => $fake, 'web_shell.idle_seconds' => 1,
        'web_shell.ssh_key' => '/k/id', 'web_shell.known_hosts' => '/k/kh',
        'web_shell.nodes.pve.user' => 'sky', 'web_shell.nodes.pve.host' => '127.0.0.1',
    ]);
    $user = User::factory()->create(['role' => 'admin']);
    $uid = strtolower((string) \Illuminate\Support\Str::ulid());
    ShellSession::create(['uid' => $uid, 'user_id' => $user->id, 'node' => 'pve', 'remote_user' => 'sky', 'started_at' => now()]);
    $store = ShellStore::make();
    $store->create($uid);

    expect((new ShellBridge)->bridge($uid))->toBe('idle');
    $store->remove($uid);
    @unlink($fake);
});

function bridgeFixture(array $cfg = [], string $body = "#!/bin/sh\nsleep 30\n"): array
{
    $fake = sys_get_temp_dir().'/fake-ssh-'.uniqid().'.sh';
    file_put_contents($fake, $body);
    chmod($fake, 0755);
    config(array_merge([
        'web_shell.dir' => sys_get_temp_dir().'/lnshell-test', 'web_shell.ssh_binary' => $fake,
        'web_shell.ssh_key' => '/k/id', 'web_shell.known_hosts' => '/k/kh',
        'web_shell.nodes.pve.user' => 'sky', 'web_shell.nodes.pve.host' => '127.0.0.1',
    ], $cfg));
    $user = User::factory()->create(['role' => 'admin']);
    $uid = strtolower((string) \Illuminate\Support\Str::ulid());
    ShellSession::create(['uid' => $uid, 'user_id' => $user->id, 'node' => 'pve', 'remote_user' => 'sky', 'started_at' => now()]);
    $store = ShellStore::make();
    $store->create($uid);

    return [$uid, $store, $fake];
}

test('bridge enforces the max session time', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    [$uid, $store, $fake] = bridgeFixture(['web_shell.max_seconds' => 1, 'web_shell.idle_seconds' => 100]);
    expect((new ShellBridge)->bridge($uid))->toBe('max-time');
    $store->remove($uid);
    @unlink($fake);
});

test('bridge ends an orphaned session (browser stopped polling)', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    [$uid, $store, $fake] = bridgeFixture(['web_shell.orphan_seconds' => 1, 'web_shell.idle_seconds' => 100]);
    touch($store->path($uid, 'poll'), time() - 60);
    expect((new ShellBridge)->bridge($uid))->toBe('orphan');
    $store->remove($uid);
    @unlink($fake);
});

test('bridge honours the close marker', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    [$uid, $store, $fake] = bridgeFixture(['web_shell.idle_seconds' => 100]);
    touch($store->path($uid, 'close'));
    expect((new ShellBridge)->bridge($uid))->toBe('closed');
    $store->remove($uid);
    @unlink($fake);
});

test('reaper closes a session whose bridge is gone and deletes its output', function () {
    [$uid, $store, $fake] = bridgeFixture();
    ShellSession::where('uid', $uid)->update(['started_at' => now()->subMinutes(5)]);
    file_put_contents($store->path($uid, 'out'), 'secret-ish output');
    $this->artisan('laranode:shell-reap')->assertExitCode(0);
    expect(ShellSession::where('uid', $uid)->first()->end_reason)->toBe('crashed')->and($store->exists($uid))->toBeFalse();
    @unlink($fake);
});

test('reaper leaves a fresh session alone', function () {
    [$uid, $store, $fake] = bridgeFixture();
    $this->artisan('laranode:shell-reap')->assertExitCode(0);
    expect(ShellSession::where('uid', $uid)->first()->ended_at)->toBeNull()->and($store->exists($uid))->toBeTrue();
    $store->remove($uid);
    @unlink($fake);
});

test('scratch dir is 0700, output file 0600, and a loose base dir is tightened', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('posix only');
    }
    $base = sys_get_temp_dir().'/lnshell-perms-'.bin2hex(random_bytes(4));
    mkdir($base, 0777);
    chmod($base, 0777);
    config(['web_shell.dir' => $base]);
    $uid = strtolower((string) \Illuminate\Support\Str::ulid());
    $store = ShellStore::make();
    $store->create($uid);

    expect(fileperms($base) & 0777)->toBe(0700)
        ->and(fileperms($store->dir($uid)) & 0777)->toBe(0700)
        ->and(fileperms($store->path($uid, 'out')) & 0777)->toBe(0600);
    $store->remove($uid);
    @rmdir($base);
});

test('reaper decides liveness from the DB heartbeat only (the scheduler user cannot read the pid file)', function () {
    [$uid, $store, $fake] = bridgeFixture();
    ShellSession::where('uid', $uid)->update(['started_at' => now()->subMinutes(5), 'seen_at' => now()->subSeconds(5)]);
    @unlink($store->path($uid, 'pid')); // unreadable/absent pid file must not matter
    $this->artisan('laranode:shell-reap')->assertExitCode(0);
    expect(ShellSession::where('uid', $uid)->first()->ended_at)->toBeNull();

    ShellSession::where('uid', $uid)->update(['seen_at' => now()->subSeconds(120)]);
    $this->artisan('laranode:shell-reap')->assertExitCode(0);
    expect(ShellSession::where('uid', $uid)->first()->end_reason)->toBe('crashed');
    @unlink($fake);
});

test('bridge heartbeats while it runs', function () {
    [$uid, $store, $fake] = bridgeFixture(['web_shell.idle_seconds' => 1]);
    (new ShellBridge)->bridge($uid);
    expect(ShellSession::where('uid', $uid)->first()->seen_at)->not->toBeNull();
    $store->remove($uid);
    @unlink($fake);
});

test('output over the hard cap ends the session', function () {
    [$uid, $store, $fake] = bridgeFixture(['web_shell.max_output_bytes' => 5000], '#!/bin/sh
yes aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
');
    expect((new ShellBridge)->bridge($uid))->toBe('output-cap')
        ->and(filesize($store->path($uid, 'out')))->toBeLessThan(5000 + 65536 * 2);
    $store->remove($uid);
    @unlink($fake);
});

test('first heartbeat is written before ssh argv resolution, even when that step fails', function () {
    [$uid, $store, $fake] = bridgeFixture(['web_shell.ssh_key' => '']);
    expect((new ShellBridge)->bridge($uid))->toBe('error')
        ->and(ShellSession::where('uid', $uid)->first()->seen_at)->not->toBeNull();
    $store->remove($uid);
    @unlink($fake);
});
