<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_global_price_archives',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('identity',64);
            $t->string('source',64);
            $t->string('source_sha256',64);
            $t->string('payload_sha256',64);
            $t->string('rights_reference',400);
            $t->string('currency',3);
            $t->string('price_basis',64);
            $t->date('last_date');
            $t->unsignedInteger('observations');
            $t->longText('payload');
            $t->timestamp('created_at');
            $t->unique(['user_id','identity','source','source_sha256'],'ii_global_price_version_unique');
        });
        Schema::create('ii_global_watchlist',function(Blueprint $t){
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('identity',64);
            $t->timestamp('created_at');
            $t->primary(['user_id','identity']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ii_global_watchlist');
        Schema::dropIfExists('ii_global_price_archives');
    }
};
