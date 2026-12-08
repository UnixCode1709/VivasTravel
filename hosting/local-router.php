<?php
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (str_starts_with($path,'/private/')) { http_response_code(403); exit; }
if ($path==='/' || preg_match('~^/([a-z-]+)\.html$~',$path,$m)) {
    $_GET['page']=$m[1] ?? 'index'; require getcwd().'/index.php'; return true;
}
return false;
