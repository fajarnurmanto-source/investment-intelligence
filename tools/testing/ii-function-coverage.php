<?php
// CI-only inventory. No execution of application methods by this reporter.
if ($argc !== 3 || !is_file($argv[1]) || !is_dir($argv[2])) {
    fwrite(STDERR, "II_FUNCTION_AUDIT_INPUT_INVALID\n"); exit(1);
}
$root = realpath($argv[2]);
$xml = simplexml_load_file($argv[1], 'SimpleXMLElement', LIBXML_NONET);
if ($xml === false) { fwrite(STDERR, "II_CLOVER_INVALID\n"); exit(1); }
$coverage = [];
foreach ($xml->xpath('//file') ?: [] as $file) {
    $path = realpath((string)$file['name']);
    if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) continue;
    foreach ($file->line as $line) {
        if ((string)$line['type'] === 'method') {
            $coverage[$path][(int)$line['num']][] = ['name'=>(string)$line['name'], 'count'=>(int)$line['count']];
        }
    }
}
$total = ['named_functions'=>0,'reported_executed'=>0,'reported_not_executed'=>0,'declaration_only'=>0,'unmapped'=>0];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $file) if ($file->isFile() && $file->getExtension() === 'php') $files[]=$file->getRealPath();
sort($files);
foreach ($files as $path) {
    $tokens = PhpToken::tokenize(file_get_contents($path), TOKEN_PARSE);
    $relative = substr($path, strlen($root)+1);
    $counts = array_fill_keys(array_keys($total), 0);
    $issues = [];
    foreach ($tokens as $i => $token) {
        if ($token->id !== T_FUNCTION) continue;
        $j=$i+1;
        while (isset($tokens[$j]) && ($tokens[$j]->isIgnorable() || $tokens[$j]->text === '&')) $j++;
        if (!isset($tokens[$j]) || $tokens[$j]->id !== T_STRING) continue;
        $name = $tokens[$j]->text;
        $counts['named_functions']++;
        // Clover reports method entries; absence is explicitly unknown, not zero coverage.
        $hits = array_values(array_filter($coverage[$path][$token->line] ?? [], static fn($v)=>$v['name']===$name || str_ends_with($v['name'],'::'.$name)));
        // Declarations terminate at a semicolon after their parameter/return type,
        // whereas executable functions open a body. Do not count interface or
        // abstract declarations as missing executable test paths.
        $depth=0;$body=null;
        for($k=$j+1;isset($tokens[$k]);$k++){
            $v=$tokens[$k]->text;
            if($v==='(')$depth++;
            elseif($v===')')$depth--;
            elseif($depth===0&&in_array($v,[';','{'],true)){$body=$v;break;}
        }
        $state=$body===';'?'declaration_only':(count($hits)!==1?'unmapped':($hits[0]['count']>0?'reported_executed':'reported_not_executed'));
        $counts[$state]++;
        if ($state!=='reported_executed') $issues[]=['function'=>$name,'line'=>$token->line,'state'=>$state];
    }
    foreach ($counts as $k=>$v) $total[$k]+=$v;
    echo 'II_FUNCTION_FILE='.json_encode(['file'=>$relative]+$counts+['review'=>$issues],JSON_THROW_ON_ERROR)."\n";
}
if ($total['named_functions']===0) exit(1);
$metrics=$xml->xpath('/coverage/project/metrics')[0]??null;
echo 'II_FUNCTION_AUDIT='.json_encode($total+['app_files'=>count($files),'clover_project_metrics'=>$metrics? (array)$metrics->attributes():null],JSON_THROW_ON_ERROR)."\n";
