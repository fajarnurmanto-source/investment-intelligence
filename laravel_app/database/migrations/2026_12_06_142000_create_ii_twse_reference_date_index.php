<?php
use App\Services\TwseReferenceDateIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void{
        Schema::create(TwseReferenceDateIndex::TABLE,function(Blueprint $t){
            $t->foreignId('archive_id')->primary()->constrained('ii_official_market_reference_archives')->cascadeOnDelete();
            $t->string('first_date',10);$t->string('last_date',10);$t->string('scope_sha256',64);
            $t->index(['first_date','last_date'],'ii_twse_ref_date_range');
        });
        // Never rewrite or remove originals. Unreadable old archives stay
        // unindexed; operational readers fail closed on those omissions.
        foreach(DB::table('ii_official_market_reference_archives')->whereIn('source',TwseReferenceDateIndex::SOURCES)->lazyById(10) as $a){
            try{$scope=TwseReferenceDateIndex::describe($a);}
            catch(\RuntimeException|\InvalidArgumentException|\JsonException){continue;}
            TwseReferenceDateIndex::persist($scope);
        }
    }
    public function down():void{Schema::dropIfExists(TwseReferenceDateIndex::TABLE);}
};
