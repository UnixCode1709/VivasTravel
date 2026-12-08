<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/runtime.php';
closed_headers(); header('Content-Type: application/json; charset=UTF-8');
function reply(int $status, array $data): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE); exit; }
if ($_SERVER['REQUEST_METHOD']!=='POST') reply(405,['accepted'=>false]);
if (!applications_live()) reply(503,['accepted'=>false,'message'=>'Приём заявок пока не подключён.']);
session_open();
try {
    if (!valid_csrf()) reply(403,['accepted'=>false,'message'=>'Обновите страницу.']);
    if (input('website',200,false)!=='') reply(400,['accepted'=>false]);
    if (input('personalConsent',20)!=='on') throw new InvalidArgumentException('Необходимо согласие на обработку данных.');
    $nonce=input('request_id',32);
    if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) throw new InvalidArgumentException('Обновите страницу.');
    $name=input('name',300); $phone=input('phone',100); $email=input('email',254);
    $direction=input('direction',500); $message=input('message',6000,false);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen(preg_replace('/\D/','',$phone))<7) throw new InvalidArgumentException('Проверьте телефон и почту.');
    $key=hash_hmac('sha256',session_id().$nonce,cfg()['admin_password_hash']);
    $result=locked('applications',function() use($key,$name,$phone,$email,$direction,$message) {
        $rows=read_json('applications.json');
        if (isset($rows[$key])) return ['reference'=>$rows[$key]['reference'],'new'=>false];
        if (!throttle('form-limits',5,900)) reply(429,['accepted'=>false,'message'=>'Попробуйте позднее или позвоните менеджеру.']);
        $ref=strtoupper(bin2hex(random_bytes(6)));
        $rows[$key]=['reference'=>$ref,'created'=>gmdate('c'),'name'=>$name,'phone'=>$phone,'email'=>$email,'direction'=>$direction,'message'=>$message,'consent'=>['document'=>'https://vivas-travel.ru/consent.html','accepted'=>true]];
        write_json('applications.json',$rows);
        return ['reference'=>$ref,'new'=>true];
    });
    if ($result['new']) {
        $c=cfg();
        $body="New application #".$result['reference']."\n".rtrim($c['public_url'],'/').'/editor.php?view=inbox';
        $sent=@mail($c['notification_to'],'VIVAS application #'.$result['reference'],$body,['From'=>$c['notification_from'],'Content-Type'=>'text/plain; charset=UTF-8']);
        if (!$sent) error_log('VIVAS notification failed for '.$result['reference']);
    }
    reply(200,['accepted'=>true,'reference'=>$result['reference'],'nextRequestId'=>bin2hex(random_bytes(16))]);
} catch (InvalidArgumentException $ex) { reply(422,['accepted'=>false,'message'=>$ex->getMessage()]); }
catch (Throwable $ex) { error_log('VIVAS application storage failure'); reply(500,['accepted'=>false,'message'=>'Не удалось сохранить заявку. Позвоните менеджеру.']); }
