<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('ii_economic_event_versions',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('provider',32);$t->string('event_key',64);$t->string('version_hash',64);
   $t->string('category',32);$t->string('title',500);$t->string('source_url',1000);
   $t->timestamp('published_at');$t->timestamp('observed_at');
   $t->string('feed_sha256',64);$t->text('payload');
   $t->unique(['user_id','provider','event_key','version_hash']);
   $t->index(['user_id','published_at']);
  });
  Schema::create('ii_economic_feed_runs',function(Blueprint $t){
   $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('provider',32);$t->string('status',32);$t->timestamp('next_at');
   $t->unsignedInteger('inserted')->default(0);$t->string('feed_sha256',64)->nullable();
   $t->primary(['user_id','provider']);
  });
 }
 public function down():void {Schema::dropIfExists('ii_economic_feed_runs');Schema::dropIfExists('ii_economic_event_versions');}
};
