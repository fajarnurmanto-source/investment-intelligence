<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('ii_twse_history',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('identity',64);
            $t->date('date');
            foreach(['open','high','low','close','volume'] as $k) $t->double($k);
            $t->string('currency',3);
            $t->string('source_sha256',64);
            $t->unsignedBigInteger('archive_id');
            $t->string('price_basis',64);
            $t->unique(['user_id','identity','date'],'ii_twse_history_unique');
        });
    }
    public function down(): void {Schema::dropIfExists('ii_twse_history');}
};
