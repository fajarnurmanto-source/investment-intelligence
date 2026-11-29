<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ii_global_catalog_snapshots', function(Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source_commit',40);
            $table->string('payload_sha256',64);
            $table->longText('payload');
            $table->unsignedInteger('row_count');
            $table->timestamp('created_at');
            $table->unique(['user_id','source_commit']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ii_global_catalog_snapshots');
    }
};
