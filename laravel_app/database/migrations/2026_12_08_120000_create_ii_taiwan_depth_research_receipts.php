<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void{
        Schema::create('ii_taiwan_depth_research_receipts',function(Blueprint $t){
            $t->id();$t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('scope_sha256',64);$t->string('manifest_sha256',64);$t->string('input_sha256',64);
            $t->text('payload');$t->string('payload_sha256',64);$t->dateTime('created_at');
            $t->unique(['user_id','scope_sha256','manifest_sha256'],'ii_tw_depth_unique');
            $t->index(['user_id','scope_sha256','id'],'ii_tw_depth_latest');
        });
    }
    public function down():void{Schema::dropIfExists('ii_taiwan_depth_research_receipts');}
};
