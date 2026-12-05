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
