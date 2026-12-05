<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShellSession extends Model
{
    protected $fillable = ['uid', 'user_id', 'username', 'node', 'remote_user', 'client_ip', 'started_at', 'seen_at', 'ended_at', 'end_reason'];

    protected $casts = ['started_at' => 'datetime', 'seen_at' => 'datetime', 'ended_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function heartbeat(): void
    {
        static::where('id', $this->id)->whereNull('ended_at')->update(['seen_at' => now()]);
    }

    /** Idempotent: the first reason wins. */
    public function finish(string $reason): void
    {
        static::where('id', $this->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => $reason]);
        $this->refresh();
    }
}
