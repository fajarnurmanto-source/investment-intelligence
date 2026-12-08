<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration{
    public function up():void{
        Schema::create('ii_monthly_source_rejections',function(Blueprint $t){
            $t->id();$t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('provider',20);$t->string('code',4);$t->string('month',7);
            $t->string('source_sha256',64);$t->unsignedInteger('bytes');
            $t->string('reason',100);$t->text('source_url');$t->text('rights_reference');
            $t->longText('raw_base64')->nullable();$t->dateTime('observed_at');
            $t->unique(['user_id','provider','code','month','source_sha256'],'ii_month_reject_unique');
        });
    }
    public function down():void{Schema::dropIfExists('ii_monthly_source_rejections');}
};
