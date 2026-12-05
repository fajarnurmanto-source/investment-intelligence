<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::create('ii_twse_research_plans',function(Blueprint $table){
            $table->foreignId('user_id')->primary()->constrained('users');
            $table->string('target',32);
            $table->string('proxy',32);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
    }
    public function down():void { Schema::dropIfExists('ii_twse_research_plans'); }
};
