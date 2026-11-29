<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_global_archive_policies',function(Blueprint $t){
            $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->string('rights_reference',400);
            $t->string('source_commit',40);
            $t->timestamp('updated_at');
        });
        Schema::create('ii_global_archive_receipts',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('source_commit',40);
            $t->string('identity',64);
            $t->string('status',16);
            $t->unsignedInteger('attempts')->default(0);
            $t->string('source_blob',40)->nullable();
            $t->string('source_sha256',64)->nullable();
            $t->unsignedInteger('observations')->nullable();
            $t->date('last_date')->nullable();
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('updated_at');
            $t->unique(['user_id','source_commit','identity'],'ii_global_archive_receipt_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ii_global_archive_receipts');
        Schema::dropIfExists('ii_global_archive_policies');
    }
};
