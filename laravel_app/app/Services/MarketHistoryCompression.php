<?php
namespace App\Services;
final class MarketHistoryCompression
{
    public static function encode(string $raw):string
    {
        $compressed=gzencode($raw,6);
        if($compressed===false)throw new \RuntimeException('II_HISTORY_COMPRESS');
        return base64_encode($compressed);
    }
    public static function decode(string $encoded,int $maxBytes,string $encoding='gzip_base64'):string
    {
        if(strlen($encoded)>4*(int)ceil(($maxBytes+65536)/3))throw new \RuntimeException('II_HISTORY_COMPRESSED_SIZE');
        $bytes=base64_decode($encoded,true);
        if($bytes===false)throw new \RuntimeException('II_HISTORY_ENCODING');
        $raw=match($encoding){'base64'=>$bytes,'gzip_base64'=>@gzdecode($bytes,$maxBytes+1),default=>false};
        if($raw===false||strlen($raw)>$maxBytes)throw new \RuntimeException('II_HISTORY_DECOMPRESS');
        return $raw;
    }
}
