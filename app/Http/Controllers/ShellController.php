<?php

namespace App\Http\Controllers;

use App\Models\ShellSession;
use App\Services\Shell\ShellNodeException;
use App\Services\Shell\ShellNodes;
use App\Services\Shell\ShellReauth;
use App\Services\Shell\ShellStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Admin-only web shell. Gates: auth, admin, WebShellGate (all routes); WebShellReauth (open). Input goes in POST bodies only. */
class ShellController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Shell/Index', [
            'nodes' => ShellNodes::fromConfig()->available(),
            'idleSeconds' => (int) config('web_shell.idle_seconds'),
            'reauthSeconds' => (int) config('web_shell.reauth_seconds'),
            'recent' => ShellSession::latest('started_at')->limit(10)->get()
                ->map(fn ($s) => [
                    'user' => $s->username, 'node' => $s->node, 'started_at' => $s->started_at,
                    'ended_at' => $s->ended_at, 'end_reason' => $s->end_reason,
                ]),
        ]);
    }

    public function reauth(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check($request->input('password'), $request->user()->getAuthPassword())) {
            return response()->json(['message' => 'Wrong password.'], 422);
        }
        ShellReauth::grant((int) $request->user()->id);

        return response()->json(['ok' => true, 'valid_for' => (int) config('web_shell.reauth_seconds')]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['node' => ['required', 'string']]);
        try {
            $n = ShellNodes::fromConfig()->resolve($data['node']);
            ShellNodes::fromConfig()->sshArgv($n['key']); // key + known_hosts configured
        } catch (ShellNodeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $userId = (int) $request->user()->id;
        $lock = Cache::lock('web_shell.open.'.$userId, 10);
        if (! $lock->get()) {
            return response()->json(['message' => 'Another shell is opening.'], 429);
        }
        try {
            // Atomic: one re-entry opens one shell, and the open-session cap cannot be raced.
            if (! ShellReauth::consume($userId)) {
                return response()->json(['message' => 'Re-enter your password.', 'reauth' => true], 423);
            }
            $open = ShellSession::where('user_id', $userId)->whereNull('ended_at')->count();
            if ($open >= (int) config('web_shell.max_open_sessions')) {
                return response()->json(['message' => 'Too many open shells.'], 429);
            }

            $uid = strtolower((string) Str::ulid());
            $session = ShellSession::create([
                'uid' => $uid, 'user_id' => $userId, 'username' => $request->user()->username, 'node' => $n['key'],
                'remote_user' => $n['user'], 'client_ip' => $request->server('REMOTE_ADDR'), 'started_at' => now(),
            ]);
        } finally {
            $lock->release();
        }
        $store = ShellStore::make();
        $store->create($uid);

        $cmd = sprintf(
            'setsid nohup %s %s laranode:shell-bridge %s >/dev/null 2>&1 &',
            escapeshellarg((string) config('web_shell.php_binary')),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($uid),
        );
        exec($cmd);

        return response()->json(['id' => $session->uid, 'node' => $n['key']]);
    }

    public function output(Request $request, string $session): JsonResponse
    {
        $s = $this->mine($request, $session);
        $store = ShellStore::make();
        $offset = max(0, (int) $request->query('offset', 0));
        $deadline = microtime(true) + 15;

        while (true) {
            if ($store->exists($s->uid)) {
                $store->touchPoll($s->uid);
            }
            $done = $store->exists($s->uid) ? $store->done($s->uid) : ($s->fresh()->end_reason ?? 'gone');
            [$bytes, $next] = $store->exists($s->uid) ? $store->readOut($s->uid, $offset) : ['', $offset];

            // Bridge never came up: close the row instead of leaving it open.
            if ($done === null && ! is_file($store->path($s->uid, 'pid')) && $s->started_at->diffInSeconds(now()) > 10) {
                $s->finish('bridge-failed');
                $done = 'bridge-failed';
            }
            if ($bytes !== '' || $done !== null || microtime(true) >= $deadline) {
                return response()->json(['data' => base64_encode($bytes), 'offset' => $next, 'done' => $done]);
            }
            usleep(100000);
        }
    }

    public function input(Request $request, string $session): JsonResponse
    {
        $s = $this->mine($request, $session);
        abort_unless($s->isOpen(), 409, 'Session ended.');
        $request->validate(['data' => ['required', 'string', 'max:65536']]);
        $ok = ShellStore::make()->sendInput($s->uid, $request->input('data'));

        return response()->json(['ok' => $ok], $ok ? 200 : 409);
    }

    public function close(Request $request, string $session): JsonResponse
    {
        $s = $this->mine($request, $session);
        $store = ShellStore::make();
        if ($store->exists($s->uid)) {
            touch($store->path($s->uid, 'close'));
        }
        $s->finish('closed');

        return response()->json(['ok' => true]);
    }

    private function mine(Request $request, string $uid): ShellSession
    {
        abort_unless(ShellStore::validUid($uid), 404);
        $s = ShellSession::where('uid', strtolower($uid))->where('user_id', $request->user()->id)->first();
        abort_unless($s, 404);

        return $s;
    }
}
