<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_market_reference_evidence',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('kind',24);$t->string('subject',96);$t->date('from_date');$t->date('to_date');
   $t->string('sha256',64);$t->longText('payload');$t->timestamp('observed_at');
   $t->unique(['user_id','kind','subject','sha256'],'ii_reference_evidence_unique');
   $t->index(['user_id','kind','subject','from_date','to_date'],'ii_reference_evidence_lookup');
  });
 }
 public function down():void{Schema::dropIfExists('ii_market_reference_evidence');}
};
