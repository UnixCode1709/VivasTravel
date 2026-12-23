<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/runtime.php';
closed_headers(); header('Content-Type: text/html; charset=UTF-8');
$nonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; style-src-attr 'unsafe-inline'; script-src 'nonce-$nonce'; connect-src 'self'; img-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!secured() || empty(cfg()['admin_password_hash'])) { http_response_code(503); exit('Редактор пока не настроен.'); }
function editor_catalog(): array {
    $catalog=array_filter(read_json('catalog.json'),fn($p)=>!empty($p['fields']));
    $page=$_GET['page'] ?? 'index';
    return [$catalog,is_string($page) && isset($catalog[$page]) ? $page : 'index'];
}
$inbox=($_GET['view'] ?? '')==='inbox';
$error=''; $saved=false;
session_open();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!valid_csrf()) throw new InvalidArgumentException('Обновите страницу и повторите действие.');
        $action=input('action',20);
        if ($action==='login' && !admin_ok()) {
            if (!throttle('login-limits',5,900)) throw new InvalidArgumentException('Повторите вход через 15 минут.');
            if (!password_verify(input('password',1000),cfg()['admin_password_hash'])) throw new InvalidArgumentException('Неверный пароль.');
            session_regenerate_id(true); $_SESSION['admin_until']=time()+3600; unset($_SESSION['csrf']);
        } elseif ($action==='logout' && admin_ok()) { $_SESSION=[]; session_destroy(); }
        elseif (in_array($action,['close-request','reopen-request'],true) && admin_ok() && $inbox) {
            $reference=input('reference',12);
            locked('applications',function() use($reference,$action) {
                $rows=read_json('applications.json'); $found=false;
                foreach($rows as &$row) if(hash_equals($row['reference'],$reference)) {
                    if($action==='close-request') $row['closed_at'] ??= gmdate('c');
                    else unset($row['closed_at']);
                    $found=true; break;
                }
                unset($row);
                if(!$found) throw new InvalidArgumentException('Заявка не найдена.');
                write_json('applications.json',$rows);
            });
            $saved=true;
        }
        elseif ($action==='inline-photo' && admin_ok()) {
            $path=store_photo($_FILES['photo'] ?? []);
            header('Content-Type: application/json');
            exit(json_encode(['path'=>$path]));
        }
        elseif ($action==='save' && admin_ok() && !$inbox) {
            [$catalog,$page]=editor_catalog();
            $updates=[];
            foreach ($catalog[$page]['fields'] as $token=>$field) {
                if ($field['kind']==='image') {
                    $file=$_FILES[$token] ?? null;
                    if (!$file || $file['error']===UPLOAD_ERR_NO_FILE) continue;
                    $updates[$token]=store_photo($file);
                } elseif ($field['kind']==='area' && isset($_POST['visual'][$token])) {
                    $raw=$_POST['visual'][$token];
                    if ($raw==='') continue;
                    if (!is_string($raw) || strlen($raw)>240000) throw new InvalidArgumentException('Уменьшите объём текста.');
                    $tree=json_decode($raw,true,80,JSON_THROW_ON_ERROR);
                    rich_html($tree);
                    $updates[$token]=['rich'=>$tree];
                } else { $updates[$token]=input($token,$field['kind']==='area'?40000:2000,false); }
            }
            locked('content',function() use($page,$updates) {
                $data=read_json('content.json');
                if (!hash_equals(revision($data[$page] ?? []),input('revision',64))) throw new InvalidArgumentException('Страница была изменена в другом окне. Обновите её перед сохранением.');
                $data[$page]=array_replace($data[$page] ?? [],$updates); write_json('content.json',$data);
            });
            $saved=true;
        } else { throw new InvalidArgumentException('Войдите в редактор.'); }
    } catch (InvalidArgumentException $ex) { $error=$ex->getMessage(); }
    catch (Throwable $ex) { $error='Не удалось сохранить. Проверьте права записи на сервере.'; error_log('VIVAS editor save failure'); }
}
function store_photo(array $file): string {
    if (($file['error'] ?? -1)!==UPLOAD_ERR_OK || $file['size']>5_000_000 || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Фото не загружено. Максимум 5 МБ.');
    $info=@getimagesize($file['tmp_name']);
    $ext=$info ? ([IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png',IMAGETYPE_WEBP=>'webp'][$info[2]] ?? null) : null;
    if (!$ext || $info[0]*$info[1]>40_000_000) throw new InvalidArgumentException('Выберите JPG, PNG или WebP до 40 мегапикселей.');
    $dest='uploads/'.bin2hex(random_bytes(16)).'.'.$ext;
    if (!move_uploaded_file($file['tmp_name'],__DIR__.'/'.$dest)) throw new RuntimeException('Photo storage failure');
    return $dest;
}
if (admin_ok() && !$inbox && !isset($catalog)) [$catalog,$page]=editor_catalog();
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Редактор ВИВАС</title>
<style nonce="<?=e($nonce)?>"><?php if (is_readable(__DIR__.'/editor.css')) readfile(__DIR__.'/editor.css'); ?>
.visual{min-height:110px;padding:14px;border:1px solid #91a9af;overflow-wrap:anywhere;border-radius:0 0 8px 8px}
.visual:focus{outline:2px solid #126965}.visual img{display:block;max-width:100%;height:auto;margin:1em auto}
.tools,.actions{display:flex;flex-wrap:wrap;gap:5px;background:#edf5f4;padding:8px;position:sticky;top:0;z-index:1}
.actions{bottom:0;top:auto;margin-top:18px}.actions button,.tools button{margin:0}
.tools button,.tools select,.tools input{color:#164d49;background:white;border:1px solid #cadeda;border-radius:6px;padding:5px 8px;font-size:14px;cursor:pointer}
.tools input{width:38px;height:34px;padding:3px}.tools button:hover{background:#d1ede9}
.tools button:first-child{font-weight:bold}.tools button:nth-child(2){font-style:italic}.tools button:nth-child(3){text-decoration:underline}
dialog{width:min(820px,85vw);border:0;border-radius:14px;padding:24px}dialog::backdrop{background:#162e3688}dialog .visual{min-height:0;border:0;padding:0}dialog h4{color:#126965;border-top:1px solid #ddd;padding-top:12px}
</style></head><body><main><h1>Редактор ВИВАС</h1>
<?php if($error): ?><p role="alert" class="error"><?=e($error)?></p><?php endif ?>
<?php if(!admin_ok()): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="login"><label for="password">Пароль</label><input id="password" name="password" type="password" autocomplete="current-password" required><button>Войти</button></form>
<?php else: ?><nav><a href="editor.php">Страницы</a> <a href="editor.php?view=inbox">Входящие заявки</a></nav><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="logout"><button>Выйти</button></form>
<?php if($inbox): ?><h2>Входящие заявки</h2><p>Закрытые обращения хранятся ещё один год. Пока обращение в работе, срок хранения после закрытия не отсчитывается.</p><?php if($saved): ?><p role="status">Статус заявки сохранён.</p><?php endif ?><?php $rows=read_json('applications.json'); if(!$rows): ?><p>Новых заявок пока нет.</p><?php endif; foreach(array_reverse($rows) as $row): ?><article><h3>№ <?=e($row['reference'])?></h3><?php foreach(['created'=>'Получена','name'=>'Имя','phone'=>'Телефон','email'=>'Почта','direction'=>'Направление','message'=>'Комментарий'] as $key=>$label): ?><p><strong><?=e($label)?></strong> <?=nl2br(e($row[$key]))?></p><?php endforeach ?><p><strong>Статус:</strong> <?=empty($row['closed_at'])?'В работе':'Закрыта '.e($row['closed_at'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="reference" value="<?=e($row['reference'])?>"><input type="hidden" name="action" value="<?=empty($row['closed_at'])?'close-request':'reopen-request'?>"><button><?=empty($row['closed_at'])?'Закрыть обращение':'Вернуть в работу'?></button></form></article><?php endforeach ?>
<?php else: ?><div class="layout"><aside><ul><?php foreach($catalog as $slug=>$item): ?><li><a href="?page=<?=e($slug)?>"><?=e($item['title'])?></a></li><?php endforeach ?></ul></aside><section><h2><?=e($catalog[$page]['title'])?></h2><p>Выделите текст и выберите оформление. Чтобы вставить фото, поставьте курсор в нужное место и нажмите «Фото». Опросники сохраняются при изменении списка документов.</p>
<?php if($saved): ?><p role="status">Сохранено.</p><?php endif ?><a href="<?=e($page)?>.html" target="_blank" rel="noopener">Посмотреть страницу</a>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save">
<?php $current=read_json('content.json')[$page] ?? []; ?><input type="hidden" name="revision" value="<?=e(revision($current))?>"><?php foreach($catalog[$page]['fields'] as $token=>$field): $value=$current[$token] ?? $field['value']; ?><label for="<?=e($token)?>"><?=e($field['label'])?></label>
<?php if($field['kind']==='image'): ?><img class="thumb" src="<?=e($value)?>" alt="Текущее фото"><input id="<?=e($token)?>" name="<?=e($token)?>" type="file" accept="image/jpeg,image/png,image/webp">
<?php elseif($field['kind']==='area'): ?>
<input type="hidden" name="visual[<?=e($token)?>]" value="">
<div class="visual" id="<?=e($token)?>" role="textbox" aria-label="<?=e($field['label'])?>" aria-multiline="true"><?=is_array($value)?rich_html($value['rich']):field_html(['kind'=>'area','paragraphs'=>$field['paragraphs']],$value)?></div>
<?php else: ?><input id="<?=e($token)?>" name="<?=e($token)?>" value="<?=e($value)?>" maxlength="2000"><?php endif; endforeach ?>
<div class="actions"><button type="button" id="preview" hidden>Предпросмотр</button> <button id="publish">Сохранить</button></div></form></section></div>
<dialog id="review"><button type="button" id="back">Вернуться к правкам</button><section></section></dialog>
<script nonce="<?=e($nonce)?>" src="visual.js?v=1"></script>
<?php endif; endif ?></main></body></html>
