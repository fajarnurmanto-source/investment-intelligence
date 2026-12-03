<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('ii_shadow_decision_events',function(Blueprint $table){
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('protocol_id')->constrained('ii_validation_protocols');
            $table->date('decision_cutoff');
            $table->string('kind',16);
            $table->char('event_sha256',64);
            $table->text('payload');
            $table->dateTime('recorded_at');
            $table->unique(['user_id','protocol_id','decision_cutoff','kind'],'ii_shadow_scope_uq');
            $table->unique(['user_id','event_sha256'],'ii_shadow_hash_uq');
        });
    }
    public function down():void { Schema::dropIfExists('ii_shadow_decision_events'); }
};
