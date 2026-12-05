<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration{
    public function up():void{
        Schema::create('ii_news_discovery_policies',function(Blueprint $t){
            $t->foreignId('user_id')->primary()->constrained('users');$t->boolean('enabled')->default(false);$t->string('status',32)->default('NOT_RUN');$t->timestamp('next_at')->nullable();
        });
        Schema::create('ii_news_discovery_snapshots',function(Blueprint $t){
            $t->id();$t->foreignId('user_id')->constrained('users');$t->timestamp('observed_at');$t->string('source_sha256',64);$t->string('payload_sha256',64);$t->unsignedInteger('candidate_count');$t->text('payload');$t->index(['user_id','id']);
        });
    }
    public function down():void{Schema::dropIfExists('ii_news_discovery_snapshots');Schema::dropIfExists('ii_news_discovery_policies');}
};
