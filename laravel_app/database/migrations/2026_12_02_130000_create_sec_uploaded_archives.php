<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('ii_sec_uploaded_archives',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('cik',10);$t->string('source_sha256',64);$t->longText('raw_base64');
   $t->string('source_url',300);$t->string('rights_reference',400);
   $t->unsignedInteger('period_count');$t->timestamp('fetched_at');
   $t->unique(['user_id','cik','source_sha256']);$t->index(['user_id','cik','id']);
  });
 }
 public function down():void {Schema::dropIfExists('ii_sec_uploaded_archives');}
};
