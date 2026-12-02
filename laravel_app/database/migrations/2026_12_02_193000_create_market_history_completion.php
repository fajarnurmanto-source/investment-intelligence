<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::table('ii_bulk_market_archives',function(Blueprint $t){$t->string('encoding',16)->default('base64');});
  Schema::create('ii_market_history_evidence',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source',32);$t->string('identity',96);$t->string('sha256',64);
   $t->longText('compressed_base64');$t->unsignedInteger('raw_bytes');
   $t->string('source_url',1000);$t->timestamp('acquired_at');
   $t->unique(['user_id','source','identity','sha256'],'ii_market_evidence_unique');
   $t->index(['user_id','source','identity','acquired_at'],'ii_market_evidence_lookup');
  });
  Schema::create('ii_market_history_runs',function(Blueprint $t){
   $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source',32);$t->string('identity',96);$t->string('status',32);$t->timestamp('next_at')->nullable();
   $t->primary(['user_id','source','identity'],'ii_market_runs_key');
  });
 }
 public function down():void{
  Schema::dropIfExists('ii_market_history_runs');Schema::dropIfExists('ii_market_history_evidence');
  Schema::table('ii_bulk_market_archives',function(Blueprint $t){$t->dropColumn('encoding');});
 }
};
