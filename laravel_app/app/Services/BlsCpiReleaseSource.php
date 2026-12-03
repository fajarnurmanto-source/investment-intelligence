<?php
namespace App\Services;

/** Direct BLS archived release, not a reconstructed FRED series or a claim
 * that the HTML bytes have never changed since publication. */
final class BlsCpiReleaseSource
{
    public const RIGHTS='BLS public-domain data; attribution required; https://www.bls.gov/opub/copyright-information.htm';
    public static function url(string $date):string{
        if(!UnifiedHistoricalMarketData::date($date)||$date<'2015-01-01'||$date>=gmdate('Y-m-d'))throw new \InvalidArgumentException('II_BLS_RELEASE_SCOPE');
        return 'https://www.bls.gov/news.release/archives/cpi_'.(new \DateTimeImmutable($date))->format('mdY').'.htm';
    }
    public static function normalize(string $date,string $raw):array{
        self::url($date);
        if($raw===''||strlen($raw)>5000000||!preg_match('//u',$raw))throw new \RuntimeException('II_BLS_RELEASE_BYTES');
        $doc=new \DOMDocument();
        if(!@$doc->loadHTML($raw,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new \RuntimeException('II_BLS_RELEASE_HTML');
        $xp=new \DOMXPath($doc);
        foreach(iterator_to_array($xp->query('//script|//style')) as $node)$node->parentNode->removeChild($node);
        $text=preg_replace('/\s+/u',' ',$doc->textContent);
        $d=new \DateTimeImmutable($date,new \DateTimeZone('America/New_York'));
        $period=$d->modify('first day of previous month');
        $month=preg_quote($period->format('F'),'/');
        $heading='CONSUMER PRICE INDEX - '.$period->format('F Y');
        if(!preg_match('/8:30\s*a\.m\.\s*\(ET\)\s+'.preg_quote($d->format('l, F j, Y'),'/').'\s+USDL-\d{2}-\d+/i',$text)
            ||!preg_match('/'.preg_quote($heading,'/').'\s+The Consumer Price Index for All Urban Consumers \(CPI-U\)/i',$text))throw new \RuntimeException('II_BLS_RELEASE_IDENTITY');
        $pattern='/'.preg_quote($heading,'/').'\s+The Consumer Price Index for All Urban Consumers \(CPI-U\)\s+(increased|decreased|rose|fell)\s+([0-9]+(?:\.[0-9]+)?) percent on a seasonally adjusted basis in '.$month.'\b.{0,500}?Over the last 12 months, the all items index (increased|decreased|rose|fell)\s+([0-9]+(?:\.[0-9]+)?) percent before seasonal adjustment\./i';
        if(!preg_match($pattern,$text,$m))throw new \RuntimeException('II_BLS_RELEASE_FORMAT_REVIEW');
        $sign=fn($verb,$v)=>in_array(strtolower($verb),['decreased','fell'],true)?-(float)$v:(float)$v;
        $mom=$sign($m[1],$m[2]);$yoy=$sign($m[3],$m[4]);
        if(abs($mom)>30||abs($yoy)>100)throw new \RuntimeException('II_BLS_RELEASE_VALUE');
        $published=$d->setTime(8,30)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        return ['source'=>'BLS_CPI_RELEASE','identity'=>$date,'rows'=>[['date'=>$period->format('Y-m-d'),'published_at'=>$published,'cpi_u_mom_sa_pct'=>$mom,'cpi_u_yoy_nsa_pct'=>$yoy]],'observations'=>1,'excluded_dates'=>[],'source_sha256'=>hash('sha256',$raw),'source_url'=>self::url($date),'rights_reference'=>self::RIGHTS,'release_time_source'=>'PUBLISHER_EMBARGO_HEADER','publication_vintage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
