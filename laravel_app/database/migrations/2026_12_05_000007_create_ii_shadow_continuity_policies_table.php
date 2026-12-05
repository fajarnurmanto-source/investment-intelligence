<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration{
 public function up():void{
  Schema::create('ii_shadow_continuity_policies',function(Blueprint $t){
   $t->foreignId('user_id')->constrained('users');
   $t->foreignId('protocol_id')->constrained('ii_validation_protocols');
   $t->boolean('enabled')->default(false);
   $t->timestamp('activated_at');
   $t->date('maturity_cursor')->nullable();
   $t->primary(['user_id','protocol_id']);
  });
 }
 public function down():void{Schema::dropIfExists('ii_shadow_continuity_policies');}
};
