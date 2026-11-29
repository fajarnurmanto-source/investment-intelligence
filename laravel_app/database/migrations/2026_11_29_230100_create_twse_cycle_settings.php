<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_twse_cycle_settings',function(Blueprint $t){
            $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->string('status',16)->default('IDLE');
            $t->unsignedInteger('attempts')->default(0);
            $t->date('completed_day')->nullable();
            $t->date('last_source_date')->nullable();
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('updated_at');
        });
    }
    public function down(): void {Schema::dropIfExists('ii_twse_cycle_settings');}
};
