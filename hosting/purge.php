<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit; }
require __DIR__.'/runtime.php';
$days=(int)(cfg()['retention_days'] ?? 0);
if ($days<=0) exit('Configure retention_days first.');
locked('applications',function() use($days) {
    $closed=(cfg()['retention_basis'] ?? 'created')==='closed';
    write_json('applications.json',array_filter(read_json('applications.json'),function($r) use($days,$closed) {
        $date=$closed ? ($r['closed_at'] ?? null) : ($r['created'] ?? null);
        return !$date || strtotime($date)===false || strtotime($date)>=time()-$days*86400;
    }));
});
