<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void{
        // Pure derived discovery index: never modify original evidence,
        // timestamps, permissions, identity or scientific admission.
        Schema::create('ii_bulk_reference_link_index',function(Blueprint $t){
            $t->foreignId('reference_id')->constrained('ii_market_reference_evidence')->cascadeOnDelete();
            $t->primary('reference_id');
            $t->string('mapped_identity',37);
            $t->index(['mapped_identity','reference_id'],'ii_bulk_ref_identity_lookup');
        });
        foreach(DB::table('ii_market_reference_evidence')->where('kind','identity')->lazyById(10) as $a){
            if(!is_string($a->payload)||strlen($a->payload)>5000000||!hash_equals($a->sha256,hash('sha256',$a->payload)))continue;
            try{$p=json_decode($a->payload,true,24,JSON_THROW_ON_ERROR);}
            catch(\JsonException){continue;}
            if(!is_array($p)||($p['kind']??null)!=='identity'||($p['subject']??null)!==$a->subject||($p['from']??null)!==$a->from_date||($p['to']??null)!==$a->to_date||!is_array($p['rows']??null)||!array_is_list($p['rows'])||count($p['rows'])!==1||!is_array($p['rows'][0]))continue;
            $id=$p['rows'][0]['identity']??null;
            if(!is_string($id)||!preg_match('/^[A-Z0-9.\-]{1,32}@[A-Z0-9]{4}$/D',$id))continue;
            DB::table('ii_bulk_reference_link_index')->insert(['reference_id'=>$a->id,'mapped_identity'=>$id]);
        }
    }
    public function down():void{Schema::dropIfExists('ii_bulk_reference_link_index');}
};
