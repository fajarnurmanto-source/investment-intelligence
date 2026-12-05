<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\PointInTimeFeatureStore;
use App\Services\ProspectiveValidationProtocol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ProspectiveValidationProtocolTest extends TestCase
{
    use RefreshDatabase;
    private function prepareProtocolFixtures(): array {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 00:00:00','UTC'));
        $rows=[];
        foreach(['2330','2317'] as $i=>$code){
            $price=100+$i*10;
            $rows[]=['Date'=>'20250131','Code'=>$code,'Name'=>'Fixture '.$code,'OpeningPrice'=>(string)$price,
                'HighestPrice'=>(string)($price+1),'LowestPrice'=>(string)($price-1),'ClosingPrice'=>(string)$price,'TradeVolume'=>'1000'];
        }
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        $this->travel(1)->days();
        $s=app(PointInTimeFeatureStore::class);
        $a=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-31','2025-01-31','2025-02-02');
        $b=$s->build($u->id,'2317@XTAI','TWSE_DAILY','2025-01-31','2025-01-31','2025-02-02');
        return [$u,$a['id'],$b['id']];
    }
    public function test_prospective_plan_is_idempotent_scoped_and_never_admitted():void{
        [$u,$a,$b]=$this->prepareProtocolFixtures();$s=app(ProspectiveValidationProtocol::class);
        $r=$s->register($u->id,$a,$b,'2025-02-04','2025-03-06');
        self::assertSame('PROSPECTIVE_PLAN_REGISTERED',$r['status']);
        self::assertSame('BEFORE_WINDOW',$r['phase']);
        self::assertFalse($r['holdout_evaluated']);
        self::assertFalse($r['predictive_admitted']);
        self::assertFalse($r['model_training_admitted']);
        self::assertFalse($r['trading_authorized']);
        self::assertSame($r,$s->register($u->id,$a,$b,'2025-02-04','2025-03-06'));
        self::assertDatabaseCount('ii_validation_protocols',1);
        try{$s->register($u->id,$a,$b,'2025-02-04','2025-03-07');self::fail('Scope overwritten');}
        catch(\RuntimeException $e){self::assertSame('II_PROTOCOL_SCOPE_ALREADY_REGISTERED',$e->getMessage());}
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04','UTC'));
        self::assertSame('WINDOW_OPEN',$s->read($u->id,$r['id'])['phase']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-07','UTC'));
        self::assertSame('WINDOW_ENDED_NOT_EVALUATED',$s->read($u->id,$r['id'])['phase']);
        Http::assertNothingSent();
    }
    public function test_protocol_audit_tracks_window_without_claiming_holdout_completion():void{
        [$u,$a,$b]=$this->prepareProtocolFixtures();
        $p=app(ProspectiveValidationProtocol::class)->register($u->id,$a,$b,'2025-02-04','2025-03-06');
        $s=app(\App\Services\ScientificValidationReadiness::class);
        $r=$s->protocolAudit($u->id,$p['id']);
        self::assertSame('BEFORE_WINDOW',$r['phase']);self::assertSame(0,$r['completed_calendar_days']);
        self::assertSame('MATCH_REGISTERED_CODE',$r['competition_code_status']);
        self::assertSame('HASH_AND_SCOPE_VERIFIED',$r['snapshot_lineage']);
        self::assertFalse($r['holdout_evaluated']);self::assertNull($r['real_metrics']);
        self::assertContains('NO_SHADOW_DECISION_EVENTS',$r['blockers']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-10','UTC'));
        self::assertSame(6,$s->protocolAudit($u->id,$p['id'])['completed_calendar_days']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-07','UTC'));
        $r=$s->protocolAudit($u->id,$p['id']);
        self::assertSame('WINDOW_ENDED_NOT_EVALUATED',$r['phase']);self::assertSame(31,$r['completed_calendar_days']);
        self::assertSame('HOLD_PROSPECTIVE_SCIENTIFIC_ADMISSION',$r['status']);
        self::assertFalse($r['model_training_admitted']);self::assertFalse($r['trading_authorized']);
        self::assertNotContains('PROSPECTIVE_WINDOW_NOT_ENDED',$r['blockers']);
        Http::assertNothingSent();
    }
    public function test_past_window_same_identity_owner_and_tamper_fail_closed():void{
        [$u,$a,$b]=$this->prepareProtocolFixtures();$s=app(ProspectiveValidationProtocol::class);
        try{$s->register($u->id,$a,$b,'2025-02-02','2025-03-06');self::fail('Retrospective registration');}
        catch(\InvalidArgumentException $e){self::assertSame('II_PROTOCOL_FUTURE_WINDOW',$e->getMessage());}
        try{$s->register($u->id,$a,$a,'2025-02-04','2025-03-06');self::fail('Same benchmark');}
        catch(\InvalidArgumentException $e){self::assertSame('II_PROTOCOL_BENCHMARK_SCOPE',$e->getMessage());}
        $r=$s->register($u->id,$a,$b,'2025-02-04','2025-03-06');
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        try{$s->read($other->id,$r['id']);self::fail('Cross-owner protocol');}
        catch(\InvalidArgumentException $e){self::assertSame('II_PROTOCOL_OWNER',$e->getMessage());}
        DB::table('ii_validation_protocols')->where('id',$r['id'])->update(['payload'=>'{}']);
        $this->expectExceptionMessage('II_PROTOCOL_INTEGRITY');$s->read($u->id,$r['id']);
    }
}
