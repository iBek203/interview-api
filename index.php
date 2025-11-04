<?php

session_start();
header('Content-Type: text/html; charset=utf-8');

$endpoint = 'https://test.icorp.uz/interview.php';

function base_url(): string {
  $protoHdr = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
  $scheme = $protoHdr ? $protoHdr : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
  $host   = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
  $path   = rtrim(strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), '/').'/';
  return "{$scheme}://{$host}{$path}";
}
function callback_url(string $run): string { return rtrim(base_url(), '/')."/?run={$run}"; }

function curl_opts(int $timeout=10): array {
  return [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => $timeout,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_USERAGENT      => 'InterviewDemo',
  ];
}
function http_post_json(string $url, array $payload, int $timeout=120): array {
  $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
  $ch = curl_init($url);
  curl_setopt_array($ch, curl_opts($timeout) + [
    CURLOPT_POST       => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json','Accept: application/json'],
    CURLOPT_POSTFIELDS => $body,
  ]);
  $resp = curl_exec($ch);
  $err  = curl_error($ch);
  $info = curl_getinfo($ch);
  $code = (int)($info['http_code'] ?? 0);
  curl_close($ch);
  return ['ok'=>($err==='' && $code>=200 && $code<300), 'code'=>$code, 'err'=>$err, 'raw'=>$resp, 'json'=>json_decode($resp,true), 'info'=>$info];
}
function http_get(string $url, int $timeout=20): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, curl_opts($timeout) + [
    CURLOPT_HTTPHEADER => ['Accept: application/json, text/plain;q=0.9, */*;q=0.8'],
  ]);
  $resp = curl_exec($ch);
  $err  = curl_error($ch);
  $info = curl_getinfo($ch);
  $code = (int)($info['http_code'] ?? 0);
  curl_close($ch);
  return ['ok'=>($err==='' && $code>=200 && $code<300), 'code'=>$code, 'err'=>$err, 'raw'=>$resp, 'json'=>json_decode($resp,true), 'info'=>$info];
}
function extract_code_part($data): ?string {
  if (is_array($data)) {
    foreach (['code_part','part2','part','code','data','result','message'] as $k)
      if (!empty($data[$k]) && is_string($data[$k])) return trim($data[$k]);
    foreach ($data as $v) if (is_string($v) && $v!=='') return trim($v);
  }
  if (is_string($data) && $data!=='') return trim($data);
  return null;
}

function st_dir(): string {
  $d = sys_get_temp_dir().DIRECTORY_SEPARATOR.'interview_demo';
  if (!is_dir($d)) @mkdir($d,0777,true);
  return $d;
}
function st_path(string $run, string $which): string { return st_dir().DIRECTORY_SEPARATOR."$run.$which.txt"; }
function st_put(string $run, string $which, string $val): void { file_put_contents(st_path($run,$which), $val, LOCK_EX); }
function st_get(string $run, string $which): ?string {
  $p = st_path($run,$which);
  return is_file($p) ? trim((string)file_get_contents($p)) : null;
}

function log_write(string $run, string $line): void {
  $path = st_dir().DIRECTORY_SEPARATOR."$run.worker.log";
  $tries = 10; // ~300ms всего
  $line = rtrim($line, "\r\n")."\n";
  for ($i = 0; $i < $tries; $i++) {
    $fp = @fopen($path, 'ab');
    if ($fp) {
      if (@flock($fp, LOCK_EX)) {
        @fwrite($fp, $line);
        @fflush($fp);
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return;
      }
      @fclose($fp);
    }
    usleep(30000); // 30ms и повторим
  }
}

if (PHP_SAPI === 'cli') {
  $args = [];
  foreach ($argv as $a) {
    if (str_contains($a,'=')) {
      [$k,$v] = explode('=',$a,2); $args[$k]=$v;
    }
  }
  $run = $args['run'] ?? null;
  if (!empty($args['worker']) && $run) {
    $log = st_dir().DIRECTORY_SEPARATOR."$run.worker.log";
    log_write($run, "[worker] start run=$run\n");

    $cb  = st_get($run, 'cb') ?? callback_url($run);
    $msgForPost = st_get($run,'msg') ?? 'Test msg';
    log_write($run, "[worker] posting to API; cb=$cb; msg=$msgForPost\n");

    $resp = http_post_json($GLOBALS['endpoint'], ['msg'=>$msgForPost, 'url'=>$cb], 150);
    log_write($run, "[worker] http_post_json ok={$resp['ok']} code={$resp['code']} err={$resp['err']}\n");

    if ($resp['ok']) {
      $first = extract_code_part($resp['json'] ?? $resp['raw']);
      log_write($run, "[worker] first=".var_export($first,true)."\n");
      if ($first) st_put($run,'first',$first);
    } else {
      st_put($run,'first', "[POST ERROR {$resp['code']}] ".$resp['err']);
    }
    exit(0);
  }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['set_msg'])) {
  $run = $_GET['run'] ?? $_POST['run'] ?? null;
  $raw = file_get_contents('php://input') ?: '';
  $ct  = $_SERVER['CONTENT_TYPE'] ?? '';
  $payload = (stripos($ct,'application/json')!==false) ? json_decode($raw,true) : $raw;
  $second = extract_code_part($payload) ?? $raw;
  if ($run) st_put($run,'second',(string)$second);
  header('Content-Type: application/json');
  echo json_encode(['status'=>'ok','received'=>$second,'run'=>$run], JSON_UNESCAPED_UNICODE);
  exit;
}

function is_exec_enabled(): bool {
  $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
  return function_exists('exec') && !in_array('exec', $disabled, true);
}

