<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_extended_history_policies',function(Blueprint $t){
   $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source',16);$t->boolean('enabled')->default(false);$t->string('rights_reference',500);
   $t->string('status',32)->default('READY');$t->timestamp('next_at')->nullable();
   $t->primary(['user_id','source'],'ii_extended_policy_key');
  });
  Schema::create('ii_extended_history_jobs',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source',16);$t->string('identity',96);$t->string('status',32)->default('QUEUED');
   $t->unsignedInteger('attempts')->default(0);$t->timestamp('next_at')->nullable();
   $t->unique(['user_id','source','identity'],'ii_extended_jobs_unique');
   $t->index(['user_id','source','status','next_at'],'ii_extended_jobs_ready');
  });
 }
 public function down():void{
  Schema::dropIfExists('ii_extended_history_jobs');Schema::dropIfExists('ii_extended_history_policies');
 }
};
