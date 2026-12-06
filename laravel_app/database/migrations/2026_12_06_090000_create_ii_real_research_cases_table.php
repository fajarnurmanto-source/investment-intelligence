<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('ii_real_research_cases',function(Blueprint $table){
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('identity',32);
            $table->string('title',120);
            $table->string('content_sha256',64);
            $table->longText('content');
            $table->timestamp('created_at');
            $table->index(['user_id','created_at']);
        });
    }

    public function down():void
    {
        Schema::dropIfExists('ii_real_research_cases');
    }
};
