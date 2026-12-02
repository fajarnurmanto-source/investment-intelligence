<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('ii_pit_feature_snapshots',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->string('identity',32);$t->date('decision_cutoff');$t->string('contract',32);
   $t->string('snapshot_sha256',64);$t->longText('payload');$t->timestamp('created_at');
   $t->unique(['user_id','snapshot_sha256'],'ii_pit_snapshot_hash');
   $t->index(['user_id','identity','decision_cutoff','id'],'ii_pit_snapshot_lookup');
  });
  Schema::create('ii_pit_outcome_labels',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->foreignId('snapshot_id')->constrained('ii_pit_feature_snapshots')->cascadeOnDelete();
   $t->date('outcome_date');$t->date('observation_cutoff');
   $t->string('label_sha256',64);$t->longText('payload');$t->timestamp('created_at');
   $t->unique(['user_id','label_sha256'],'ii_pit_label_hash');
   $t->index(['user_id','snapshot_id','outcome_date'],'ii_pit_label_lookup');
  });
 }
 public function down():void {
  Schema::dropIfExists('ii_pit_outcome_labels');Schema::dropIfExists('ii_pit_feature_snapshots');
 }
};
