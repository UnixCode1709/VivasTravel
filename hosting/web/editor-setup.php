<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/runtime.php';
closed_headers(); header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$token=$_SERVER['REQUEST_METHOD']==='POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
function setup_valid(mixed $token): bool {
    if(!secured() || !empty(cfg()['admin_password_hash']) || !is_string($token)) return false;
    $state=read_json('editor-setup.json');
    return empty($state['used']) && ($state['expires'] ?? 0)>time() && isset($state['token_hash']) && hash_equals($state['token_hash'],hash('sha256',$token));
}
if(!setup_valid($token)) { http_response_code(404); exit('Ссылка настройки недействительна или уже использована.'); }
session_open(); $error='';
if($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if(!valid_csrf()) throw new InvalidArgumentException('Обновите страницу и повторите настройку.');
        $password=input('password',72); $confirmation=input('confirmation',72);
        if(preg_match_all('/./us',$password)<12) throw new InvalidArgumentException('Используйте пароль длиной не менее 12 символов.');
        if(!hash_equals($password,$confirmation)) throw new InvalidArgumentException('Пароли не совпадают.');
        locked('editor-setup',function() use($token,$password) {
            if(!setup_valid($token)) throw new InvalidArgumentException('Ссылка уже использована.');
            // Recheck the file under the lock: two setup tabs must not overwrite an account.
            $path=PRIVATE_ROOT.'/config.php';
            $settings=is_file($path) ? require $path : [];
            if(!empty($settings['admin_password_hash'])) throw new InvalidArgumentException('Редактор уже настроен.');
            $settings['admin_password_hash']=password_hash($password,PASSWORD_DEFAULT);
            $settings['public_url']='https://vivas-travel.ru';
            $settings['retention_days']=365;
            $settings['retention_basis']='closed';
            $settings['applications_enabled']=$settings['applications_enabled'] ?? false;
            $settings['notification_to']='vivastravel@mail.ru';
            $tmp=tempnam(PRIVATE_ROOT,'.setup-');
            if($tmp===false) throw new RuntimeException('Cannot create config');
            try {
                chmod($tmp,0600);
                if(file_put_contents($tmp,"<?php\nreturn ".var_export($settings,true).";\n",LOCK_EX)===false || !rename($tmp,$path)) throw new RuntimeException('Cannot write config');
            } finally { if(is_file($tmp)) unlink($tmp); }
            write_json('editor-setup.json',['used'=>true]);
        });
        session_regenerate_id(true); $_SESSION['admin_until']=time()+3600; unset($_SESSION['csrf']);
        header('Location: editor.php',true,303); exit;
    } catch(InvalidArgumentException $ex) { $error=$ex->getMessage(); }
    catch(Throwable $ex) { $error='Не удалось сохранить настройки. Обратитесь к разработчику.'; error_log('VIVAS initial editor setup failure'); }
}
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Настройка редактора ВИВАС</title><link rel="stylesheet" href="editor.css"></head><body><main><h1>Настройка редактора ВИВАС</h1><p>Создайте пароль для единственного пользователя редактора. Эта ссылка работает один раз. Пароль от хостинга использовать не нужно.</p><?php if($error): ?><p role="alert" class="error"><?=e($error)?></p><?php endif ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="token" value="<?=e($token)?>"><label for="password">Новый пароль, не менее 12 символов</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required><label for="confirmation">Повторите пароль</label><input id="confirmation" name="confirmation" type="password" autocomplete="new-password" minlength="12" required><button>Создать доступ к редактору</button></form></main></body></html>
