<?php

namespace App\Console\Commands;

use App\Services\GlobalPinnedHistoricalReview;
use Illuminate\Console\Command;

final class ReviewGlobalPinnedHistoryCommand extends Command
{
    protected $signature='ii:global-pinned-review {--file=} {--confirm}';
    protected $description='Review exact historical AAPL specimen locally without persistence';

    public function handle(GlobalPinnedHistoricalReview $service): int
    {
        try {
            $file=$this->option('file');
            if (!$this->option('confirm') || !is_string($file) || !is_file($file) || !is_readable($file)) {
                throw new \InvalidArgumentException('II_GLOBAL_PINNED_LOCAL_CONFIRMATION_REQUIRED');
            }
            $raw=file_get_contents($file,false,null,0,1048577);
            if (!is_string($raw)) {
                throw new \InvalidArgumentException('II_GLOBAL_PINNED_LOCAL_FILE_INVALID');
            }
            $this->line(json_encode($service->review($raw,true),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code)?$code:'II_GLOBAL_PINNED_REVIEW_FAILED');
            return self::FAILURE;
        }
    }
}
