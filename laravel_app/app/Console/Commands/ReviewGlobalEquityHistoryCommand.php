<?php
namespace App\Console\Commands;
use App\Services\GlobalEquityHistoryReview;
use Illuminate\Console\Command;
final class ReviewGlobalEquityHistoryCommand extends Command
{
    protected $signature='ii:global-equity-review {identity} {--file=}';
    protected $description='Review pinned individual equity history without storing it';
    public function handle(GlobalEquityHistoryReview $service): int
    {
        try {
            $path=$this->option('file');
            if(!is_string($path)||!is_file($path)||!is_readable($path)) throw new \InvalidArgumentException('II_EQUITY_HISTORY_FILE');
            $raw=file_get_contents($path,false,null,0,2097153);
            if(!is_string($raw)) throw new \InvalidArgumentException('II_EQUITY_HISTORY_READ');
            $this->line(json_encode($service->review($this->argument('identity'),$raw),JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch(\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code)?$code:'II_EQUITY_HISTORY_REVIEW_FAILED');
            return self::FAILURE;
        }
    }
}
