<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration{
    public function up():void{
        Schema::create('ii_pit_context_packages',function(Blueprint $t){
            $t->id();$t->foreignId('user_id')->constrained('users');
            $t->foreignId('snapshot_id')->constrained('ii_pit_feature_snapshots');
            $t->string('context_sha256',64);$t->text('payload');$t->timestamp('created_at');
            $t->unique(['user_id','context_sha256']);$t->index(['user_id','snapshot_id']);
        });
    }
    public function down():void{Schema::dropIfExists('ii_pit_context_packages');}
};
