<?php
namespace Tests\Feature;

use App\Services\PairedCalendarResearchDiagnostics;
use Tests\TestCase;

final class PairedCalendarResearchDiagnosticsTest extends TestCase
{
 public function test_equal_issuer_and_quarter_weighting_and_basis_isolation():void{
  $row=fn($id,$basis,$day,$actual,$ridge)=>['identity'=>$id,'basis'=>$basis,'date'=>$day,'end'=>$day,
    'actual'=>$actual,'predictions'=>['ZERO'=>0.0,'MEAN'=>1.0,'TECH_RIDGE'=>$ridge]];
  $rows=[$row('A','adjusted','2020-01-01',2,2),$row('A','adjusted','2020-02-01',2,2),
    $row('A','adjusted','2020-03-01',2,2),$row('B','adjusted','2020-03-01',2,6),
    $row('A','adjusted','2020-04-01',2,2),$row('C','raw','2020-01-01',2,2)];
  $s=app(PairedCalendarResearchDiagnostics::class);$r=$s->summarize($rows);
  $g=$r['basis_groups']['adjusted'];
  self::assertSame(5,$g['matched_rows']);self::assertSame(2,$g['distinct_issuers']);self::assertSame(2,$g['outcome_quarters']);
  self::assertSame(1,$g['multi_issuer_quarters']);
  self::assertEqualsWithDelta(0,$g['clusters'][0]['zero_minus_ridge_mae_pp'],1e-12);
  self::assertEqualsWithDelta(1,$g['sensitivity']['zero_minus_ridge_mae_pp']['equal_quarter_equal_issuer_mean_pp'],1e-12);
  self::assertEqualsWithDelta(0,$g['sensitivity']['zero_minus_ridge_mae_pp']['leave_one_quarter_out_min_pp'],1e-12);
  self::assertEqualsWithDelta(2,$g['sensitivity']['zero_minus_ridge_mae_pp']['leave_one_quarter_out_max_pp'],1e-12);
  self::assertSame(1,$r['basis_groups']['raw']['matched_rows']);self::assertNull($r['effective_sample_size']);self::assertNull($r['p_value']);
  self::assertFalse($r['predictive_admitted']);self::assertFalse($r['trading_authorized']);
  self::assertSame('INSUFFICIENT_MATCHED_FORECASTS',$s->summarize([])['status']);
 }
}
