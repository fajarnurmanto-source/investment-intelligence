<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** A prospective protocol declaration, not a fitted model or an evaluated
 * holdout. Append only through this service, with hash verification on reads. */
final class ProspectiveValidationProtocol
{
    public const CONTRACT='II_PROSPECTIVE_PROTOCOL_V1';
    private function owner(int $owner): void {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_PROTOCOL_OWNER');
        }
    }
    private function encode(array $p): string {
        return json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    }
    public function register(int $owner,int $target,int $benchmark,string $start,string $end): array {
        $this->owner($owner);
        $today=now('UTC')->toDateString();
        if (!UnifiedHistoricalMarketData::date($start)||!UnifiedHistoricalMarketData::date($end)||$start<=$today||$end<=$start
            ||(new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($end))->days>730
            ||(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days<30
            ||(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days>366) {
            throw new \InvalidArgumentException('II_PROTOCOL_FUTURE_WINDOW');
        }
        return DB::transaction(function()use($owner,$target,$benchmark,$start,$end,$today){
            $s=app(PointInTimeFeatureStore::class);
            $a=$s->read($owner,$target);$b=$s->read($owner,$benchmark);
            $ma=$a['market']['evidence']??null;$mb=$b['market']['evidence']??null;
            if(!$ma||!$mb||$a['identity']===$b['identity']||$a['decision_cutoff']!==$b['decision_cutoff']
                ||$a['decision_cutoff']>$today||$a['selected_source']!==$b['selected_source']
                ||$ma['currency']!==$mb['currency']||$ma['price_basis']!==$mb['price_basis']
                ||substr(strrchr($a['identity'],'@'),1)!==substr(strrchr($b['identity'],'@'),1)
                ||($a['market']['anchor']['date']??null)!==$a['to']||($b['market']['anchor']['date']??null)!==$b['to']
                ||$a['to']!==$b['to']||$a['from']!==$b['from']
                ||($ma['observation_dates_sha256']??null)!==($mb['observation_dates_sha256']??null)
                ||!is_string($ma['observation_dates_sha256']??null)) {
                throw new \InvalidArgumentException('II_PROTOCOL_BENCHMARK_SCOPE');
            }
            $defs=app(PredictiveModelCompetition::class)->definitions();
            $scope=['user_id'=>$owner,'identity'=>$a['identity'],'holdout_start'=>$start];
            $prior=DB::table('ii_validation_protocols')->where($scope)->first();
            $registered=$prior?->registered_at??now('UTC')->format('Y-m-d H:i:s');
            if($prior)$this->read($owner,(int)$prior->id);
            $payload=['contract'=>self::CONTRACT,'identity'=>$a['identity'],'benchmark_identity'=>$b['identity'],
                'target_snapshot_id'=>$target,'target_snapshot_sha256'=>$a['snapshot_sha256'],
                'benchmark_snapshot_id'=>$benchmark,'benchmark_snapshot_sha256'=>$b['snapshot_sha256'],
                'source'=>$a['selected_source'],'currency'=>$ma['currency'],'price_basis'=>$ma['price_basis'],
                'holdout_start'=>$start,'holdout_end'=>$end,'registered_at'=>$registered,'benchmark_status'=>'COMPARABLE_INSTRUMENT_PROXY_NOT_VALIDATED_INDEX','cohort_scope'=>'SINGLE_INSTRUMENT_RESEARCH_ONLY',
                'candidate_models'=>$defs['models'],'competition_contract'=>$defs['contract'],
                'competition_code_sha256'=>hash_file('sha256',(new \ReflectionClass(PredictiveModelCompetition::class))->getFileName()),
                'selection_metric'=>'MAE','minimum_relative_validation_improvement'=>0.05,
                'outcome_rule'=>'FIVE_VERIFIED_TRADING_SESSIONS_TOTAL_RETURN_REQUIRED_NOT_AVAILABLE',
                'purge_rule'=>'OUTCOME_AND_OBSERVATION_AND_CREATION_STRICTLY_BEFORE_TEST',
                'cost_stress_bps_roundtrip'=>[0,20,50],'cost_status'=>'ILLUSTRATIVE_NOT_VERIFIED_EXECUTION_COST',
                'multiple_test_rule'=>'ALL_ATTEMPTS_RETAINED_CORRECTION_REQUIRED_BEFORE_ADMISSION',
                'status'=>'PROSPECTIVE_PLAN_REGISTERED','decision'=>'ABSTAIN','predictive_admitted'=>false,
                'model_training_admitted'=>false,'trading_authorized'=>false];
            $raw=$this->encode($payload);$sha=hash('sha256',$raw);
            // Same target/start cannot silently switch benchmark, horizon or code.
            DB::table('ii_validation_protocols')->insertOrIgnore([
                'user_id'=>$owner,'identity'=>$a['identity'],'holdout_start'=>$start,'holdout_end'=>$end,
                'protocol_sha256'=>$sha,'payload'=>$raw,'registered_at'=>$registered]);
            $row=DB::table('ii_validation_protocols')->where(['user_id'=>$owner,'identity'=>$a['identity'],'holdout_start'=>$start])->first();
            if(!$row||!hash_equals($sha,$row->protocol_sha256)||$row->payload!==$raw) {
                throw new \RuntimeException('II_PROTOCOL_SCOPE_ALREADY_REGISTERED');
            }
            return $this->read($owner,(int)$row->id);
        });
    }
    public function read(int $owner,int $id):array {
        $this->owner($owner);
        $r=DB::table('ii_validation_protocols')->where(['user_id'=>$owner,'id'=>$id])->first();
        if(!$r)throw new \InvalidArgumentException('II_PROTOCOL_NOT_FOUND');
        if(!hash_equals($r->protocol_sha256,hash('sha256',$r->payload)))throw new \RuntimeException('II_PROTOCOL_INTEGRITY');
        $p=json_decode($r->payload,true,32,JSON_THROW_ON_ERROR);
        if($p['contract']!==self::CONTRACT||$p['identity']!==$r->identity||$p['holdout_start']!==$r->holdout_start
            ||$p['holdout_end']!==$r->holdout_end||$p['registered_at']!==$r->registered_at
            ||$r->registered_at>now('UTC')->format('Y-m-d H:i:s')||$r->registered_at>=$p['holdout_start'].' 00:00:00'
            ||$p['predictive_admitted']!==false||$p['model_training_admitted']!==false||$p['trading_authorized']!==false) {
            throw new \RuntimeException('II_PROTOCOL_PARITY');
        }
        $today=now('UTC')->toDateString();
        $phase=$today<$p['holdout_start']?'BEFORE_WINDOW':($today<=$p['holdout_end']?'WINDOW_OPEN':'WINDOW_ENDED_NOT_EVALUATED');
        return $p+['id'=>$id,'protocol_sha256'=>$r->protocol_sha256,'registered_at'=>$r->registered_at,
            'phase'=>$phase,'holdout_evaluated'=>false,'requests'=>0];
    }
}
