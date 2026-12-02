<?php
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
$email = strtolower(trim((string)($_GET['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    exit('E-mail inválido.');
}
$log = '/var/www/mass-mailer-jobs/unsubscribed.log';
@file_put_contents($log, date(DATE_ATOM) . ' ' . $email . PHP_EOL, FILE_APPEND | LOCK_EX);
?>
<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Descadastro</title><body style="font-family:system-ui;background:#05060a;color:#f2f4f8;padding:40px"><h1>Descadastro confirmado</h1><p>Seu e-mail foi registrado para não receber novas mensagens.</p></body></html>
