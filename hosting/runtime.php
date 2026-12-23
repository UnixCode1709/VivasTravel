<?php
declare(strict_types=1);
const PRIVATE_ROOT = __DIR__;
function cfg(): array {
    static $config;
    return $config ??= is_file(PRIVATE_ROOT . '/config.php') ? require PRIVATE_ROOT . '/config.php' : [];
}
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function secured(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'); }
function read_json(string $name): array {
    return is_file(PRIVATE_ROOT . '/' . $name) ? json_decode((string)file_get_contents(PRIVATE_ROOT . '/' . $name), true, 512, JSON_THROW_ON_ERROR) : [];
}
function write_json(string $name, array $data): void {
    $path = PRIVATE_ROOT . '/' . $name;
    $tmp = tempnam(dirname($path), '.vivas-');
    if ($tmp === false) throw new RuntimeException('Storage unavailable');
    try {
        chmod($tmp, 0600);
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $path)) throw new RuntimeException('Cannot save');
    } finally { if (is_file($tmp)) unlink($tmp); }
}
function locked(string $name, callable $fn): mixed {
    $handle = fopen(PRIVATE_ROOT . '/' . $name . '.lock', 'c');
    if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException('Storage unavailable');
    try { return $fn(); } finally { flock($handle, LOCK_UN); fclose($handle); }
}
function session_open(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('VIVASSESSION');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['path'=>'/', 'httponly'=>true, 'secure'=>PHP_SAPI !== 'cli-server', 'samesite'=>'Strict']);
    session_start();
}
function csrf(): string { session_open(); return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function valid_csrf(): bool { return is_string($_POST['csrf'] ?? null) && hash_equals(csrf(), $_POST['csrf']); }
function admin_ok(): bool { session_open(); return ($_SESSION['admin_until'] ?? 0) > time(); }
function closed_headers(): void {
    header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY'); header('Referrer-Policy: same-origin'); header('X-Robots-Tag: noindex, nofollow');
}
function throttle(string $name, int $max, int $seconds): bool {
    return locked($name, function () use ($name, $max, $seconds) {
        $key=hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', cfg()['admin_password_hash'] ?? '');
        $rows=array_values(array_filter(read_json($name.'.json'), fn($r)=>$r['time']>time()-$seconds));
        if (count($rows)>=500 || count(array_filter($rows,fn($r)=>$r['key']===$key)) >= $max) return false;
        $rows[]=['key'=>$key,'time'=>time()]; write_json($name.'.json',$rows); return true;
    });
}
function input(string $key, int $max, bool $required=true): string {
    $v=$_POST[$key] ?? '';
    if (!is_string($v) || !preg_match('//u',$v) || strlen($v)>$max || str_contains($v,"\0")) throw new InvalidArgumentException('Проверьте заполнение полей.');
    $v=trim($v);
    if ($required && $v==='') throw new InvalidArgumentException('Заполните обязательные поля.');
    return $v;
}
function applications_live(): bool {
    $c=cfg();
    return secured() && !empty($c['applications_enabled']) && !empty($c['admin_password_hash']) && ($c['retention_days'] ?? 0)>0 && filter_var($c['notification_from'] ?? '',FILTER_VALIDATE_EMAIL) && filter_var($c['notification_to'] ?? '',FILTER_VALIDATE_EMAIL) && preg_match('~^https://[a-z0-9.-]+/?$~iD',$c['public_url'] ?? '');
}
// Build markup from a limited tree. Never trust HTML sent by a browser.
function rich_html(array $nodes, bool $blocks=true, int $depth=0): string {
    if ($depth>32 || !array_is_list($nodes)) throw new InvalidArgumentException('Слишком сложное форматирование.');
    $html='';
    foreach ($nodes as $node) {
        if (is_string($node)) { $html.=e($node); continue; }
        if (!is_array($node) || !is_string($node[0] ?? null)) throw new InvalidArgumentException('Ошибка формата текста.');
        $tag=$node[0];
        $attr=is_string($node[1] ?? null) ? $node[1] : '';
        if ($tag==='br') { $html.='<br>'; continue; }
        if ($tag==='img') {
            if (!preg_match('~^uploads/[a-f0-9]{32}\.(jpg|png|webp)$~D',$attr)) throw new InvalidArgumentException('Повторите загрузку фотографии.');
            $html.='<img loading="lazy" style="display:block;max-width:100%;height:auto;margin:1em auto" src="'.$attr.'" alt="'.e((string)($node[2] ?? '')).'">';
            continue;
        }
        $children=rich_html($node[2] ?? [],$blocks,$depth+1);
        $attrs='';
        if ($tag==='a') {
            if (!filter_var($attr,FILTER_VALIDATE_URL) || !preg_match('~^https?://~i',$attr)) throw new InvalidArgumentException('Укажите ссылку с https:// или http://');
            $attrs=' href="'.e($attr).'" rel="noopener noreferrer"';
        } elseif ($tag==='font') {
            if (preg_match('/^#[a-f0-9]{6}$/iD',$attr)) $attrs=' color="'.$attr.'"';
            elseif (preg_match('/^[1-7]$/D',$attr)) $attrs=' size="'.$attr.'"';
        } elseif (in_array($tag,['h2','h3','p','div','ul','ol','li'],true)) {
            if (!$blocks) {
                $style=match($tag) {
                    'h2'=>'font-size:1.55em;font-weight:700','h3'=>'font-size:1.25em;font-weight:700',
                    'ol'=>'list-style-type:decimal;padding-left:1.6em','ul'=>'list-style-type:disc;padding-left:1.6em',
                    'li'=>'display:list-item;list-style-type:inherit',default=>''
                };
                $attrs=' data-block="'.$tag.'" style="display:block;'.$style.'"';
                $tag='span';
            }
        } elseif (!in_array($tag,['b','strong','i','em','u','s'],true)) {
            throw new InvalidArgumentException('Неизвестное форматирование.');
        }
        $html.='<'.$tag.$attrs.'>'.$children.'</'.$tag.'>';
    }
    return $html;
}
function field_html(array $field, string|array $value): string {
    if (is_array($value) && $field['kind']==='area') return rich_html($value['rich'],!empty($field['paragraphs'])).($field['downloads'] ?? '');
    if ($field['kind']==='area') return (!empty($field['paragraphs']) ? implode('',array_map(fn($p)=>'<p>'.nl2br(e($p)).'</p>', preg_split('/\n\s*\n/', $value))) : nl2br(e($value))) . ($field['downloads'] ?? '');
    return e($value);
}
function revision(array $data): string { return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)); }
function render_page(string $slug, array $catalog): string {
    $changes=read_json('content.json');
    $tokens=[];
    foreach ($catalog[$slug]['fields'] as $token=>$field) $tokens[$token]=isset($changes[$slug][$token]) ? field_html($field,$changes[$slug][$token]) : $field['original'];
    $source=strtr((string)file_get_contents(PRIVATE_ROOT.'/templates/'.$slug.'.html'),$tokens);
    // Keep overview price cards in sync with edited country prices.
    $source=preg_replace_callback('~(<div class="visa-card\b.*?)(?=<div class="visa-card|</main>)~s', function($m) use($catalog,$changes) {
        // Only the card's first destination link identifies its country. The final
        // card can be followed by the complete catalogue, which links to all countries.
        if (!preg_match('~href="([a-z-]+)\.html"~',$m[0],$destination)) return $m[0];
        $country=$destination[1];
        foreach ($catalog[$country]['fields'] ?? [] as $token=>$field) if ($field['label']==='Цена' && isset($changes[$country][$token])) return preg_replace_callback('~(<strong>Стоимость:</strong>)\s*[^<]+~',fn($a)=>$a[1].' '.e($changes[$country][$token]),$m[0]);
        return $m[0];
    },$source);
    if (applications_live()) {
        $token=csrf(); $nonce=bin2hex(random_bytes(16));
        $source=preg_replace_callback('~<form[^>]*id="bookingForm"[^>]*>~',fn()=>'<form id="bookingForm" action="application.php" method="post" class="modal-form"><input type="hidden" name="csrf" value="'.e($token).'"><input type="hidden" name="request_id" value="'.$nonce.'"><div class="form-trap" aria-hidden="true"><label>Оставьте пустым<input name="website" tabindex="-1" autocomplete="off"></label></div>',$source);
        $source=str_replace('Подготовить письмо</button>','Отправить заявку</button>',$source);
        $source=str_replace('Данные не сохраняются на этом сайте.', 'Заявка будет сохранена в закрытом разделе сайта для обработки менеджером.', $source);
        $source=preg_replace('~(<p class="modal-subtitle">)Заполните форму, чтобы подготовить письмо.*?</p>~s','$1Заполните форму, чтобы отправить заявку менеджеру. Она будет сохранена в закрытом разделе сайта.</p>',$source);
    }
    $id=cfg()['metrika_id'] ?? '';
    if (preg_match('/^[0-9]+$/D',(string)$id)) $source=str_replace('<script src="updates.js','<script>window.VIVAS_CONFIG.metrikaId='.json_encode((string)$id).';</script><script src="updates.js',$source);
    return $source;
}
