<?php

namespace App\Services;

/** Read-only planning; never grants rights or infers exchange holidays. */
final class IdxHistoricalReadiness
{
    public const TARGETS = [5,20,21,60,120,250];

    public function inventory(string $directory): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new \InvalidArgumentException('II_IDX_DIRECTORY_INVALID');
        }
        $files = [];
        $scanned = 0;
        $bytes = 0;
        $reader = app(IdxXlsxExportReader::class);
        $engine = app(IdxSessionIntelligence::class);
        foreach (new \DirectoryIterator($directory) as $entry) {
            if (++$scanned > 10000) {
                throw new \InvalidArgumentException('II_IDX_DIRECTORY_LIMIT');
            }
            if ($entry->isDot() || $entry->isLink() || !$entry->isFile()
                || !preg_match('/^(?:Ringkasan Saham|Stock Summary)[- _].*\.xlsx$/iD',$entry->getFilename())) {
                continue;
            }
            if (count($files)>=500 || ($bytes += $entry->getSize())>500000000) {
                throw new \InvalidArgumentException('II_IDX_INVENTORY_LIMIT');
            }
            $item = ['file'=>$entry->getFilename(),'bytes'=>$entry->getSize(),'date'=>null,'sha256'=>null,
                'rows'=>null,'status'=>'REVIEW_REQUIRED','rights'=>'NOT_ESTABLISHED'];
            try {
                $raw=file_get_contents($entry->getPathname(),false,null,0,IdxOfficialExportIntake::MAX_BYTES+1);
                if (!is_string($raw) || $raw==='' || strlen($raw)>IdxOfficialExportIntake::MAX_BYTES) {
                    throw new \InvalidArgumentException('Invalid workbook size');
                }
                $item['sha256']=hash('sha256',$raw);
                [$header,$rows]=$reader->read($raw,'Sheet1',1);
                $summary=$engine->summarize($engine->normalizeExport($header,$rows));
                $date=\DateTimeImmutable::createFromFormat('!d M Y',$summary['session'])->format('Y-m-d');
                if ($date>=now('Asia/Jakarta')->toDateString()) {
                    throw new \InvalidArgumentException('Unfinished session');
                }
                $item['date']=$date;
                $item['rows']=$summary['universe'];
                $item['status']='STRUCTURAL_CANDIDATE';
            } catch (\InvalidArgumentException) {
                $item['status']='REJECTED_STRUCTURE';
            }
            $files[]=$item;
        }
        usort($files,fn($a,$b)=>strcmp($a['file'],$b['file']));
        $byDate=[];
        foreach ($files as $item) {
            if ($item['status']==='STRUCTURAL_CANDIDATE') {
                $byDate[$item['date']][]=$item['sha256'];
            }
        }
        ksort($byDate);
        $conflicts=[];
        foreach ($byDate as $date=>$hashes) {
            if (count(array_unique($hashes))>1) {
                $conflicts[]=$date;
            }
        }
        $dates=array_keys($byDate);
        $unambiguous=array_values(array_diff($dates,$conflicts));
        return ['files'=>$files,'candidate_dates'=>$dates,'conflicting_dates'=>$conflicts,
            'unambiguous_dates'=>$unambiguous,'coverage'=>$this->coverage($unambiguous),
            'rights_established'=>false,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    public function coverage(array $dates, ?array $expected = null): array
    {
        $actual=$this->normalizeDates($dates);
        $calendar=$expected===null ? null : $this->normalizeDates($expected);
        $count=count($actual);
        $targets=[];
        foreach (self::TARGETS as $target) {
            $targets[]=['target'=>$target,'available'=>$count,'additional'=>max(0,$target-$count),
                'count_sufficient'=>$count >= $target];
        }
        return ['observed_count'=>$count,'first_date'=>$actual[0]??null,'last_date'=>$actual[$count-1]??null,
            'targets'=>$targets,'calendar_verified'=>false,
            'calendar_status'=>$calendar===null?'NOT_SUPPLIED':'USER_SUPPLIED_UNVERIFIED',
            'missing_against_supplied_dates'=>$calendar===null?null:array_values(array_diff($calendar,$actual)),
            'unexpected_against_supplied_dates'=>$calendar===null?null:array_values(array_diff($actual,$calendar))];
    }

    private function normalizeDates(array $dates): array
    {
        if (!array_is_list($dates) || count($dates)>5000) {
            throw new \InvalidArgumentException('II_IDX_COVERAGE_DATES_INVALID');
        }
        foreach ($dates as $date) {
            $d=is_string($date)?\DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
            if (!$d || $d->format('Y-m-d')!==$date || $date>=now('Asia/Jakarta')->toDateString()) {
                throw new \InvalidArgumentException('II_IDX_COVERAGE_DATES_INVALID');
            }
        }
        $dates=array_values(array_unique($dates));
        sort($dates,SORT_STRING);
        return $dates;
    }
}
