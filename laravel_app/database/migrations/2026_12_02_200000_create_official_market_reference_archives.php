<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_official_market_reference_archives',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('source',32);$t->string('subject',32);$t->string('sha256',64);
   $t->longText('compressed_base64');$t->unsignedInteger('raw_bytes');$t->string('source_url',500);
   $t->string('rights_reference',500);$t->timestamp('acquired_at');
   $t->unique(['user_id','source','subject','sha256'],'ii_official_reference_unique');
   $t->index(['user_id','source','subject','acquired_at'],'ii_official_reference_lookup');
  });
  Schema::create('ii_official_market_reference_runs',function(Blueprint $t){
   $t->string('source',32)->primary();$t->string('status',32);$t->timestamp('next_at')->nullable();
  });
 }
 public function down():void{
  Schema::dropIfExists('ii_official_market_reference_runs');Schema::dropIfExists('ii_official_market_reference_archives');
 }
};
