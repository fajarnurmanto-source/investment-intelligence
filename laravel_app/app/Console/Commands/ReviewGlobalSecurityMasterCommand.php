<?php

namespace App\Console\Commands;

use App\Services\GlobalSecurityMaster;
use Illuminate\Console\Command;

final class ReviewGlobalSecurityMasterCommand extends Command
{
    protected $signature='ii:global-catalog-review {--directory=} {--query=}';
    protected $description='Validate seven pinned exchange catalogs and search canonical instrument identities';

    public function handle(GlobalSecurityMaster $catalog): int
    {
        try {
            $dir=$this->option('directory');
            $query=$this->option('query');
            if (!is_string($dir)||!is_dir($dir)||($query!==null&&(!is_string($query)||strlen($query)>128))) {
                throw new \InvalidArgumentException('II_GLOBAL_CATALOG_ARGUMENT_REJECTED');
            }
            $sources=[];$identities=[];$matches=[];
            foreach (GlobalSecurityMaster::EXCHANGES as $exchange=>$spec) {
                $path=rtrim($dir,'/\\').DIRECTORY_SEPARATOR.$exchange.'.csv';
                if(!is_file($path)||!is_readable($path)) {
                    throw new \InvalidArgumentException('II_GLOBAL_CATALOG_FILE_MISSING');
                }
                $raw=file_get_contents($path,false,null,0,2097153);
                if(!is_string($raw)) {
                    throw new \InvalidArgumentException('II_GLOBAL_CATALOG_READ_FAILED');
                }
                $result=$catalog->review($exchange,$raw);
                foreach($result['rows'] as $row) {
                    if(isset($identities[$row['identity']])) {
                        throw new \InvalidArgumentException('II_GLOBAL_CATALOG_DUPLICATE_IDENTITY');
                    }
                    $identities[$row['identity']]=true;
                    if($query!==null&&$query!==''&&count($matches)<100
                        &&(stripos($row['identity'],$query)!==false||stripos($row['name'],$query)!==false)) {
                        $matches[]=$row;
                    }
                }
                unset($result['rows']);
                $sources[]=$result;
            }
            $this->line(json_encode(['status'=>'PASS','sources'=>$sources,'total'=>count($identities),
                'matches'=>$matches,'stored'=>false],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code)?$code:'II_GLOBAL_CATALOG_REVIEW_FAILED');
            return self::FAILURE;
        }
    }
}
