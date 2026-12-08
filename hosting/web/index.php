<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/runtime.php';
$page = $_GET['page'] ?? 'index';
$catalog = read_json('catalog.json');
if (!is_string($page) || !isset($catalog[$page])) { http_response_code(404); exit('Страница не найдена'); }
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo render_page($page, $catalog);
