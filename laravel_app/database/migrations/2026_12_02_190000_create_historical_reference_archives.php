<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('ii_historical_reference_archives',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('reference',24);$t->string('source_commit',40);$t->string('source_blob',40);
   $t->string('source_sha256',64);$t->longText('raw_base64');$t->string('rights_reference',500);
   $t->unsignedInteger('observations');$t->date('first_date');$t->date('last_date');$t->timestamp('acquired_at');
   $t->unique(['user_id','reference','source_commit']);
  });
  Schema::create('ii_historical_reference_runs',function(Blueprint $t){
   $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();$t->string('reference',24);
   $t->string('status',32);$t->timestamp('next_at')->nullable();$t->primary(['user_id','reference']);
  });
 }
 public function down():void {Schema::dropIfExists('ii_historical_reference_runs');Schema::dropIfExists('ii_historical_reference_archives');}
};
