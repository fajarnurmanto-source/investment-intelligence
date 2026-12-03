<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_bulk_market_settings',function(Blueprint $t){
   $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
   $t->boolean('enabled')->default(false);$t->string('source_commit',40);$t->string('rights_reference',500);
   $t->string('provider_status',32)->default('READY');$t->timestamp('next_at')->nullable();
  });
  Schema::create('ii_bulk_market_jobs',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source_commit',40);$t->string('candidate',96);$t->string('status',32);$t->unsignedInteger('attempts')->default(0);
   $t->timestamp('next_at')->nullable();$t->unique(['user_id','source_commit','candidate']);$t->index(['user_id','status','next_at']);
  });
  Schema::create('ii_bulk_market_archives',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source_commit',40);$t->string('blob',40);$t->string('sha256',64);$t->longText('raw_base64');
   $t->string('rights_reference',500);$t->timestamp('acquired_at');
   $t->unique(['user_id','source_commit','blob']);
  });
 }
 public function down():void{Schema::dropIfExists('ii_bulk_market_archives');Schema::dropIfExists('ii_bulk_market_jobs');Schema::dropIfExists('ii_bulk_market_settings');}
};
