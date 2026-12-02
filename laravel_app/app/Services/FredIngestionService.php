<?php

namespace App\Services;

use App\Events\EconomicDataUpdated;
use App\Models\DataSource;
use App\Models\EconomicObservation;
use App\Models\IngestionRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use League\Csv\Reader;

class FredIngestionService
{
    public function ingest(string $seriesId): IngestionRun
    {
        $seriesId = strtoupper($seriesId);
        $metadata = config('ii.fred.series.'.$seriesId);
        if (!is_array($metadata)) {
            throw new \InvalidArgumentException('FRED series is not allow-listed: '.$seriesId);
        }

        $source = DataSource::query()->updateOrCreate(['id' => config('ii.fred.source_id')], [
            'name' => config('ii.fred.name'),
            'source_type' => 'PUBLIC_ECONOMIC_DATA',
            'base_url' => 'https://fred.stlouisfed.org/',
            'terms_url' => config('ii.fred.terms_url'),
            'rights_status' => 'INTERNAL_RESEARCH_WITH_SOURCE_TERMS',
            'attribution_text' => config('ii.fred.attribution'),
            'provenance' => ['series_owner_reviewed' => $metadata['owner'], 'connector' => 'Laravel HTTP Client + League CSV'],
        ]);

        $url = str_replace('{series}', rawurlencode($seriesId), (string) config('ii.fred.endpoint'));
        $run = IngestionRun::query()->create([
            'source_id' => $source->id,
            'series_id' => $seriesId,
            'status' => 'RUNNING',
            'source_url' => $url,
            'started_at' => now(),
        ]);

        try {
            // All existing public macro requests use the common bounded zero-cost transport.
            if(IngestionRun::query()->where('source_id','FRED')->where('failure_reason','BLOCKED_COST')->exists())throw new \RuntimeException('BLOCKED_COST');
            $body=app(GlobalProviderTransport::class)->publicBytes($url,5000000,['Accept'=>'text/csv','User-Agent'=>'Investment-Intelligence/laravel-research-connector']);

            $checksum = hash('sha256', $body);
            $csv = Reader::createFromString($body);
            $csv->setHeaderOffset(0);
            $rows = [];
            $received = 0;
            $missing = 0;
            foreach ($csv->getRecords() as $record) {
                $received++;
                $date = trim((string) ($record['observation_date'] ?? $record['DATE'] ?? ''));
                $value = trim((string) ($record[$seriesId] ?? ''));
                if ($value === '' || $value === '.') {
                    $missing++;
                    continue;
                }
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (!$parsed || $parsed->format('Y-m-d') !== $date || !is_numeric($value) || !is_finite((float) $value)) {
                    throw new \RuntimeException('FRED response contains an invalid observation.');
                }
                $rows[$date] = (float) $value;
            }

            if ($received === 0 || count($rows) < 12) {
                throw new \RuntimeException('FRED response has insufficient valid observations.');
            }

            $retrievedAt = now('UTC');
            $owner=(int)(app(MarketFeedSettings::class)->current()['owner_id']??0);
            $temporalStored=false;
            DB::transaction(function () use ($rows, $metadata, $seriesId, $run, $url, $checksum, $retrievedAt, $missing,$body,$owner,&$temporalStored): void {
                if($owner>0){
                    app(ExtendedMarketHistory::class)->storeMacroObservation($owner,$seriesId,$body);
                    $temporalStored=true;
                }
                $batch=[];
                foreach($rows as $date=>$value){
                    // Eloquent date casts persist midnight timestamps in SQLite.
                    // Use the exact persisted key for native, atomic upserts.
                    $batch[]=[
                        'source_id'=>'FRED','series_id'=>$seriesId,'observed_on'=>$date.' 00:00:00',
                        'value'=>$value,'units'=>$metadata['units'],'frequency'=>$metadata['frequency'],
                        'quality_status'=>$missing>0?'VALID_WITH_SOURCE_GAPS':'VALID',
                        'retrieved_at'=>$retrievedAt,'ingestion_run_id'=>$run->id,
                        'source_url'=>$url,'raw_checksum'=>$checksum
                    ];
                    if(count($batch)===50){
                        EconomicObservation::query()->upsert($batch,['source_id','series_id','observed_on'],['value','units','frequency','quality_status','retrieved_at','ingestion_run_id','source_url','raw_checksum']);
                        $batch=[];
                    }
                }
                if($batch)EconomicObservation::query()->upsert($batch,['source_id','series_id','observed_on'],['value','units','frequency','quality_status','retrieved_at','ingestion_run_id','source_url','raw_checksum']);
            });

            $run->update([
                'status' => 'SUCCEEDED',
                'completed_at' => now(),
                'records_received' => $received,
                'records_written' => count($rows),
                'missing_records' => $missing,
                'response_sha256' => $checksum,
                'quality' => [
                    'valid_observations' => count($rows),
                    'missing_source_values' => $missing,
                    'duplicate_dates_collapsed' => max(0, $received - $missing - count($rows)),
                    'temporal_original_stored'=>$temporalStored,
                    'publication_vintage_verified'=>false,
                    'status' => $missing > 0 ? 'VALID_WITH_SOURCE_GAPS' : 'VALID',
                ],
            ]);
            $source->update(['last_success_at' => now()]);
            Cache::forget('ii:macro:dashboard');
            EconomicDataUpdated::dispatch($seriesId, $run->id, count($rows));

            return $run->fresh();
        } catch (\Throwable $exception) {
            $run->update([
                'status' => 'FAILED',
                'completed_at' => now(),
                'failure_reason' => mb_substr($exception->getMessage(), 0, 1000),
            ]);
            throw $exception;
        }
    }
}
