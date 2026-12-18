<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/runtime.php';
closed_headers(); header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!secured() || empty(cfg()['admin_password_hash'])) { http_response_code(503); exit('Редактор пока не настроен.'); }
$catalog=array_filter(read_json('catalog.json'),fn($p)=>!empty($p['fields']));
$page=$_GET['page'] ?? 'index';
if (!is_string($page) || !isset($catalog[$page])) $page='index';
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
        elseif ($action==='save' && admin_ok() && !$inbox) {
            $updates=[];
            foreach ($catalog[$page]['fields'] as $token=>$field) {
                if ($field['kind']==='image') {
                    $file=$_FILES[$token] ?? null;
                    if (!$file || $file['error']===UPLOAD_ERR_NO_FILE) continue;
                    if ($file['error']!==UPLOAD_ERR_OK || $file['size']>5_000_000 || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Фото не загружено. Максимум 5 МБ.');
                    $info=getimagesize($file['tmp_name']);
                    $ext=$info ? ([IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png',IMAGETYPE_WEBP=>'webp'][$info[2]] ?? null) : null;
                    if (!$ext || $info[0]*$info[1]>40_000_000) throw new InvalidArgumentException('Выберите JPG, PNG или WebP до 40 мегапикселей.');
                    $dest='uploads/'.bin2hex(random_bytes(16)).'.'.$ext;
                    if (!move_uploaded_file($file['tmp_name'],__DIR__.'/'.$dest)) throw new RuntimeException('Photo storage failure');
                    $updates[$token]=$dest;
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
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Редактор ВИВАС</title><link rel="stylesheet" href="editor.css"></head><body><main><h1>Редактор ВИВАС</h1>
<?php if($error): ?><p role="alert" class="error"><?=e($error)?></p><?php endif ?>
<?php if(!admin_ok()): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="login"><label for="password">Пароль</label><input id="password" name="password" type="password" autocomplete="current-password" required><button>Войти</button></form>
<?php else: ?><nav><a href="editor.php">Страницы</a> <a href="editor.php?view=inbox">Входящие заявки</a></nav><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="logout"><button>Выйти</button></form>
<?php if($inbox): ?><h2>Входящие заявки</h2><p>Закрытые обращения хранятся ещё один год. Пока обращение в работе, срок хранения после закрытия не отсчитывается.</p><?php if($saved): ?><p role="status">Статус заявки сохранён.</p><?php endif ?><?php $rows=read_json('applications.json'); if(!$rows): ?><p>Новых заявок пока нет.</p><?php endif; foreach(array_reverse($rows) as $row): ?><article><h3>№ <?=e($row['reference'])?></h3><?php foreach(['created'=>'Получена','name'=>'Имя','phone'=>'Телефон','email'=>'Почта','direction'=>'Направление','message'=>'Комментарий'] as $key=>$label): ?><p><strong><?=e($label)?></strong> <?=nl2br(e($row[$key]))?></p><?php endforeach ?><p><strong>Статус:</strong> <?=empty($row['closed_at'])?'В работе':'Закрыта '.e($row['closed_at'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="reference" value="<?=e($row['reference'])?>"><input type="hidden" name="action" value="<?=empty($row['closed_at'])?'close-request':'reopen-request'?>"><button><?=empty($row['closed_at'])?'Закрыть обращение':'Вернуть в работу'?></button></form></article><?php endforeach ?>
<?php else: ?><div class="layout"><aside><ul><?php foreach($catalog as $slug=>$item): ?><li><a href="?page=<?=e($slug)?>"><?=e($item['title'])?></a></li><?php endforeach ?></ul></aside><section><h2><?=e($catalog[$page]['title'])?></h2><p>Тексты вводите обычным текстом. Абзацы разделяйте пустой строкой. Опросники сохраняются при изменении списка документов.</p>
<?php if($saved): ?><p role="status">Сохранено.</p><?php endif ?><a href="<?=e($page)?>.html" target="_blank" rel="noopener">Посмотреть страницу</a>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save">
<?php $current=read_json('content.json')[$page] ?? []; ?><input type="hidden" name="revision" value="<?=e(revision($current))?>"><?php foreach($catalog[$page]['fields'] as $token=>$field): $value=$current[$token] ?? $field['value']; ?><label for="<?=e($token)?>"><?=e($field['label'])?></label>
<?php if($field['kind']==='image'): ?><img class="thumb" src="<?=e($value)?>" alt="Текущее фото"><input id="<?=e($token)?>" name="<?=e($token)?>" type="file" accept="image/jpeg,image/png,image/webp">
<?php elseif($field['kind']==='area'): ?><textarea id="<?=e($token)?>" name="<?=e($token)?>" rows="6" maxlength="40000"><?=e($value)?></textarea>
<?php else: ?><input id="<?=e($token)?>" name="<?=e($token)?>" value="<?=e($value)?>" maxlength="2000"><?php endif; endforeach ?><button>Сохранить</button></form></section></div><?php endif; endif ?></main></body></html>
