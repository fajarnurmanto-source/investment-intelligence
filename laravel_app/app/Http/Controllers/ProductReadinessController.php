<?php
namespace App\Http\Controllers;

use App\Services\IdxDailyEvidenceWarehouse;
use App\Services\IntegratedProductReadiness;

final class ProductReadinessController extends Controller
{
    public function index(IntegratedProductReadiness $readiness){
        $owner=(int)auth()->id();
        abort_unless(app(IdxDailyEvidenceWarehouse::class)->isOwner($owner),403);
        return response()->view('ii.product-readiness',['r'=>$readiness->inspect($owner)])->header('Cache-Control','private, no-store');
    }
}
