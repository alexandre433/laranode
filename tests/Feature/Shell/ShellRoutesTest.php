<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\WebShellGate;
use App\Http\Middleware\WebShellReauth;
use App\Models\ShellSession;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config([
        'web_shell.enabled' => true,
        'web_shell.ssh_key' => '/k/id', 'web_shell.known_hosts' => '/k/kh',
        'web_shell.dir' => sys_get_temp_dir().'/lnshell-routes', 'web_shell.php_binary' => '/nonexistent/php', // exec of the detached bridge fails harmlessly
        'web_shell.nodes.pve.user' => 'sky', 'web_shell.nodes.pve.host' => '127.0.0.1',
    ]);
    $this->admin = User::factory()->create(['role' => 'admin', 'password' => bcrypt('pw-123456')]);
    $this->user = User::factory()->create(['role' => 'user']);
    $this->withoutVite();
});

function reauth($t, $pw = 'pw-123456')
{
    return $t->actingAs($t->admin)->postJson('/admin/shell/reauth', ['password' => $pw]);
}

test('every shell.* route carries auth + admin + gate (new ungated route turns this red)', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'shell.'));
    expect($routes->count())->toBeGreaterThanOrEqual(6);
    foreach ($routes as $r) {
        $mw = $r->gatherMiddleware();
        expect($mw)->toContain('auth', AdminMiddleware::class, WebShellGate::class);
    }
    expect(Route::getRoutes()->getByName('shell.open')->gatherMiddleware())->toContain(WebShellReauth::class);
});

test('guest is redirected', function () {
    $this->get('/admin/shell')->assertRedirect('/login');
});

test('non-admin gets 403 on every shell route', function () {
    $this->actingAs($this->user);
    $this->get('/admin/shell')->assertForbidden();
    $this->postJson('/admin/shell/reauth', ['password' => 'x'])->assertForbidden();
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertForbidden();
    $this->getJson('/admin/shell/sessions/'.strtolower((string) \Illuminate\Support\Str::ulid()).'/output')->assertForbidden();
    $this->postJson('/admin/shell/sessions/'.strtolower((string) \Illuminate\Support\Str::ulid()).'/input', ['data' => 'x'])->assertForbidden();
});

test('feature is off by default (404, invisible)', function () {
    config(['web_shell.enabled' => false]);
    $this->actingAs($this->admin)->get('/admin/shell')->assertNotFound();
    $this->actingAs($this->admin)->postJson('/admin/shell/reauth', ['password' => 'pw-123456'])->assertNotFound();
    expect(config('web_shell.enabled'))->toBeFalse();
    expect((require base_path('config/web_shell.php'))['enabled'])->toBeFalse();
});

