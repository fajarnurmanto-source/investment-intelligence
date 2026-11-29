<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_global_history_prices',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('source_commit',40);
            $t->string('identity',64);
            $t->date('date');
            foreach(['open','high','low','close','volume'] as $field) $t->double($field);
            $t->string('currency',3);
            $t->string('price_basis',64);
            $t->string('source_blob',40);
            $t->string('source_sha256',64);
            $t->string('rights_reference',400);
            $t->timestamp('created_at');
            $t->unique(['user_id','source_commit','identity','date'],'ii_global_history_price_unique');
        });
        Schema::create('ii_global_history_archives',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('source_commit',40);
            $t->string('identity',64);
            $t->string('source_blob',40);
            $t->string('source_sha256',64);
            $t->longText('raw_base64');
            $t->string('rights_reference',400);
            $t->timestamp('updated_at');
            $t->unique(['user_id','source_commit','identity'],'ii_global_history_archive_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ii_global_history_archives');
        Schema::dropIfExists('ii_global_history_prices');
    }
};
