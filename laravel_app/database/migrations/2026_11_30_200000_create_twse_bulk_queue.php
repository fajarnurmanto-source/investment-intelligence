<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('ii_twse_bulk_jobs',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('code',4);$t->string('month',7);$t->string('status',24)->default('QUEUED');
   $t->unsignedInteger('attempts')->default(0);$t->timestamp('next_attempt_at')->nullable();
   $t->string('last_reason',80)->nullable();$t->timestamp('updated_at');
   $t->unique(['user_id','code','month']);$t->index(['user_id','status','next_attempt_at']);
  });
  Schema::create('ii_twse_bulk_settings',function(Blueprint $t){
   $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
   $t->boolean('enabled')->default(false);$t->timestamp('updated_at');
  });
  Schema::create('ii_finmind_history_receipts',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('code',4);$t->string('month',7);$t->string('status',24);
   $t->longText('raw_base64')->nullable();$t->string('source_sha256',64)->nullable();
   $t->string('source_url',300)->nullable();$t->string('rights_reference',400)->nullable();
   $t->unsignedInteger('observations')->default(0);$t->timestamp('next_attempt_at')->nullable();$t->timestamp('updated_at');
   $t->unique(['user_id','code','month']);
  });
 }
 public function down(): void {
  Schema::dropIfExists('ii_finmind_history_receipts');Schema::dropIfExists('ii_twse_bulk_settings');Schema::dropIfExists('ii_twse_bulk_jobs');
 }
};