test('refused while impersonating (gate itself, with an ADMIN as the acting user)', function () {
    $u = \Mockery::mock(User::class)->makePartial();
    $u->shouldReceive('isImpersonated')->andReturn(true);
    $req = \Illuminate\Http\Request::create('/admin/shell', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
    $req->setUserResolver(fn () => $u);
    expect(fn () => (new WebShellGate)->handle($req, fn () => response('ok')))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $u->shouldReceive('isImpersonated')->andReturn(false);
});

test('impersonating a user through the real flow cannot open the shell either', function () {
    $this->actingAs($this->admin)->get('/accounts/impersonate/'.$this->user->id);
    $this->get('/admin/shell')->assertForbidden();
});

test('refused from a public client address', function () {
    $this->actingAs($this->admin)->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get('/admin/shell')->assertForbidden();
    $this->actingAs($this->admin)->withServerVariables(['REMOTE_ADDR' => '100.90.1.2'])->get('/admin/shell')->assertOk();
});

test('tailscale header required when configured', function () {
    config(['web_shell.require_tailscale_header' => true]);
    $this->actingAs($this->admin)->get('/admin/shell')->assertForbidden();
    $this->actingAs($this->admin)->get('/admin/shell', ['Tailscale-User-Login' => 'a@b.c'])->assertOk();
});

test('opening a shell without a fresh re-auth is refused (423)', function () {
    $this->actingAs($this->admin)->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(423);
    expect(ShellSession::count())->toBe(0);
});

test('wrong password gives no re-auth', function () {
    reauth($this, 'nope')->assertStatus(422);
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(423);
});

test('stale re-auth is refused', function () {
    reauth($this)->assertOk();
    \Illuminate\Support\Facades\Cache::put('web_shell.reauth.'.$this->admin->id, time() - 120, 600);
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(423);
    expect(ShellSession::count())->toBe(0);
});

test('node outside the allow-list is refused even with a fresh re-auth', function (string $node) {
    reauth($this)->assertOk();
    $this->postJson('/admin/shell/sessions', ['node' => $node])->assertStatus(422);
    expect(ShellSession::count())->toBe(0);
})->with(['ds', 'prod', 'root', '51.210.3.107']);

test('root as configured user is refused at open', function () {
    config(['web_shell.nodes.pve.user' => 'root']);
    reauth($this)->assertOk();
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(422);
});

test('open logs who/node/when, and one re-auth opens ONE shell', function () {
    reauth($this)->assertOk();
    $r = $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertOk();
    $s = ShellSession::first();
    expect($s->uid)->toBe($r->json('id'))->and($s->user_id)->toBe($this->admin->id)->and($s->node)->toBe('pve')
        ->and($s->remote_user)->toBe('sky')->and($s->started_at)->not->toBeNull()->and($s->ended_at)->toBeNull();
    // second open reuses nothing
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(423);
});

test('another admin cannot read, type into or close my session', function () {
    reauth($this)->assertOk();
    $id = $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->json('id');
    $other = User::factory()->create(['role' => 'admin']);
    $this->actingAs($other);
    $this->getJson("/admin/shell/sessions/$id/output")->assertNotFound();
    $this->postJson("/admin/shell/sessions/$id/input", ['data' => 'ls'])->assertNotFound();
    $this->deleteJson("/admin/shell/sessions/$id")->assertNotFound();
});

test('every shell.* route runs behind CSRF protection', function () {
    foreach (collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'shell.')) as $r) {
        $resolved = collect(app('router')->resolveMiddleware($r->gatherMiddleware(), $r->excludedMiddleware()))
            ->filter(fn ($m) => is_string($m))->implode(',');
        expect($resolved)->toMatch('/Csrf|RequestForgery/');
    }
});

test('a re-auth opens exactly one shell even when the second open slips past the middleware', function () {
    reauth($this)->assertOk();
    expect(\App\Services\Shell\ShellReauth::consume($this->admin->id))->toBeTrue()
        ->and(\App\Services\Shell\ShellReauth::consume($this->admin->id))->toBeFalse();
});

test('open-shell cap is enforced', function () {
    config(['web_shell.max_open_sessions' => 1]);
    reauth($this)->assertOk();
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertOk();
    reauth($this)->assertOk();
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertStatus(429);
});

test('audit rows survive deleting the account and keep the username', function () {
    reauth($this)->assertOk();
    $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->assertOk();
    $name = $this->admin->username;
    $this->admin->delete();
    $row = ShellSession::first();
    expect($row)->not->toBeNull()->and($row->username)->toBe($name)->and($row->user_id)->toBeNull();
});

test('close ends the row with a reason', function () {
    reauth($this)->assertOk();
    $id = $this->postJson('/admin/shell/sessions', ['node' => 'pve'])->json('id');
    $this->deleteJson("/admin/shell/sessions/$id")->assertOk();
    $s = ShellSession::where('uid', $id)->first();
    expect($s->ended_at)->not->toBeNull()->and($s->end_reason)->toBe('closed');
    $this->postJson("/admin/shell/sessions/$id/input", ['data' => 'ls'])->assertStatus(409);
});

test('the session table has no column that could hold keystrokes', function () {
    $cols = \Illuminate\Support\Facades\Schema::getColumnListing('shell_sessions');
    expect($cols)->not->toContain('input', 'output', 'data', 'keystrokes', 'transcript');
});

test('session id in the URL must be a ulid (no path traversal into the scratch dir)', function () {
    reauth($this)->assertOk();
    $this->getJson('/admin/shell/sessions/..%2F..%2Fetc/output')->assertNotFound();
});
