<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\GlobalCatalogWarehouse;
use App\Services\GlobalSecurityMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GlobalCatalogWarehouseTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $u=User::factory()->create();
        $u->forceFill(['ii_research_role'=>'admin'])->save();
        DB::table('ii_market_feed_settings')->insert([
            'id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now(),
        ]);
        return $u;
    }

    public function test_missing_snapshot_and_explicit_confirmation(): void
    {
        $u=$this->owner();
        self::assertSame('NOT_IMPORTED',app(GlobalCatalogWarehouse::class)->search($u->id,'Tencent')['status']);
        $this->artisan('ii:global-catalog',['action'=>'store','--user'=>$u->id])->expectsOutput('II_GLOBAL_CATALOG_CONFIRM_REQUIRED')->assertFailed();
        self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
    }

    public function test_other_account_cannot_read_catalog(): void
    {
        $this->owner();
        $other=User::factory()->create();
        $this->expectExceptionMessage('II_GLOBAL_CATALOG_OWNER_REQUIRED');
        app(GlobalCatalogWarehouse::class)->search($other->id,'Tencent');
    }

    public function test_corrupt_snapshot_fails_closed(): void
    {
        $u=$this->owner();
        DB::table('ii_global_catalog_snapshots')->insert(['user_id'=>$u->id,'source_commit'=>GlobalSecurityMaster::COMMIT,
            'payload_sha256'=>str_repeat('a',64),'payload'=>'{}','row_count'=>1,'created_at'=>now()]);
        $this->expectExceptionMessage('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        app(GlobalCatalogWarehouse::class)->search($u->id,'Tencent');
    }

    public function test_actual_catalog_when_fixture_directory_supplied(): void
    {
        $dir=getenv('II_CATALOG_FIXTURE_DIR');
        if(!$dir) $this->markTestSkipped('Actual source files supplied only by dedicated acceptance CI.');
        $u=$this->owner();
        $w=app(GlobalCatalogWarehouse::class);
        self::assertSame(15540,$w->ingest($u->id,$dir)['rows']);
        self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
        self::assertSame('STORED_RESEARCH_ONLY',$w->ingest($u->id,$dir,true)['status']);
        self::assertSame('UNCHANGED',$w->ingest($u->id,$dir,true)['status']);
        self::assertSame(1,DB::table('ii_global_catalog_snapshots')->count());
        $r=$w->search($u->id,'00700@XHKG');
        self::assertCount(1,$r['matches']);
        self::assertSame('00700@XHKG',$r['matches'][0]['identity']);
        self::assertFalse($r['admitted']);
        self::assertFalse($r['trading_authorized']);
    }
}
