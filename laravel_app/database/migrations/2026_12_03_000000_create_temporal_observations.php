<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_temporal_observations',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('domain',24);$t->string('source',32);$t->string('subject',96);
   $t->string('content_sha256',64);$t->string('context_sha256',64)->nullable();$t->timestamp('observed_at');
   $t->index(['user_id','domain','source','subject','observed_at','id'],'ii_temporal_scope_time');
  });
 }
 public function down():void{Schema::dropIfExists('ii_temporal_observations');}
};
