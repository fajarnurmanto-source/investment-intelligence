<?php

namespace App\Console\Commands;
use App\Services\GlobalCatalogWarehouse;
use Illuminate\Console\Command;

final class GlobalCatalogWarehouseCommand extends Command
{
    protected $signature='ii:global-catalog {action : preview|store|search} {--user=} {--directory=} {--query=} {--confirm}';
    protected $description='Manage owner-scoped global research catalog snapshots';
    public function handle(GlobalCatalogWarehouse $warehouse): int
    {
        try {
            $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$owner) throw new \InvalidArgumentException('II_GLOBAL_CATALOG_OWNER_REQUIRED');
            $action=$this->argument('action');
            $result=match($action) {
                'preview'=>$warehouse->ingest($owner,(string)$this->option('directory')),
                'store'=>$this->option('confirm') ? $warehouse->ingest($owner,(string)$this->option('directory'),true) : throw new \InvalidArgumentException('II_GLOBAL_CATALOG_CONFIRM_REQUIRED'),
                'search'=>$warehouse->search($owner,(string)$this->option('query')),
                default=>throw new \InvalidArgumentException('II_GLOBAL_CATALOG_ACTION_INVALID'),
            };
            $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch(\Throwable $e) {
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'II_GLOBAL_CATALOG_WAREHOUSE_FAILED');
            return self::FAILURE;
        }
    }
}
