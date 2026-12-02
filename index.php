<?php
declare(strict_types=1);

session_name('ares_session');
$sessionSavePath = __DIR__ . '/../sessions';
@mkdir($sessionSavePath, 0777, true);
session_save_path($sessionSavePath);
ini_set('session.cookie_path', '/');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

if (empty($_SESSION['autenticado']) || $_SESSION['autenticado'] !== true) {
    header('Location: /login.php?retorno=' . rawurlencode('/mass-mailer/'));
    exit;
}
if (empty($_SESSION['mass_mailer_csrf_token'])) {
    $_SESSION['mass_mailer_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['mass_mailer_csrf_token'];
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'unsafe-inline'; script-src 'nonce-$csrfToken'; connect-src 'self'; frame-ancestors 'none'");

$jobsRoot = getenv('MASS_MAILER_JOBS_DIR') ?: '/var/www/mass-mailer-jobs';
if (!is_dir($jobsRoot)) {
    @mkdir($jobsRoot, 0750, true);
}

function e(mixed $value): string {
    if (is_array($value)) return '';
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function jsonResponse(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function validJobId(string $id): bool {
    return (bool)preg_match('/^[a-f0-9]{16}$/', $id);
}
function jobPath(string $root, string $id, string $file = ''): string {
    return $root . '/' . $id . ($file !== '' ? '/' . $file : '');
}
function readMeta(string $path): array {
    if (!is_file($path)) return ['total' => 0, 'dry_run' => false];
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : ['total' => 0, 'dry_run' => false];
}
function countRecipients(string $csvPath): int {
    $handle = fopen($csvPath, 'rb');
    if (!$handle) return 0;
    $header = fgetcsv($handle);
    if (!$header) { fclose($handle); return 0; }
    $emailIndex = null;
    foreach ($header as $i => $name) {
        if (strtolower(trim((string)$name)) === 'email') { $emailIndex = $i; break; }
    }
    if ($emailIndex === null) { fclose($handle); return 0; }
    $seen = [];
    while (($row = fgetcsv($handle)) !== false) {
        $email = strtolower(trim((string)($row[$emailIndex] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $seen[$email] = true;
    }
    fclose($handle);
    return count($seen);
}
function createRecipientsCsv(string $text, string $path): int {
    $rows = preg_split('/\r?\n/', trim($text));
    $seen = [];
    $handle = fopen($path, 'wb');
    if (!$handle) throw new RuntimeException('Não foi possível criar o CSV.');
    fputcsv($handle, ['email', 'name']);
    foreach ($rows as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $parts = preg_split('/[;,\t]/', $line);
        $email = strtolower(trim((string)($parts[0] ?? '')));
        $name = trim((string)($parts[1] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email])) continue;
        $seen[$email] = true;
        fputcsv($handle, [$email, $name]);
    }
    fclose($handle);
    return count($seen);
}
function resultsInfo(string $path): array {
    $info = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'dry_run' => 0, 'rows' => []];
    if (!is_file($path)) return $info;
    $handle = fopen($path, 'rb');
    if (!$handle) return $info;
    $header = fgetcsv($handle);
    if (!$header) { fclose($handle); return $info; }
    while (($row = fgetcsv($handle)) !== false) {
        $item = array_combine($header, $row + array_fill(0, count($header), ''));
        if (!is_array($item)) continue;
        $info['processed']++;
        $status = (string)($item['status'] ?? '');
        if ($status === 'sent') $info['sent']++;
        elseif ($status === 'failed') $info['failed']++;
        elseif ($status === 'dry-run') $info['dry_run']++;
        if (count($info['rows']) < 200) {
            $info['rows'][] = [
                'email' => $item['email'] ?? '',
                'status' => $status,
                'error' => $item['error'] ?? '',
            ];
        }
    }
    fclose($handle);
    return $info;
}
function logTail(string $path, int $lines = 18): array {
    if (!is_file($path)) return [];
    $content = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    return $content ? array_slice($content, -$lines) : [];
}

// Download do relatório CSV.
if (isset($_GET['download'], $_GET['job'])) {
    $job = (string)$_GET['job'];
    if (!validJobId($job)) { http_response_code(400); exit('Job inválido.'); }
    $path = jobPath($jobsRoot, $job, 'results.csv');
    if (!is_file($path)) { http_response_code(404); exit('Relatório ainda não disponível.'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mass-mailer-' . $job . '.csv"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// Polling do progresso.
if (isset($_GET['poll'])) {
    $job = (string)($_GET['job'] ?? '');
    if (!validJobId($job)) jsonResponse(['ok' => false, 'error' => 'Job inválido.'], 400);
    $meta = readMeta(jobPath($jobsRoot, $job, 'meta.json'));
    $result = resultsInfo(jobPath($jobsRoot, $job, 'results.csv'));
    $exitPath = jobPath($jobsRoot, $job, 'exit.code');
    $completed = is_file($exitPath);
    $exitCode = $completed ? (int)trim((string)@file_get_contents($exitPath)) : null;
    jsonResponse([
        'ok' => $completed && $result['failed'] === 0 && $exitCode === 0,
        'status' => $completed ? 'completed' : 'running',
        'total' => (int)($meta['total'] ?? 0),
        'processed' => $result['processed'],
        'sent' => $result['sent'],
        'failed' => $result['failed'],
        'dry_run' => $result['dry_run'],
        'exit_code' => $exitCode,
        'results' => $result['rows'],
        'log' => logTail(jobPath($jobsRoot, $job, 'mailer.log')),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Token de segurança inválido.');
        }
        $host = trim((string)($_POST['host'] ?? '127.0.0.1'));
        if (!preg_match('/^(localhost|127\.0\.0\.1|[a-z0-9.-]+)$/i', $host) || strlen($host) > 253) {
            throw new RuntimeException('Servidor SMTP inválido.');
        }
        $port = filter_var($_POST['port'] ?? 587, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) throw new RuntimeException('Porta SMTP inválida.');
        $mode = (string)($_POST['mode'] ?? 'starttls');
        if (!in_array($mode, ['starttls', 'ssl', 'plain'], true)) throw new RuntimeException('Modo SMTP inválido.');
        $user = trim((string)($_POST['user'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $from = trim((string)($_POST['from'] ?? ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail remetente inválido.');
        $fromName = trim((string)($_POST['from_name'] ?? ''));
        if (strlen($fromName) > 120 || strlen($user) > 320 || strlen($password) > 500) throw new RuntimeException('Campo de autenticação muito longo.');
        $subject = trim((string)($_POST['subject'] ?? ''));
        if ($subject === '' || strlen($subject) > 200) throw new RuntimeException('Informe um assunto de até 200 caracteres.');
        $body = (string)($_POST['body'] ?? '');
        if (trim($body) === '' || strlen($body) > 200000) throw new RuntimeException('Informe o corpo da mensagem (até 200 mil caracteres).');
        $html = (string)($_POST['html'] ?? '');
        if (strlen($html) > 200000) throw new RuntimeException('HTML muito longo.');
        $workers = filter_var($_POST['workers'] ?? 4, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8]]);
        $rate = filter_var($_POST['rate'] ?? 5, FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0.2, 'max_range' => 20]]);
        $batch = filter_var($_POST['batch'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $retries = filter_var($_POST['retries'] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        if ($workers === false || $rate === false || $batch === false || $retries === false) throw new RuntimeException('Workers, rate, batch ou retries inválidos.');
        $dryRun = !empty($_POST['dry_run']);
        // Se o usuário deixar a senha em branco no SMTP local padrão,
        // usa a credencial protegida da VPS, sem salvá-la no código ou no navegador.
        if ($password === '' && $user === 'mailer' && $host === 'example.com') {
            $credentialFile = '/etc/mass-mailer/credentials.ini';
            if (is_readable($credentialFile)) {
                $credentials = parse_ini_file($credentialFile, false, INI_SCANNER_RAW);
                if (is_array($credentials) && !empty($credentials['SMTP_PASSWORD'])) {
                    $password = (string)$credentials['SMTP_PASSWORD'];
                }
            }
        }
        if (!$dryRun && empty($_POST['consent'])) throw new RuntimeException('Confirme que os destinatários autorizaram o envio.');
        if (!$dryRun && $user !== '' && $password === '') throw new RuntimeException('Informe a senha SMTP ou use o modo de teste.');

        $job = bin2hex(random_bytes(8));
        $jobDir = jobPath($jobsRoot, $job);
        if (!mkdir($jobDir, 0750, true) && !is_dir($jobDir)) throw new RuntimeException('Não foi possível criar o diretório do job.');
        $csvPath = $jobDir . '/recipients.csv';
        $total = 0;
        if (isset($_FILES['recipients_file']) && $_FILES['recipients_file']['error'] === UPLOAD_ERR_OK) {
            if ($_FILES['recipients_file']['size'] > 2 * 1024 * 1024) throw new RuntimeException('CSV maior que 2 MB.');
            if (!move_uploaded_file($_FILES['recipients_file']['tmp_name'], $csvPath)) throw new RuntimeException('Falha ao salvar o CSV.');
            $total = countRecipients($csvPath);
        } else {
            $total = createRecipientsCsv((string)($_POST['recipients'] ?? ''), $csvPath);
        }
        if ($total < 1) throw new RuntimeException('Nenhum destinatário válido encontrado. Use o cabeçalho email no CSV.');
        if ($total > 5000) throw new RuntimeException('Limite de 5000 destinatários por execução.');
        file_put_contents($jobDir . '/body.txt', $body, LOCK_EX);
        if (trim($html) !== '') file_put_contents($jobDir . '/body.html', $html, LOCK_EX);
        file_put_contents($jobDir . '/meta.json', json_encode(['total' => $total, 'dry_run' => $dryRun, 'created_at' => date(DATE_ATOM)]), LOCK_EX);

        $args = [
            __DIR__ . '/mass_mailer.py', '--csv', $csvPath,
            '--from', $from, '--from-name', $fromName,
            '--subject', $subject, '--body-file', $jobDir . '/body.txt',
            '--host', $host, '--port', (string)$port, '--mode', $mode,
            '--user', $user, '--workers', (string)$workers, '--rate', (string)$rate,
            '--batch-size', (string)$batch, '--retries', (string)$retries,
            '--results', $jobDir . '/results.csv', '--log', $jobDir . '/mailer.log',
            '--unsubscribe-base', 'https://example.com/mass-mailer/unsubscribe.php?email=',
        ];
        if (trim($html) !== '') $args = array_merge($args, ['--html-file', $jobDir . '/body.html']);
        if ($dryRun) $args = array_merge($args, ['--dry-run', '--dry-run-dir', $jobDir . '/dry-run']);
        $python = getenv('PYTHON_BINARY') ?: '/usr/bin/python3';
        $command = escapeshellarg($python) . ' ' . implode(' ', array_map('escapeshellarg', $args));
        $command .= '; printf "%s" $? > ' . escapeshellarg($jobDir . '/exit.code');
        $environment = array_merge(getenv(), ['SMTP_PASSWORD' => $password]);
        $process = proc_open(['/bin/sh', '-c', $command], [
            0 => ['pipe', 'r'], 1 => ['file', $jobDir . '/process.log', 'a'], 2 => ['file', $jobDir . '/process.log', 'a'],
        ], $pipes, __DIR__, $environment, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new RuntimeException('Falha ao iniciar o envio em background.');
        fclose($pipes[0]);
        jsonResponse(['ok' => true, 'job' => $job, 'total' => $total]);
    } catch (Throwable $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mass Email Sender • ARES CENTRAL</title>
<style>
:root{--bg:#05060a;--card:#10131d;--border:#2a2e42;--fg:#f2f4f8;--muted:#9aa3b8;--accent:#00ffcf;--accent2:#ff007f;--err:#ff4d6a;--ok:#00ffcf;--radius:14px;--mono:'JetBrains Mono','Fira Code',Consolas,monospace;--ui:'Segoe UI Variable','Segoe UI',system-ui,sans-serif}
*{box-sizing:border-box}body{margin:0;padding:30px 18px;background:radial-gradient(ellipse 80% 50% at 50% -20%,#1a2540 0%,transparent 60%),var(--bg);color:var(--fg);font:15px/1.5 var(--ui)}main{max-width:1200px;margin:auto}h1{margin:0 0 6px;font-size:clamp(26px,4vw,42px);color:var(--accent)}.subtitle{color:var(--muted);margin:0 0 22px}.panel{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:24px;margin-bottom:20px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}.field{display:flex;flex-direction:column;gap:6px}.wide{grid-column:1/-1}label{font:12px var(--mono);color:var(--muted);text-transform:uppercase;letter-spacing:.04em}input,select,textarea{width:100%;padding:11px 12px;background:var(--bg);border:1px solid var(--border);border-radius:9px;color:var(--fg);font:14px var(--ui)}textarea{min-height:130px;resize:vertical;font:13px/1.55 var(--mono)}input:focus,select:focus,textarea:focus{outline:none;border-color:var(--accent)}button{border:0;border-radius:10px;background:var(--accent);color:#020a0d;padding:13px 24px;font-weight:800;cursor:pointer;font-size:15px}button:disabled{opacity:.55;cursor:wait}.check{display:flex;gap:9px;align-items:center;margin-top:14px;color:var(--muted)}.check input{width:auto}.status{padding:12px;border:1px solid var(--border);border-radius:9px;background:var(--bg);margin-top:16px;font:13px var(--mono)}.status.ok{color:var(--ok)}.status.err{color:var(--err)}.progress{height:10px;background:var(--bg);border-radius:20px;overflow:hidden;margin:14px 0}.progress span{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--accent),var(--accent2));transition:width .25s}.stats{display:flex;gap:16px;flex-wrap:wrap;margin:12px 0;color:var(--muted);font:13px var(--mono)}pre{max-height:240px;overflow:auto;background:var(--bg);border:1px solid var(--border);border-radius:9px;padding:12px;font:12px/1.5 var(--mono);white-space:pre-wrap}.download{display:none;margin-top:12px;color:var(--accent)}.hint{font-size:12px;color:var(--muted);margin-top:6px}.back{display:inline-block;margin-bottom:18px;color:var(--accent);text-decoration:none}
</style>
</head>
<body>
<main>
<a class="back" href="/">← Voltar ao painel</a>
<h1>Mass Email Sender</h1>
<p class="subtitle">Envio em massa via SMTP com workers, limite de taxa, retries e modo de teste.</p>
<form id="mailForm" class="panel" enctype="multipart/form-data">
  <div class="grid">
    <div class="field"><label for="host">Servidor SMTP</label><input id="host" name="host" value="example.com" required></div>
    <div class="field"><label for="port">Porta</label><input id="port" name="port" type="number" value="587" min="1" max="65535" required></div>
    <div class="field"><label for="mode">Modo</label><select id="mode" name="mode"><option value="starttls">STARTTLS</option><option value="ssl">SSL</option><option value="plain">Sem TLS</option></select></div>
    <div class="field"><label for="user">Usuário SMTP</label><input id="user" name="user" value="mailer" autocomplete="off"></div>
    <div class="field"><label for="password">Senha SMTP</label><input id="password" name="password" type="password" autocomplete="new-password" placeholder="Não fica salva"></div>
    <div class="field"><label for="from">E-mail remetente</label><input id="from" name="from" type="email" value="mailer@example.com" required></div>
    <div class="field"><label for="from_name">Nome do remetente</label><input id="from_name" name="from_name" value="ARES CENTRAL"></div>
    <div class="field wide"><label for="subject">Assunto (use $name e $email)</label><input id="subject" name="subject" value="Mensagem da ARES CENTRAL" required></div>
    <div class="field"><label for="workers">Workers</label><input id="workers" name="workers" type="number" value="4" min="1" max="8"></div>
    <div class="field"><label for="rate">Mensagens/segundo</label><input id="rate" name="rate" type="number" value="5" min="0.2" max="20" step="0.1"></div>
    <div class="field"><label for="batch">Envios por conexão</label><input id="batch" name="batch" type="number" value="50" min="1" max="200"></div>
    <div class="field"><label for="retries">Tentativas por e-mail</label><input id="retries" name="retries" type="number" value="3" min="1" max="5"></div>
    <div class="field wide"><label for="body">Corpo em texto</label><textarea id="body" name="body" required>Olá $name,

Esta é uma mensagem enviada pela ARES CENTRAL.</textarea></div>
    <div class="field wide"><label for="html">Corpo HTML (opcional)</label><textarea id="html" name="html" placeholder="<p>Olá $name, esta é uma mensagem da ARES CENTRAL.</p>"></textarea></div>
    <div class="field wide"><label for="recipients">Destinatários (um por linha: email ou email,nome)</label><textarea id="recipients" name="recipients" placeholder="exemplo@dominio.com,Nome"></textarea><div class="hint">Ou envie um CSV com cabeçalho <b>email</b>. Máximo de 2 MB e 5000 destinatários.</div></div>
    <div class="field wide"><label for="recipients_file">Arquivo CSV (opcional)</label><input id="recipients_file" name="recipients_file" type="file" accept=".csv,text/csv,text/plain"></div>
  </div>
  <label class="check"><input type="checkbox" name="dry_run" value="1" checked> Modo de teste (gera arquivos .eml, não envia e-mails)</label>
  <label class="check"><input type="checkbox" name="consent" value="1"> Confirmo que os destinatários autorizaram este envio.</label>
  <div style="margin-top:18px"><button id="startBtn" type="submit">Iniciar envio</button></div>
</form>
<section class="panel">
  <div id="status" class="status">Aguardando início.</div>
  <div class="progress"><span id="progressBar"></span></div>
  <div class="stats"><span id="processed">Processados: 0</span><span id="sent">Enviados: 0</span><span id="failed">Falhas: 0</span><span id="dry">Testes: 0</span></div>
  <pre id="log" style="display:none"></pre>
  <a id="download" class="download" href="#">Baixar relatório CSV</a>
</section>
</main>
<script nonce="<?= e($csrfToken) ?>">
const form=document.getElementById('mailForm');
const startBtn=document.getElementById('startBtn');
const statusEl=document.getElementById('status');
const progressBar=document.getElementById('progressBar');
const logEl=document.getElementById('log');
const download=document.getElementById('download');
let pollTimer=null;
let jobId=null;
function stats(data){
  document.getElementById('processed').textContent=`Processados: ${data.processed||0}/${data.total||0}`;
  document.getElementById('sent').textContent=`Enviados: ${data.sent||0}`;
  document.getElementById('failed').textContent=`Falhas: ${data.failed||0}`;
  document.getElementById('dry').textContent=`Testes: ${data.dry_run||0}`;
  const total=Number(data.total||0);
  progressBar.style.width=total?`${Math.min(100,Math.round((data.processed||0)*100/total))}%`:'0%';
}
async function poll(){
  const res=await fetch(`${location.pathname}?poll=1&job=${encodeURIComponent(jobId)}`);
  const data=await res.json();
  stats(data);
  if(data.log && data.log.length){logEl.style.display='block';logEl.textContent=data.log.join('\n');logEl.scrollTop=logEl.scrollHeight;}
  if(data.status==='completed'){
    clearInterval(pollTimer);pollTimer=null;startBtn.disabled=false;
    statusEl.className=data.ok?'status ok':'status err';
    statusEl.textContent=data.ok?'Envio concluído com sucesso.':'Concluído com falhas. Veja o relatório.';
    download.style.display='inline-block';download.href=`${location.pathname}?download=results&job=${encodeURIComponent(jobId)}`;
  }else{
    statusEl.textContent=`Processando ${data.processed||0}/${data.total||0} destinatários...`;
  }
}
form.addEventListener('submit',async(ev)=>{
  ev.preventDefault();startBtn.disabled=true;statusEl.className='status';statusEl.textContent='Iniciando...';logEl.style.display='none';download.style.display='none';
  try{
    const body=new FormData(form);body.append('csrf_token',<?= json_encode($csrfToken) ?>);
    const res=await fetch(location.pathname,{method:'POST',body});
    const data=await res.json();
    if(!data.ok)throw new Error(data.error||'Falha ao iniciar.');
    jobId=data.job;statusEl.textContent='Processo iniciado. Aguardando resultados...';
    await poll();pollTimer=setInterval(poll,2000);
  }catch(err){startBtn.disabled=false;statusEl.className='status err';statusEl.textContent=err.message;}
});
</script>
</body>
</html>
