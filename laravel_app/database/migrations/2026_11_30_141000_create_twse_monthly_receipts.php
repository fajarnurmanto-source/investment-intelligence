<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('ii_twse_history',fn(Blueprint $t)=>$t->string('archive_kind',16)->default('DAILY'));
        Schema::create('ii_twse_monthly_receipts',function(Blueprint $t){
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('code',4);$t->string('month',7);$t->string('status',16);
            $t->longText('raw_base64')->nullable();$t->string('source_sha256',64)->nullable();
            $t->string('source_url',300)->nullable();$t->string('rights_reference',400)->nullable();
            $t->unsignedInteger('observations')->default(0);
            $t->timestamp('next_attempt_at')->nullable();$t->timestamp('updated_at');
            $t->unique(['user_id','code','month']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('ii_twse_monthly_receipts');
        Schema::table('ii_twse_history',fn(Blueprint $t)=>$t->dropColumn('archive_kind'));
    }
};
