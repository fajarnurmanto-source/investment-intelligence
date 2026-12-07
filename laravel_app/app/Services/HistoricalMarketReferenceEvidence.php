<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Owner-attested, source-linked reference packages. These are not independent
 * verification of exchange/issuer claims. Distinct revisions remain immutable.
 * No inferred corporate actions, delisting values or ticker continuity. */
final class HistoricalMarketReferenceEvidence
{
    public const MAX_RECONCILIATION_ROWS=40000;
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_REFERENCE_OWNER');
    }
    private static function validIdentity(string $id):bool{
        return preg_match('/^[A-Z0-9.\-]{1,32}@[A-Z0-9]{4}$/D',$id)===1;
    }
    private static function day(mixed $v):bool{
        return is_string($v)&&UnifiedHistoricalMarketData::date($v);
    }
    private static function number(mixed $v):bool{
        return (is_int($v)||is_float($v))&&is_finite((float)$v);
    }
    public static function validate(array $p):void{
        $kind=$p['kind']??null;$subject=$p['subject']??null;
        if(!in_array($kind,['calendar','identity','security_identity','actions','lifecycle'],true)||!is_string($subject)||!self::day($p['from']??null)||!self::day($p['to']??null)||$p['from']>$p['to']||$p['to']>=now('UTC')->toDateString())throw new \InvalidArgumentException('II_REFERENCE_SCOPE');
        $url=$p['source_url']??null;$u=is_string($url)?parse_url($url):false;
        if(!$u||strlen($url)>1000||($u['scheme']??null)!=='https'||empty($u['host'])||isset($u['user'])||isset($u['pass'])||isset($u['port'])||preg_match('/[\x00-\x20\x7f]/',$url)||($p['rights_confirmed']??null)!==true||($p['coverage_attested']??null)!==true)throw new \InvalidArgumentException('II_REFERENCE_PROVENANCE');
        $rows=$p['rows']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>20000)throw new \InvalidArgumentException('II_REFERENCE_ROWS');
        if($kind==='security_identity'){
            if(!self::validIdentity($subject)||count($rows)!==1||!is_array($rows[0]))throw new \InvalidArgumentException('II_REFERENCE_SECURITY_IDENTITY');
            $r=$rows[0];
            if(($r['identity']??null)!==$subject||!is_string($r['security_id']??null)||!preg_match('/^[A-Z0-9:_\-]{3,80}$/D',$r['security_id'])||!is_string($r['issuer_id']??null)||!preg_match('/^[A-Z0-9:_\-]{3,80}$/D',$r['issuer_id'])||!in_array($r['listing_status']??null,['LISTED','DELISTED','UNKNOWN'],true))throw new \InvalidArgumentException('II_REFERENCE_SECURITY_IDENTITY');
            return;
        }
        if($kind==='identity'){
            BulkMarketArchive::spec($subject);
            if(count($rows)!==1||!is_array($rows[0])||!is_string($rows[0]['identity']??null)||!self::validIdentity($rows[0]['identity'])||!is_string($rows[0]['issuer_id']??null)||!preg_match('/^[A-Z0-9:_\-]{3,80}$/D',$rows[0]['issuer_id'])||!in_array($rows[0]['listing_status']??null,['LISTED','DELISTED','UNKNOWN'],true))throw new \InvalidArgumentException('II_REFERENCE_IDENTITY');
            return;
        }
        if($kind==='calendar'){
            if(!preg_match('/^[A-Z0-9]{4}$/D',$subject))throw new \InvalidArgumentException('II_REFERENCE_MIC');
        }elseif(!self::validIdentity($subject))throw new \InvalidArgumentException('II_REFERENCE_IDENTITY');
        $previous='';
        foreach($rows as $r){
            if(!is_array($r)||!self::day($r['date']??null)||$r['date']<$p['from']||$r['date']>$p['to']||$r['date']<=$previous)throw new \InvalidArgumentException('II_REFERENCE_DATE');
            $previous=$r['date'];
            if($kind==='lifecycle'){
                $type=$r['type']??null;
                if(!in_array($type,['LISTING','TICKER_CHANGE','EXCHANGE_TRANSFER','MERGER','SPINOFF','DELISTING','RELISTING','LIQUIDATION'],true)||!is_string($r['security_id']??null)||!preg_match('/^[A-Z0-9:_\\-]{3,80}$/D',$r['security_id'])||!is_string($r['issuer_id']??null)||!preg_match('/^[A-Z0-9:_\\-]{3,80}$/D',$r['issuer_id']))throw new \InvalidArgumentException('II_REFERENCE_LIFECYCLE');
                foreach(['successor_identity','successor_security_id','cash_per_old','shares_per_old','currency'] as $f)if(!array_key_exists($f,$r))throw new \InvalidArgumentException('II_REFERENCE_LIFECYCLE_TERMS');
                if(($r['successor_identity']!==null&&(!is_string($r['successor_identity'])||!self::validIdentity($r['successor_identity'])))||($r['successor_security_id']!==null&&(!is_string($r['successor_security_id'])||!preg_match('/^[A-Z0-9:_\\-]{3,80}$/D',$r['successor_security_id'])))||($r['currency']!==null&&(!is_string($r['currency'])||!preg_match('/^[A-Z]{3}$/D',$r['currency']))))throw new \InvalidArgumentException('II_REFERENCE_LIFECYCLE_TERMS');
                foreach(['cash_per_old','shares_per_old'] as $f)if($r[$f]!==null&&(!self::number($r[$f])||$r[$f]<0))throw new \InvalidArgumentException('II_REFERENCE_LIFECYCLE_TERMS');
                if(($r['cash_per_old']!==null&&$r['currency']===null)||($r['shares_per_old']!==null&&$r['shares_per_old']>0&&($r['successor_security_id']===null||$r['successor_identity']===null)))throw new \InvalidArgumentException('II_REFERENCE_LIFECYCLE_TERMS');
            }
            if($kind==='actions'){
                $type=$r['type']??null;
                if(!in_array($type,['SPLIT','REVERSE_SPLIT','BONUS','CASH_DIVIDEND','STOCK_DIVIDEND','COMBINED','RIGHTS','MERGER','SPINOFF','DELISTING','OTHER'],true))throw new \InvalidArgumentException('II_REFERENCE_ACTION');
                if(in_array($type,['RIGHTS','MERGER','SPINOFF','DELISTING','OTHER'],true))continue;
                if(!self::number($r['new_per_old']??null)||$r['new_per_old']<=0||!self::number($r['cash_per_old']??null)||$r['cash_per_old']<0||($type==='CASH_DIVIDEND'&&($r['new_per_old']!=1||$r['cash_per_old']<=0)))throw new \InvalidArgumentException('II_REFERENCE_RATIO');
                // The ratio is total new shares per old share, not a
                // reported dividend percentage. Reject contradictory labels:
                // cash-in-lieu and other mixed terms need explicit review.
                $ratio=$r['new_per_old'];$cash=$r['cash_per_old'];
                $consistent=match($type){
                    'SPLIT','BONUS','STOCK_DIVIDEND'=>$ratio>1&&$cash==0,
                    'REVERSE_SPLIT'=>$ratio<1&&$cash==0,
                    'CASH_DIVIDEND'=>$ratio==1&&$cash>0,
                    'COMBINED'=>$ratio!=1&&$cash>0,
                    default=>false,
                };
                if(!$consistent)throw new \InvalidArgumentException('II_REFERENCE_ACTION_TERMS');
            }
        }
    }
    public function import(int $owner,string $raw):array{
        $this->owner($owner);
        if($raw===''||strlen($raw)>5000000)throw new \InvalidArgumentException('II_REFERENCE_BYTES');
        $p=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if(!is_array($p))throw new \InvalidArgumentException('II_REFERENCE_JSON');
        self::validate($p);
        $hash=hash('sha256',$raw);
        $n=DB::transaction(function()use($owner,$p,$hash,$raw){
            $this->owner($owner);
            $key=['user_id'=>$owner,'kind'=>$p['kind'],'subject'=>$p['subject'],'sha256'=>$hash];
            $n=DB::table('ii_market_reference_evidence')->insertOrIgnore($key+['from_date'=>$p['from'],'to_date'=>$p['to'],'payload'=>$raw,'observed_at'=>now('UTC')]);
            if($p['kind']==='identity'){
                $a=DB::table('ii_market_reference_evidence')->where($key)->first();
                if(!$a||$a->payload!==$raw||$a->from_date!==$p['from']||$a->to_date!==$p['to'])throw new \RuntimeException('II_REFERENCE_PARITY');
                DB::table('ii_bulk_reference_link_index')->insertOrIgnore(['reference_id'=>$a->id,'mapped_identity'=>$p['rows'][0]['identity']]);
                if(DB::table('ii_bulk_reference_link_index')->where('reference_id',$a->id)->value('mapped_identity')!==$p['rows'][0]['identity'])throw new \RuntimeException('II_REFERENCE_INDEX_CONFLICT');
            }
            return $n;
        });
        return ['status'=>'OWNER_ATTESTED_REFERENCE','inserted'=>$n,'sha256'=>$hash,'requests'=>0,'predictive_admitted'=>false];
    }
    public function covering(int $owner,string $kind,string $subject,string $from,string $to,?string $asOf=null):array{
        $this->owner($owner);
        if(!self::day($from)||!self::day($to)||$from>$to||($asOf!==null&&!self::day($asOf)))throw new \InvalidArgumentException('II_REFERENCE_RANGE');
        $q=DB::table('ii_market_reference_evidence')->where(['user_id'=>$owner,'kind'=>$kind,'subject'=>$subject])->where('from_date','<=',$to)->where('to_date','>=',$from);
        if($asOf!==null)$q->where('observed_at','<',$asOf.' 00:00:00');
        $results=[];$bytes=0;$rowCount=0;
        foreach($q->orderByDesc('id')->limit(101)->cursor() as $a){
            if(count($results)>=100||($bytes+=strlen($a->payload))>20000000)throw new \RuntimeException('II_REFERENCE_TOO_MANY_VERSIONS');
            if(strlen($a->payload)>5000000||!hash_equals($a->sha256,hash('sha256',$a->payload)))throw new \RuntimeException('II_REFERENCE_INTEGRITY');
            $p=json_decode($a->payload,true,24,JSON_THROW_ON_ERROR);self::validate($p);
            if($p['kind']!==$a->kind||$p['subject']!==$a->subject||$p['from']!==$a->from_date||$p['to']!==$a->to_date)throw new \RuntimeException('II_REFERENCE_PARITY');
            $rows=in_array($p['kind'],['identity','security_identity'],true)?$p['rows']:array_values(array_filter($p['rows'],fn($r)=>$r['date']>=$from&&$r['date']<=$to));
            // JSON expansion costs substantially more RAM than stored bytes.
            // Never truncate older overlapping rows to fit the memory budget.
            if(($rowCount+=count($rows))>self::MAX_RECONCILIATION_ROWS)throw new \RuntimeException('II_REFERENCE_RECONCILIATION_ROW_LIMIT');
            $results[]=['rows'=>$rows,'from'=>$p['from'],'to'=>$p['to'],'source_url'=>$p['source_url'],'sha256'=>$a->sha256,'observed_at'=>$a->observed_at];
        }
        if(count($results)>100)throw new \RuntimeException('II_REFERENCE_TOO_MANY_VERSIONS');
        if(!$results)return ['status'=>'MISSING','rows'=>null,'sources'=>[]];
        $sources=array_map(fn($r)=>array_diff_key($r,['rows'=>true]),$results);
        // Cover the exact calendar interval, not merely dates containing rows.
        // Empty action/lifecycle packages are meaningful attestations of scope,
        // not inferred absences. Compare every overlapping window, including
        // omissions; no latest-version override or bridging unknown days.
        usort($results,fn($a,$b)=>strcmp($a['from'],$b['from'])?:strcmp($a['to'],$b['to']));
        $identity=in_array($kind,['identity','security_identity'],true);
        $merged=[];$first=null;$end=null;$gap=false;$conflict=false;$segments=0;
        foreach($results as $r){
            $lo=max($from,$r['from']);$hi=min($to,$r['to']);
            if($end===null||$lo>(new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d')){
                $segments++;
                if($end!==null||$lo!==$from)$gap=true;
            }
            if($identity){
                $first??=$r['rows'];
                // Even adjacent differing aliases must not be collapsed into
                // one historical security. Explicit transitions remain held.
                if($r['rows']!==$first)$conflict=true;
            }else{
                if($end!==null&&$lo<=$end){
                    $overlapEnd=min($hi,$end);
                    $expected=array_filter($merged,fn($v)=>$v['date']>=$lo&&$v['date']<=$overlapEnd);
                    ksort($expected,SORT_STRING);
                    $actual=array_values(array_filter($r['rows'],fn($v)=>$v['date']<=$overlapEnd));
                    if(array_values($expected)!==$actual)$conflict=true;
                }
                foreach($r['rows'] as $row)$merged[$row['date']]=$row;
            }
            $end=max($end??$hi,$hi);
        }
        if($end!==$to)$gap=true;
        ksort($merged,SORT_STRING);
        $status=$conflict?'CONFLICT':($gap?'PARTIAL_COVERAGE':'OWNER_ATTESTED_REFERENCE');
        return ['status'=>$status,'rows'=>$status==='OWNER_ATTESTED_REFERENCE'?($identity?$first:array_values($merged)):null,'sources'=>$sources,'coverage_segments'=>$segments,'coverage_complete'=>!$gap,'independent_verification'=>false];
    }
    /** Discover explicitly attested candidate links, never infer from symbols.
     * The derived index is discovery only; reread every original candidate revision.
     * Missing index coverage fails closed rather than silently losing identities. */
    public function bulkLinks(int $owner,string $identity,string $from,string $to,?string $asOf=null):array{
        $this->owner($owner);
        if(!self::validIdentity($identity)||!self::day($from)||!self::day($to)||$from>$to||($asOf!==null&&(!self::day($asOf)||$to>=$asOf)))throw new \InvalidArgumentException('II_REFERENCE_RANGE');
        $base=['status'=>'NO_ATTESTED_LINK','candidates'=>[],'examined'=>0,'requests'=>0,'historical_identity_verified'=>false];
        $q=DB::table('ii_market_reference_evidence as e')->leftJoin('ii_bulk_reference_link_index as i','i.reference_id','=','e.id')
            ->where('e.user_id',$owner)->where('e.kind','identity')->where('e.from_date','<=',$to)->where('e.to_date','>=',$from);
        if($asOf!==null)$q->where('e.observed_at','<',$asOf.' 00:00:00');
        if((clone $q)->whereNull('i.reference_id')->exists())return array_replace($base,['status'=>'HOLD_MAPPING_INDEX_INCOMPLETE']);
        $subjects=$q->where('i.mapped_identity',$identity)->distinct()->orderBy('e.subject')->limit(11)->pluck('e.subject')->all();
        if(count($subjects)>10)return array_replace($base,['status'=>'HOLD_MAPPING_SCAN_LIMIT']);
        foreach($subjects as $subject){
            if(BulkMarketArchive::spec($subject)['is_index'])continue;
            $mapping=$this->covering($owner,'identity',$subject,$from,$to,$asOf);
            $base['examined']+=count($mapping['sources']);
            $row=$mapping['rows'][0]??null;
            $base['candidates'][]=['candidate'=>$subject,'status'=>$mapping['status'],'mapping_matches'=>$row!==null&&$row['identity']===$identity&&$row['listing_status']==='LISTED','issuer_id'=>$row['issuer_id']??null,'sources'=>$mapping['sources']];
        }
        $base['status']=$base['candidates']?'ATTESTED_CANDIDATES_ONLY':'NO_ATTESTED_LINK';
        return $base;
    }
    /** A ticker is an alias, not a durable security ID. Only owner-attested
     * full-interval mapping is exposed, and never as independent verification. */
    public function securityContext(int $owner,string $identity,string $from,string $to,?string $asOf=null):array{
        $this->owner($owner);
        if(!self::validIdentity($identity)||!self::day($from)||!self::day($to)||$from>$to||($asOf!==null&&(!self::day($asOf)||$to>=$asOf)))throw new \InvalidArgumentException('II_REFERENCE_SECURITY_SCOPE');
        $mapping=$this->covering($owner,'security_identity',$identity,$from,$to,$asOf);
        $lifecycle=$this->covering($owner,'lifecycle',$identity,$from,$to,$asOf);
        $row=$mapping['rows'][0]??null;$status=$mapping['status'];
        // Unknown or contradictory lifecycle coverage cannot certify continuity.
        if($row!==null&&($row['listing_status']!=='LISTED'||$lifecycle['status']==='CONFLICT'||$lifecycle['status']==='PARTIAL_COVERAGE'||!empty($lifecycle['rows']))){
            $row=null;$status='HOLD_LIFECYCLE_REVIEW';
        }
        return ['alias'=>$identity,'security_id'=>$row['security_id']??null,'issuer_id'=>$row['issuer_id']??null,'listing_status'=>$row['listing_status']??'UNKNOWN',
            'status'=>$status,'mapping_evidence'=>$mapping,'lifecycle_evidence'=>$lifecycle,
            'historical_identity_verified'=>false,'continuous_listing_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    public function returns(int $owner,string $identity,array $rows,?string $asOf=null):array{
        $this->owner($owner);
        if(!self::validIdentity($identity)||!array_is_list($rows)||count($rows)>20000)throw new \InvalidArgumentException('II_REFERENCE_RETURN_SCOPE');
        $previous='';
        foreach($rows as $row){
            if(!is_array($row)||!self::day($row['date']??null)||$row['date']<=$previous||$row['date']>=now('UTC')->toDateString()||
                !is_numeric($row['close']??null)||!is_finite((float)$row['close'])||(float)$row['close']<=0)throw new \InvalidArgumentException('II_REFERENCE_RETURN_ROW');
            $previous=$row['date'];
        }
        if(count($rows)<2)return ['status'=>'INSUFFICIENT','rows'=>[],'predictive_admitted'=>false];
        $from=$rows[0]['date'];$to=$rows[array_key_last($rows)]['date'];
        if($asOf!==null&&(!self::day($asOf)||$to>=$asOf))throw new \InvalidArgumentException('II_REFERENCE_RANGE');
        $p=$this->covering($owner,'actions',$identity,$from,$to,$asOf);
        $calendar=$this->covering($owner,'calendar',substr(strrchr($identity,'@'),1),$from,$to,$asOf);
        if($p['rows']===null||$calendar['rows']===null||array_column($calendar['rows'],'date')!==array_column($rows,'date'))return ['status'=>'HOLD_MISSING_OR_CONFLICTING_COVERAGE','rows'=>[],'action_sources'=>$p['sources'],'calendar_sources'=>$calendar['sources'],'predictive_admitted'=>false,'trading_authorized'=>false];
        $actions=array_column($p['rows'],null,'date');$out=[];
        $sessions=array_fill_keys(array_column($rows,'date'),true);
        foreach($actions as $date=>$a)if(!isset($sessions[$date]))return ['status'=>'HOLD_ACTION_SESSION','rows'=>[],'action_sources'=>$p['sources'],'calendar_sources'=>$calendar['sources'],'predictive_admitted'=>false,'trading_authorized'=>false];
        for($i=1;$i<count($rows);$i++){
            $a=$actions[$rows[$i]['date']]??['type'=>'NONE','new_per_old'=>1,'cash_per_old'=>0];
            $unsupported=in_array($a['type'],['RIGHTS','MERGER','SPINOFF','DELISTING','OTHER'],true);
            $v=HistoricalCorporateActionMath::transition((float)$rows[$i-1]['close'],(float)$rows[$i]['close'],$a['new_per_old']??null,$a['cash_per_old']??null,true,$unsupported);
            $out[]=['date'=>$rows[$i]['date'],'total_return'=>$v['total_return'],'split_adjusted_previous'=>$v['split_adjusted_previous'],'status'=>$v['total_return']===null?'HOLD':'OWNER_ATTESTED_CALCULATION'];
        }
        return ['status'=>'OWNER_ATTESTED_RESEARCH_ONLY','rows'=>$out,'predictive_admitted'=>false,'trading_authorized'=>false,'action_sources'=>$p['sources'],'calendar_sources'=>$calendar['sources']];
    }
}
