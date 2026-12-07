<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** SEC public daily master index: issuer/filing discovery, not document facts.
 * One bounded file per scheduler cycle, using existing archive and transport. */
final class SecDailyFilingIndex
{
    public const SOURCE='SEC_DAILY_FILINGS';
    public const RIGHTS='SEC EDGAR public filing index, free access and reuse; https://www.sec.gov/search-filings/edgar-search-assistance/accessing-edgar-data ; https://www.sec.gov/about/webmaster-frequently-asked-questions';
    public static function url(string $date):string{
        if(!UnifiedHistoricalMarketData::date($date)||$date<'1995-01-01'||$date>=now('America/New_York')->toDateString())throw new \InvalidArgumentException('II_SEC_DAILY_INDEX_DATE');
        $quarter=(int)ceil((int)substr($date,5,2)/3);
        return 'https://www.sec.gov/Archives/edgar/daily-index/'.substr($date,0,4).'/QTR'.$quarter.'/master.'.str_replace('-','',$date).'.idx';
    }
    public static function allowed(string $url):bool{
        if(!preg_match('#^https://www\.sec\.gov/Archives/edgar/daily-index/([0-9]{4})/QTR([1-4])/master\.([0-9]{4})([0-9]{2})([0-9]{2})\.idx$#D',$url,$m))return false;
        try{return self::url($m[3].'-'.$m[4].'-'.$m[5])===$url;}
        catch(\InvalidArgumentException){return false;}
    }
    public static function normalize(string $date,string $raw):array{
        self::url($date);
        $header='CIK|Company Name|Form Type|Date Filed|Filename';
        $lines=preg_split('/\r\n|\n|\r/',$raw);
        $start=array_search($header,$lines,true);
        if($start===false||$start>30||count($lines)>50000)throw new \RuntimeException('II_SEC_DAILY_INDEX_SCHEMA');
        $rows=[];
        foreach(array_slice($lines,$start+1) as $line){
            if(trim($line)===''||preg_match('/^-+$/D',trim($line)))continue;
            $p=explode('|',$line);
            if(count($p)!==5)throw new \RuntimeException('II_SEC_DAILY_INDEX_ROW');
            [$cik,$name,$form,$filed,$path]=$p;
            if(!preg_match('/^[0-9]{1,10}$/D',$cik)||(int)$cik<1||trim($name)===''||strlen($name)>500||!preg_match('//u',$name)||
                !preg_match('/^[A-Z0-9][A-Z0-9 .\/-]{0,39}$/D',$form)||!UnifiedHistoricalMarketData::date($filed)||$filed>$date||
                !preg_match('#^edgar/data/([0-9]{1,10})/([0-9]{10}-[0-9]{2}-[0-9]{6})\.txt$#D',$path,$m)||(int)$m[1]!== (int)$cik)throw new \RuntimeException('II_SEC_DAILY_INDEX_ROW');
            $id=str_pad($cik,10,'0',STR_PAD_LEFT);
            $row=['kind'=>'PUBLIC_FILING_INDEX','issuer_id'=>'SEC:'.$id,'company_name_reported'=>$name,'form'=>$form,'filing_date'=>$filed,'index_date'=>$date,'accession'=>$m[2],'document_url'=>'https://www.sec.gov/Archives/'.$path];
            $rows[$id.':'.$m[2].':'.$form]=$row;
        }
        if(!$rows)throw new \RuntimeException('II_SEC_DAILY_INDEX_EMPTY');
        return array_values($rows);
    }
    public function collect(int $owner,string $contact):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_SEC_DAILY_INDEX_OWNER');
        if(!filter_var($contact,FILTER_VALIDATE_EMAIL)||strlen($contact)>180)return ['status'=>'HOLD_SEC_CONTACT_REQUIRED','requests'=>0];
        // Do not use another SEC host to circumvent a provider denial.
        $runs=DB::table('ii_official_market_reference_runs')->whereIn('source',['SEC_TICKERS','SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS',self::SOURCE]);
        $limits=DB::table('ii_sec_fundamental_limits')->where('provider','SEC');
        if((clone $runs)->where('status','BLOCKED_COST')->exists()||(clone $limits)->where('status','BLOCKED_COST')->exists())return ['status'=>'BLOCKED_COST','requests'=>0];
        if((clone $runs)->whereIn('status',['ACCESS_DENIED','WAIT_QUOTA','PENDING'])->where('next_at','>',now('UTC'))->exists()||(clone $limits)->whereIn('status',['ACCESS_DENIED','WAIT_QUOTA','PENDING'])->where('next_attempt_at','>',now('UTC'))->exists())return ['status'=>'COOLDOWN','requests'=>0];
        $archive=app(OfficialMarketReferenceArchive::class);
        // Recent missing files first. Weekdays are scheduling hints, not a
        // claim about the exchange calendar or completeness of filings.
        for($i=1;$i<=7;$i++){
            $day=now('America/New_York')->subDays($i);
            if($day->isWeekend())continue;
            $date=$day->toDateString();
            if($archive->read($owner,self::SOURCE,$date))continue;
            return $archive->acquire($owner,self::SOURCE,$date,'',$contact)+['index_date'=>$date];
        }
        return ['status'=>'LOCAL_RECENT_INDEXES_AVAILABLE','requests'=>0];
    }
}
