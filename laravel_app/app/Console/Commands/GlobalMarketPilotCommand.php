<?php

namespace App\Console\Commands;

use App\Services\GlobalMarketPilot;
use Illuminate\Console\Command;

final class GlobalMarketPilotCommand extends Command
{
    protected $signature = 'ii:global-pilot {action : catalog|fundamentals} {--identity=} {--contact=} {--confirm}';
    protected $description = 'Inspect global pilot coverage or fetch one SEC annual fundamental review; no storage or price feed';

    public function handle(GlobalMarketPilot $pilot): int
    {
        try {
            $result = match ($this->argument('action')) {
                'catalog' => $pilot->catalog(),
                'fundamentals' => $pilot->fundamentals(
                    (string)$this->option('identity'), (string)$this->option('contact'), (bool)$this->option('confirm')
                ),
                default => throw new \InvalidArgumentException('II_GLOBAL_ACTION_INVALID'),
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $code=$e->getMessage();
            $this->error(preg_match('/^II_[A-Z0-9_]+$/D',$code) ? $code : 'II_GLOBAL_PILOT_FAILED: check SEC contact, source availability and runtime policy.');
            return self::FAILURE;
        }
    }
}
