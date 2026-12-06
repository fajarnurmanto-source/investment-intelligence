<?php
namespace App\Services;

use Illuminate\Http\Response;

/** Owner-local report of a newly evaluated dossier, not a persisted snapshot,
 * licensed redistribution package, or scientific admission. */
final class InvestorDossierExport
{
    public function response(int $owner,array $detail):Response
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_DOSSIER_OWNER');
        $candidate=$detail['candidate']??[];
        $identity=$candidate['identity']??'';
        if(!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$identity)
            ||($detail['decision']??null)!=='ABSTAIN'
            ||($detail['predictive_admitted']??null)!==false
            ||($detail['trading_authorized']??null)!==false
            ||($detail['expected_net_return']??null)!==null)throw new \RuntimeException('II_DOSSIER_BOUNDARY');
        // Preserve only research evidence already presented in this workflow.
        // Do not include credentials, account/session data, raw archives or full articles.
        $report=[
            'contract'=>'II_LOCAL_RESEARCH_DOSSIER_V1',
            'generated_at_utc'=>now('UTC')->format('Y-m-d H:i:s'),
            'scope'=>'LOCAL_PERSONAL_RESEARCH_ONLY',
            'snapshot_persisted'=>false,
            'candidate'=>array_intersect_key($candidate,array_flip(['identity','name','reference_name','country_context','catalog_source'])),
            'evidence'=>array_intersect_key($detail,array_flip(['history','market_comparison','fundamentals','reviewed_financials','economic','reaction','reaction_selection','errors'])),
            'limitations'=>['Evaluated from local evidence at export time; not a frozen earlier screen.','Current financial/news evidence is distinct from historical price cutoff.','Source-specific rights still apply; not licensed for redistribution or model training.','Descriptive observations do not establish causal impact, historical identity, calendar completeness, adjusted returns or benchmark qualification.','No investment recommendation or trading authority.'],
            'decision'=>'ABSTAIN','expected_net_return'=>null,'valuation_admitted'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,
        ];
        $body=json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)."\n";
        if(strlen($body)>1048576)throw new \RuntimeException('II_DOSSIER_EXPORT_LIMIT');
        return response($body,200,[
            'Content-Type'=>'application/json; charset=UTF-8',
            'Content-Disposition'=>'attachment; filename="II_RESEARCH_'.str_replace('@','_',$identity).'.json"',
            'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
            'X-II-Content-SHA256'=>hash('sha256',$body),
        ]);
    }
}
