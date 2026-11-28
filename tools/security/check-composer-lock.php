<?php
// Standalone inspection: deliberately does not load Composer autoload or application code.
declare(strict_types=1);

function reject(string $reason): never {
    fwrite(STDERR, "II_SECURITY_LOCK_REJECTED: ".$reason.PHP_EOL);
    exit(1);
}

$root=dirname(__DIR__,2).'/laravel_app';
try {
    $manifest=json_decode(file_get_contents($root.'/composer.json'),true,64,JSON_THROW_ON_ERROR);
    $lock=json_decode(file_get_contents($root.'/composer.lock'),true,64,JSON_THROW_ON_ERROR);
    if (!empty($manifest['repositories'])) reject('custom repositories');
    $seen=[];
    foreach (['packages','packages-dev'] as $group) {
        if (!isset($lock[$group]) || !is_array($lock[$group])) reject('missing lock group');
        foreach ($lock[$group] as $p) {
            $name=$p['name']??'';
            if (!is_string($name)||!preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D',$name)||isset($seen[$name])) reject('package identity');
            $seen[$name]=true;
            if (!preg_match('~^v?[0-9]+(?:\\.[0-9]+){1,3}$~D',$p['version']??'')) reject($name.' unstable or unqualified version');
            if (in_array($p['type']??'',['composer-plugin','composer-installer'],true)) reject($name.' executable plugin');
            $dist=$p['dist']??[];
            $source=$p['source']??[];
            $ref=$dist['reference']??'';
            if (!is_string($ref)||!preg_match('/^[a-f0-9]{40}$/D',$ref)||($source['reference']??null)!==$ref) reject($name.' unpinned source');
            if (($dist['type']??'')!=='zip'||!preg_match('~^https://api\\.github\\.com/repos/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/zipball/'.preg_quote($ref,'~').'$~D',$dist['url']??'')) reject($name.' distribution URL');
            if (($source['type']??'')!=='git'||!preg_match('~^https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\\.git)?$~D',$source['url']??'')) reject($name.' source URL');
        }
    }
    if (!$seen) reject('empty lock');
    echo 'II_COMPOSER_LOCK_STRUCTURE=PASS'.PHP_EOL;
    echo 'LOCKED_PACKAGES='.count($seen).PHP_EOL;
    echo 'MALWARE_FREE_ASSERTION=NONE'.PHP_EOL;
} catch (Throwable) {
    reject('invalid manifest or lock');
}
