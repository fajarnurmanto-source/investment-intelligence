<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_issuer_country_evidence',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('identity',64);$t->string('payload_sha256',64);$t->text('payload');$t->timestamp('observed_at');
   $t->unique(['user_id','identity','payload_sha256']);$t->index(['user_id','identity','observed_at']);
  });
 }
 public function down():void{Schema::dropIfExists('ii_issuer_country_evidence');}
};
