<?php
namespace App\Services;

use Illuminate\Http\Response;

/** Owner-local report of a newly evaluated dossier, not a persisted snapshot,
 * licensed redistribution package, or scientific admission. */
final class InvestorDossierExport
{
    public function encode(int $owner,array $detail,?array $case=null):string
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
            'snapshot_persisted'=>$case!==null,
            'candidate'=>array_intersect_key($candidate,array_flip(['identity','name','reference_name','country_context','catalog_source'])),
            'evidence'=>array_intersect_key($detail,array_flip(['history','market_comparison','market_coverage','historical_action_review','linked_bulk','fundamentals','reviewed_financials','economic','issuer_notices','issuer_lifecycle','dividends','reaction','reaction_selection','errors'])),
            'limitations'=>['Evaluated from local evidence at export time; not a frozen earlier screen.','Current financial/news evidence is distinct from historical price cutoff.','Source-specific rights still apply; not licensed for redistribution or model training.','Descriptive observations do not establish causal impact, historical identity, calendar completeness, adjusted returns or benchmark qualification.','No investment recommendation or trading authority.'],
            'decision'=>'ABSTAIN','expected_net_return'=>null,'valuation_admitted'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,
        ];
        // FRED's research display-only values must not become a downstream
        // exported dataset or a model-input snapshot. Retain provenance/status.
        if(isset($report['evidence']['economic']['cross_asset']['series'])){
            foreach($report['evidence']['economic']['cross_asset']['series'] as &$series){
                if(($series['usage_scope']??null)==='RESTRICTED_RESEARCH_DISPLAY_ONLY'){
                    $series['value']=null;
                    $series['value_withheld_from_export']=true;
                }
            }
            unset($series);
        }
        if($case!==null){
            $report['case']=$case;
            $report['limitations'][0]='Frozen local evaluation saved at case creation; not a certified publication vintage or an independently signed record.';
        }
        $body=json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)."\n";
        if(strlen($body)>1048576)throw new \RuntimeException('II_DOSSIER_EXPORT_LIMIT');
        return $body;
    }

    public function response(int $owner,array $detail):Response
    {
        $body=$this->encode($owner,$detail);
        $identity=$detail['candidate']['identity'];
        return $this->attachment($body,'II_RESEARCH_'.str_replace('@','_',$identity).'.json');
    }

    public function attachment(string $body,string $filename):Response
    {
        if(!preg_match('/^[A-Z0-9a-z_.\-]{1,100}\.json$/D',$filename))throw new \InvalidArgumentException('II_DOSSIER_FILENAME');
        return response($body,200,[
            'Content-Type'=>'application/json; charset=UTF-8',
            'Content-Disposition'=>'attachment; filename="'.$filename.'"',
            'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
            'X-II-Content-SHA256'=>hash('sha256',$body),
        ]);
    }
}
