<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
  Schema::create('ii_local_evidence_documents',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('document_sha256',64);$t->string('raw_sha256',64);
   $t->text('metadata');$t->longText('raw_text');$t->timestamp('observed_at');
   $t->unique(['user_id','document_sha256'],'ii_local_document_digest');
   $t->index(['user_id','observed_at','id'],'ii_local_document_cutoff');
  });
 }
 public function down():void{Schema::dropIfExists('ii_local_evidence_documents');}
};
