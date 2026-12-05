<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Audit log of web shell sessions: who, which node, when. Never keystrokes or terminal output.
        Schema::create('shell_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 26)->unique();
            // Audit rows outlive the account: no cascade, the username is copied in.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('username', 64)->nullable();
            $table->string('node', 32);
            $table->string('remote_user', 32);
            $table->string('client_ip', 45)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('seen_at')->nullable(); // bridge heartbeat: the reaper (another OS user) reads only this
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shell_sessions');
    }
};
