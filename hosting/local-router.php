<?php
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if ($path==='/' || preg_match('~^/([a-z-]+)\.html$~',$path,$m)) {
    $_GET['page']=$m[1] ?? 'index'; require getcwd().'/index.php'; return true;
}
return false;
