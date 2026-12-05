<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration{
    public function up():void{
        Schema::create('ii_economic_continuity_policies',function(Blueprint $table){
            $table->foreignId('user_id')->primary()->constrained('users');
            $table->boolean('enabled')->default(false);
            $table->timestamp('updated_at')->nullable();
        });
    }
    public function down():void{Schema::dropIfExists('ii_economic_continuity_policies');}
};
