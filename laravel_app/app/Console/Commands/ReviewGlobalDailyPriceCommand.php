<?php

namespace App\Console\Commands;

use App\Services\GlobalDailyPriceReview;
use Illuminate\Console\Command;

final class ReviewGlobalDailyPriceCommand extends Command
{
    protected $signature = 'ii:global-price-review {--file=} {--identity=} {--region=} {--confirm}';
    protected $description = 'Review a lawfully obtained local iTick response without database writes or network requests';

    public function handle(GlobalDailyPriceReview $review): int
    {
        try {
            $path=$this->option('file');
            if (!is_string($path) || !is_file($path) || !is_readable($path)) {
                throw new \InvalidArgumentException('II_GLOBAL_LOCAL_FILE_REQUIRED');
            }
            if (!$this->option('confirm')) {
                throw new \InvalidArgumentException('II_GLOBAL_CONFIRMATION_REQUIRED');
            }
            $raw=file_get_contents($path,false,null,0,5*1024*1024+1);
            if (!is_string($raw)) {
                throw new \InvalidArgumentException('II_GLOBAL_LOCAL_FILE_INVALID');
            }
            $result=$review->normalizeItick($raw,(string)$this->option('identity'),(string)$this->option('region'),true);
            $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code)?$code:'II_GLOBAL_PRICE_REVIEW_FAILED');
            return self::FAILURE;
        }
    }
}
