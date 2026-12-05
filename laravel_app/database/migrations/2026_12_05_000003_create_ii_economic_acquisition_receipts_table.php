<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration{
    public function up():void{
        Schema::create('ii_economic_acquisition_receipts',function(Blueprint $table){
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('provider',32);
            $table->string('entrypoint',32);
            $table->string('feed_sha256',64);
            $table->timestamp('observed_at');
            $table->unsignedInteger('observations');
            $table->unsignedInteger('inserted');
            $table->index(['user_id','provider','entrypoint','observed_at'],'ii_econ_receipt_scope');
        });
    }
    public function down():void{Schema::dropIfExists('ii_economic_acquisition_receipts');}
};
