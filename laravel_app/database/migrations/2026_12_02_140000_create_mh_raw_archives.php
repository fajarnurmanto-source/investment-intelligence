<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('ii_mh_raw_archives',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();$t->string('source_sha256',64);$t->longText('raw_base64');$t->string('source_url',300);$t->string('rights_reference',400);$t->unsignedBigInteger('symbol_id');$t->unsignedInteger('observations');$t->timestamp('fetched_at');$t->unique(['user_id','source_sha256']);
  });
  Schema::create('ii_mh_raw_limits',function(Blueprint $t){$t->string('provider',32)->primary();$t->string('status',32);$t->timestamp('next_attempt_at')->nullable();$t->timestamp('updated_at');});
 }
 public function down():void {Schema::dropIfExists('ii_mh_raw_limits');Schema::dropIfExists('ii_mh_raw_archives');}
};
