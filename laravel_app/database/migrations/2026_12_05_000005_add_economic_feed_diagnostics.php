<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration{
    public function up():void{
        Schema::table('ii_economic_feed_runs',function(Blueprint $t){
            $t->string('last_reason',64)->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0);
        });
    }
    public function down():void{
        Schema::table('ii_economic_feed_runs',function(Blueprint $t){
            $t->dropColumn(['last_reason','consecutive_failures']);
        });
    }
};
