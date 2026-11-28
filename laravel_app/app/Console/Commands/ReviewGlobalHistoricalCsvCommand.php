<?php

namespace App\Console\Commands;

use App\Services\GlobalHistoricalCsvReview;
use Illuminate\Console\Command;

final class ReviewGlobalHistoricalCsvCommand extends Command
{
    protected $signature='ii:global-history-review {--file=}';
    protected $description='Review pinned historical benchmark observations without persistence';

    public function handle(GlobalHistoricalCsvReview $service): int
    {
        try {
            $path=$this->option('file');
            if(!is_string($path)||!is_file($path)||!is_readable($path)) {
                throw new \InvalidArgumentException('II_GLOBAL_HISTORY_FILE_REJECTED');
            }
            $raw=file_get_contents($path,false,null,0,2097153);
            if(!is_string($raw)) {
                throw new \InvalidArgumentException('II_GLOBAL_HISTORY_READ_FAILED');
            }
            $this->line(json_encode($service->review($raw),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch(\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code)?$code:'II_GLOBAL_HISTORY_REVIEW_FAILED');
            return self::FAILURE;
        }
    }
}
