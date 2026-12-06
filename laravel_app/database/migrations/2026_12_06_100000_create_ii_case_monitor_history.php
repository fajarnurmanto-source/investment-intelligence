<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('ii_case_monitor_policies',function(Blueprint $table){
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('ii_case_monitor_checks',function(Blueprint $table){
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('case_id')->constrained('ii_real_research_cases')->restrictOnDelete();
            $table->date('check_date');
            $table->timestamp('checked_at');
            $table->string('entrypoint',24);
            $table->string('status',32);
            $table->string('saved_sha256',64)->nullable();
            $table->string('report_sha256',64)->nullable();
            $table->string('content_sha256',64)->nullable();
            $table->longText('content')->nullable();
            $table->unique(['user_id','case_id','check_date']);
            $table->index(['user_id','check_date']);
        });
    }
    public function down():void
    {
        if(\Illuminate\Support\Facades\DB::table('ii_case_monitor_checks')->exists())throw new \RuntimeException('II_CASE_MONITOR_HISTORY_PRESERVE');
        Schema::dropIfExists('ii_case_monitor_checks');
        Schema::dropIfExists('ii_case_monitor_policies');
    }
};
