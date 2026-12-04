<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_validation_protocols', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('identity', 32);
            $table->date('holdout_start');
            $table->date('holdout_end');
            $table->char('protocol_sha256', 64);
            $table->text('payload');
            $table->dateTime('registered_at');
            $table->unique(['user_id','identity','holdout_start'], 'ii_validation_protocol_scope_uq');
            $table->unique(['user_id','protocol_sha256'], 'ii_validation_protocol_hash_uq');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ii_validation_protocols');
    }
};
