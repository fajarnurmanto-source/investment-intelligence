<?php

namespace App\Services;

/** Bounded research pilot. Identity declarations require independent review before admission. */
final class GlobalMarketPilot
{
    private const PILOTS = [
        'AAPL@XNAS'=>['symbol'=>'AAPL','mic'=>'XNAS','currency'=>'USD','timezone'=>'America/New_York','cik'=>'0000320193'],
        'MSFT@XNAS'=>['symbol'=>'MSFT','mic'=>'XNAS','currency'=>'USD','timezone'=>'America/New_York','cik'=>'0000789019'],
        'KO@XNYS'=>['symbol'=>'KO','mic'=>'XNYS','currency'=>'USD','timezone'=>'America/New_York','cik'=>'0000021344'],
        'BBCA@XIDX'=>['symbol'=>'BBCA','mic'=>'XIDX','currency'=>'IDR','timezone'=>'Asia/Jakarta','cik'=>null],
    ];

    public function catalog(): array
    {
        return ['instruments'=>self::PILOTS,'identity_status'=>'PILOT_DECLARATIONS_UNVERIFIED',
            'provider_policy'=>app(ZeroCostAcquisitionPolicy::class)->status(),
            'calendar_verified'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    public function fundamentals(string $identity, string $contact, bool $confirmed): array
    {
        if (!$confirmed) {
            throw new \InvalidArgumentException('II_GLOBAL_CONFIRMATION_REQUIRED');
        }
        $instrument=self::PILOTS[$identity] ?? null;
        if (!$instrument || $instrument['cik']===null) {
            throw new \InvalidArgumentException('II_GLOBAL_SEC_PILOT_UNSUPPORTED');
        }
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new \GuzzleHttp\Psr7\Request(
            'GET','https://data.sec.gov/api/xbrl/companyfacts/CIK'.$instrument['cik'].'.json'
        ));
        $result=app(SecOfficialCompanyFactsService::class)->downloadAndNormalize($instrument['cik'],$contact);
        return ['identity'=>$identity,'instrument'=>$instrument,'identity_status'=>'PILOT_CIK_MATCH_ONLY',
            'source_url'=>$result['fetch_url'],'source_sha256'=>$result['source_sha256'],
            'fetched_at'=>$result['fetched_at'],'cik'=>$result['cik'],'entity_name'=>$result['entity_name'],
            'period_count'=>$result['period_count'],'periods'=>$result['periods'],
            'requires_user_reconciliation'=>true,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }
}