function spawn_worker(string $run): void {
  $php    = PHP_BINARY;
  $script = __FILE__;
  $log    = st_dir().DIRECTORY_SEPARATOR."$run.worker.log";

  if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
    $cmdWin = "\"$php\" \"$script\" worker=1 run=\"$run\" >> \"$log\" 2>&1";
    @pclose(@popen("start \"\" /B $cmdWin", "r"));
    log_write($run, "[spawn] windows popen started");
    return;
  }

  $cmd = sprintf(
    '%s %s worker=1 run=%s >> %s 2>&1 & echo $!',
    escapeshellarg($php),
    escapeshellarg($script),
    escapeshellarg($run),
    escapeshellarg($log)
  );

  $pid = exec('/bin/sh -c '.escapeshellarg($cmd));
  log_write($run, "[spawn] cmd=$cmd pid=$pid\n");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['set_msg'])) {
  $_SESSION['msg'] = trim((string)($_POST['msg'] ?? ''));
  $run = bin2hex(random_bytes(8));
  $_SESSION['run'] = $run;

  $cb = callback_url($run);
  st_put($run,'cb', $cb);
  st_put($run, 'msg', $_SESSION['msg'] ?: 'Test msg');
  spawn_worker($run);
  session_write_close(); 
  header('Location: ?');
  exit;
}

if (isset($_GET['reset'])) {
  if (!empty($_SESSION['run'])) {
    $r = $_SESSION['run']; @unlink(st_path($r,'first')); @unlink(st_path($r,'second')); @unlink(st_path($r,'message')); @unlink(st_path($r,'msg'));
  }
  $_SESSION = [];
  @unlink(st_path($r,'cb'));
  @unlink(st_dir().DIRECTORY_SEPARATOR."$r.worker.log");

  header('Location: ?'); exit;
}

$run = $_SESSION['run'] ?? null;
$msg = $_SESSION['msg'] ?? 'Test msg';

$worker_log_path = $run ? (st_dir().DIRECTORY_SEPARATOR."$run.worker.log") : null;
$worker_log_tail = (is_string($worker_log_path) && is_file($worker_log_path))
? trim(implode("\n", array_slice(file($worker_log_path, FILE_IGNORE_NEW_LINES) ?: [], -200)))
: null;
$first = $run ? st_get($run,'first') : null;
$second = $run ? st_get($run,'second') : null;
$joined = ($first && $second) ? ($first.$second) : null;
$final_message = $run ? st_get($run,'message') : null;

$waiting = $run && !$final_message;

if ($run && $joined && !$final_message) {
  $resp = http_get($endpoint.'?code='.urlencode($joined), 30);
  if ($resp['ok']) {
    $final_message = extract_code_part($resp['json'] ?? $resp['raw']) ?? $resp['raw'];
  } else {
    $final_message = "[GET ERROR {$resp['code']}] ".$resp['err'];
  }
  st_put($run,'message',$final_message);
  $waiting = false;
}

$cb_saved = $run ? st_get($run, 'cb') : null;
$cb_url = $cb_saved ?: ($run ? callback_url($run) : callback_url('XXXXXXXX'));

$meta_refresh = $waiting ? '<meta http-equiv="refresh" content="2"/>' : '';
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"/>
<title>Interview API</title>
<meta name="viewport" content="width=device-width, initial-scale=1"/>
<?= $meta_refresh ?>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;margin:24px;line-height:1.5}
.card{border:1px solid #ddd;border-radius:8px;padding:16px;margin-bottom:16px}
code,pre{background:#f6f8fa;padding:2px 6px;border-radius:6px;word-break:break-word;white-space:pre-wrap}
.kv{font-family:ui-monospace,Consolas,monospace}
input[type="text"]{width:100%;max-width:560px;padding:8px 10px;border:1px solid #ccc;border-radius:6px}
</style>
</head>
<body>
<h1>Interview API</h1>

<div class="card">
  <h3>Сообщение для отправки (msg)</h3>
  <form action="?" method="post" style="margin:0">
    <input type="hidden" name="set_msg" value="1"/>
    <p style="margin:0 0 8px">
      <input type="text" name="msg" placeholder="Введите текст, который уйдёт в поле msg" value="<?= htmlspecialchars($msg) ?>"/>
    </p>
    <div class="actions">
      <button type="submit">Отправить</button>
    </div>
  </form>
</div>

<div class="card">
  <h3>Состояние (run: <?= htmlspecialchars($run ?? '—') ?>)</h3>
  <p><b>Callback URL:</b> <code><?= htmlspecialchars($cb_url) ?></code></p>
  <p><b>Первая часть:</b> <span class="kv"><?= htmlspecialchars($first ?? '—') ?></span></p>
  <p><b>Вторая часть:</b> <span class="kv"><?= htmlspecialchars($second ?? '—') ?></span></p>
  <p><b>Объединённый ключ:</b> <span class="kv"><?= htmlspecialchars($joined ?? '—') ?></span></p>
  <?php if ($waiting): ?>
    <p>⏳ Ждём части кода и ответ от API… страница обновляется автоматически.</p>
  <?php endif; ?>
  <?php if ($worker_log_tail): ?>
<div class="card">
  <h3>Лог воркера</h3>
  <pre class="kv"><?= htmlspecialchars($worker_log_tail) ?></pre>
</div>
<?php endif; ?>
</div>

<?php if ($final_message): ?>
<div class="card">
  <h3>Финальное сообщение</h3>
  <p class="kv"><?= nl2br(htmlspecialchars($final_message)) ?></p>
</div>
<?php endif; ?>

<footer style="margin-top:24px;color:#666">
  <small>Single-file, async worker via CLI. В авто-режиме страница перезагружается каждые 2 сек. до получения ответа.</small>
</footer>
</body>
</html>