<?php
declare(strict_types=1);

// Tests rebanada 4: API Panel Gestor firmada (firma mala, replay, idempotencia,
// alta duplicada, suspensión/reactivación/archivo, sin datos sensibles),
// backup con checksum y restauración aislada con conteos, jobs con lock.
// Uso: php tests/panel_backup.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? 8794);
$base = "http://127.0.0.1:$port";
$tmp = sys_get_temp_dir() . '/lashita-slice4-' . getmypid();
@mkdir($tmp, 0700, true);
$dbFile = $tmp . '/test.sqlite';
$secret = 'secreto-de-test-panel-123';

$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'staging',
    'LASHITA_SEED_PASSWORD' => 'clave-de-test-123',
    'LASHITA_PANEL_HMAC_SECRET' => $secret,
    'LASHITA_BACKUP_DIR' => $tmp . '/backups',
    'PATH' => getenv('PATH'),
];
$run = function (string $cmd, ?array $extraEnv = null) use ($env, $root) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        $root, array_merge($env, $extraEnv ?? []));
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    return [$code, (string)$out, (string)$err];
};
[$c, , $e] = $run(PHP_BINARY . ' bin/seed.php');
if ($c !== 0) { fwrite(STDERR, "seed falló: $e\n"); exit(1); }

$server = proc_open(PHP_BINARY . " -S 127.0.0.1:$port -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'],
     2 => ['file', $tmp . '/server.log', 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($server) { proc_terminate($server); });
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents($base . '/salud');
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}

require $root . '/integrations/panel-gestor/LashitaPanelClient.php';
$client = new LashitaPanelClient($base, $secret);

function raw_signed(string $base, string $secret, string $method, string $path,
                    string $body, ?string $nonce = null, ?int $ts = null,
                    ?string $idem = null, bool $badSig = false): array
{
    $ts = (string)($ts ?? time());
    $nonce = $nonce ?? bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', "$ts.$nonce.$method.$path.$body", $badSig ? 'otro-secreto' : $secret);
    $headers = ['Content-Type: application/json', "X-Lashita-Timestamp: $ts",
        "X-Lashita-Nonce: $nonce", "X-Lashita-Signature: $sig"];
    if ($idem) $headers[] = "X-Lashita-Idempotency-Key: $idem";
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 15]);
    if ($method !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode((string)$raw, true) ?: []];
}

function http_plain(string $method, string $url, ?array $data, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    return [$code, (string)$body, $loc];
}
function csrf_of(string $html): string
{
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m);
    return $m[1] ?? '';
}

echo "== API Panel Gestor: firma y replay ==\n";
[$code, $res] = $client->health();
check('health firmado ok con versión', $code === 200 && ($res['ok'] ?? false) && !empty($res['version']));
[$code, $res] = raw_signed($base, $secret, 'GET', '/api/panel/health', '', null, null, null, true);
check('firma mala rechazada 401', $code === 401 && ($res['error'] ?? '') === 'bad_signature');
[$code, $res] = raw_signed($base, $secret, 'GET', '/api/panel/health', '', null, time() - 3600);
check('timestamp viejo rechazado 401', $code === 401 && ($res['error'] ?? '') === 'stale_timestamp');
$nonce = bin2hex(random_bytes(16));
[$c1] = raw_signed($base, $secret, 'GET', '/api/panel/health', '', $nonce);
[$c2, $res2] = raw_signed($base, $secret, 'GET', '/api/panel/health', '', $nonce);
check('replay de nonce rechazado 409', $c1 === 200 && $c2 === 409 && ($res2['error'] ?? '') === 'replay');

echo "== Alta, idempotencia y duplicados ==\n";
[$code, $res] = $client->createTenant('alta-test-1', 'cliente-test-1', 'salon-panel-test',
    'Salón Panel Test', 'belleza-mensual', 'Dueña Test', 'duena@panel-test.test');
check('alta crea salón activo con clave temporal una vez',
    $code === 201 && ($res['tenant']['status'] ?? '') === 'active'
    && !empty($res['owner_temp_password']));
$tempPass = $res['owner_temp_password'] ?? '';
[$code2, $res2] = $client->createTenant('alta-test-1', 'cliente-test-1', 'salon-panel-test',
    'Salón Panel Test', 'belleza-mensual', 'Dueña Test', 'duena@panel-test.test');
check('reintento idempotente no duplica ni repite clave',
    $code2 === 201 && ($res2['idempotent_replay'] ?? false)
    && empty($res2['owner_temp_password']));
[$code3, $res3] = $client->createTenant('alta-test-otra', 'cliente-test-1', 'otro-slug',
    'Otro', null, 'Otra', 'otra@panel-test.test');
check('alta duplicada por external_id 409', $code3 === 409 && ($res3['error'] ?? '') === 'tenant_exists');
[$code4, $res4] = $client->createTenant('alta-test-1', 'cliente-distinto', 'salon-panel-test',
    'Distinto', null, 'X', 'x@panel-test.test');
check('misma clave idempotente con otro cuerpo 409',
    $code4 === 409 && ($res4['error'] ?? '') === 'idempotency_conflict');
[$code5, $res5] = $client->getTenant('cliente-test-1');
$flat = json_encode($res5);
check('estado/uso agregado sin datos sensibles',
    $code5 === 200 && isset($res5['usage']['clients_count'])
    && !str_contains($flat, 'allergy') && !str_contains($flat, '5555')
    && !str_contains($flat, 'password'));

echo "== Suspensión bloquea y reactivación recupera ==\n";
$jar = $tmp . '/jar.txt';
[, $html] = http_plain('GET', $base . '/login', null, $jar);
[$lc, , $loc] = http_plain('POST', $base . '/login',
    ['_csrf' => csrf_of($html), 'email' => 'duena@panel-test.test', 'password' => $tempPass], $jar);
check('dueña nueva ingresa y debe cambiar clave', $lc === 302 && str_contains($loc, '/cambiar-clave'));
[, $html] = http_plain('GET', $base . '/cambiar-clave', null, $jar);
http_plain('POST', $base . '/cambiar-clave',
    ['_csrf' => csrf_of($html), 'password' => 'clave-propia-123', 'password2' => 'clave-propia-123'], $jar);
[$hc, $home] = http_plain('GET', $base . '/', null, $jar);
check('dueña entra al panel del salón nuevo', $hc === 200);
[$bc] = http_plain('GET', $base . '/r/salon-panel-test', null, $tmp . '/jar2.txt');
check('reserva pública activa', $bc === 200);

[$code, $res] = $client->suspend('suspension-test-1', 'cliente-test-1', 'Falta de pago (test)');
check('suspensión ok', $code === 200 && ($res['tenant']['status'] ?? '') === 'suspended');
[$hc2, , $loc2] = http_plain('GET', $base . '/', null, $jar);
check('suspendido corta la sesión viva', $hc2 === 302 && str_contains($loc2, '/login'));
[, $html] = http_plain('GET', $base . '/login', null, $jar);
[, $loginHtml] = http_plain('POST', $base . '/login',
    ['_csrf' => csrf_of($html), 'email' => 'duena@panel-test.test', 'password' => 'clave-propia-123'], $jar);
check('login suspendido con mensaje claro', str_contains($loginHtml, 'suspendido por falta de pago'));
[$bc2, $bookHtml] = http_plain('GET', $base . '/r/salon-panel-test', null, $tmp . '/jar2.txt');
check('reserva pública pausada 503', $bc2 === 503 && str_contains($bookHtml, 'pausadas'));

[$code, $res] = $client->reactivate('reactivacion-test-1', 'cliente-test-1');
check('reactivación ok', $code === 200 && ($res['tenant']['status'] ?? '') === 'active');
[, $html] = http_plain('GET', $base . '/login', null, $jar);
[$lc2, , $loc3] = http_plain('POST', $base . '/login',
    ['_csrf' => csrf_of($html), 'email' => 'duena@panel-test.test', 'password' => 'clave-propia-123'], $jar);
check('reactivado recupera acceso y datos', $lc2 === 302 && str_ends_with($loc3, '/'));
[$bc3] = http_plain('GET', $base . '/r/salon-panel-test', null, $tmp . '/jar2.txt');
check('reserva pública vuelve', $bc3 === 200);

echo "== Archivo: solo lectura dueña ==\n";
[$code, $res] = $client->archive('archivo-test-1', 'cliente-test-1', 'Baja del servicio (test)');
check('archivo ok', $code === 200 && ($res['tenant']['status'] ?? '') === 'archived');
[$hc3] = http_plain('GET', $base . '/', null, $jar);
check('dueña archivada entra en solo lectura', $hc3 === 200);
[, $homeHtml] = http_plain('GET', $base . '/', null, $jar);
[$pc, $postHtml] = http_plain('POST', $base . '/configuracion',
    ['_csrf' => csrf_of($homeHtml)], $jar);
check('archivado bloquea escrituras 403', $pc === 403 && str_contains($postHtml, 'solo lectura'));
[$ec, $csv] = http_plain('GET', $base . '/exportar-clientas', null, $jar);
check('archivado permite exportar a la dueña', $ec === 200 && str_contains($csv, 'nombre'));
$client->reactivate('reactivacion-test-2', 'cliente-test-1');

echo "== Jobs con lock ==\n";
[$jc, $jout, $jerr] = $run(PHP_BINARY . ' bin/jobs.php');
$jobs = json_decode($jout, true) ?: [];
check('jobs corre y registra', $jc === 0 && ($jobs['ok'] ?? false), $jerr);
[$jc2, $jout2] = $run(PHP_BINARY . ' bin/jobs.php');
check('jobs segunda corrida sin duplicar recordatorios',
    $jc2 === 0 && ((json_decode($jout2, true)['reminders_created'] ?? -1) === 0));

echo "== Backup y restauración aislada ==\n";
[$bc4, $bout, $berr] = $run(PHP_BINARY . ' bin/backup.php');
$backup = json_decode($bout, true) ?: [];
check('backup creado', $bc4 === 0 && !empty($backup['package']), $berr);
$pkg = $backup['package'] ?? '';
$manifest = json_decode((string)@file_get_contents($pkg . '/manifest.json'), true) ?: [];
check('manifest sin secretos y con checksums',
    ($manifest['secrets_included'] ?? true) === false && count($manifest['files'] ?? []) === 2
    && !str_contains(json_encode($manifest), $secret));
$perms = substr(sprintf('%o', fileperms($pkg . '/manifest.json')), -3);
check('permisos 600 en el paquete', $perms === '600', $perms);

$targetDb = $tmp . '/restaurado.sqlite';
$targetDir = $tmp . '/restaurado';
$started = microtime(true);
[$rc, $rout, $rerr] = $run(PHP_BINARY . ' bin/restore.php --from=' . escapeshellarg($pkg)
    . ' --target-dsn=' . escapeshellarg('sqlite:' . $targetDb)
    . ' --target-dir=' . escapeshellarg($targetDir));
$restore = json_decode($rout, true) ?: [];
check('restauración aislada con conteos y hashes iguales',
    $rc === 0 && ($restore['ok'] ?? false) && ($restore['mismatch'] ?? ['x']) === [], $rerr . $rout);
check('restauración trae código y fotos',
    is_file($targetDir . '/public/index.php') && is_dir($targetDir . '/storage/client-photos'));

// Instancia restaurada: salud + login + reserva.
$port2 = $port + 17;
$env2 = array_merge($env, ['LASHITA_DB_DSN' => 'sqlite:' . $targetDb]);
$server2 = proc_open(PHP_BINARY . " -S 127.0.0.1:$port2 -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server2.log', 'a'],
     2 => ['file', $tmp . '/server2.log', 'a']], $pipes2, $targetDir, $env2);
$okHealth = false;
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents("http://127.0.0.1:$port2/salud");
    if ($r && str_contains($r, '"ok":true')) { $okHealth = true; break; }
    usleep(100000);
}
$jarR = $tmp . '/jar-restaurado.txt';
[, $html] = http_plain('GET', "http://127.0.0.1:$port2/login", null, $jarR);
[$lc3, , $loc4] = http_plain('POST', "http://127.0.0.1:$port2/login",
    ['_csrf' => csrf_of($html), 'email' => 'duena@estudio-ejemplo.test',
     'password' => 'clave-de-test-123'], $jarR);
[$rc2] = http_plain('GET', "http://127.0.0.1:$port2/r/estudio-ejemplo", null, $tmp . '/jar3.txt');
proc_terminate($server2);
check('instancia restaurada: salud, login y reserva',
    $okHealth && $lc3 === 302 && $rc2 === 200);
printf("  tiempo backup+restore+verificación: %.2f s\n", microtime(true) - $started);

// Checksum: paquete adulterado se rechaza.
$manifestFile = $pkg . '/manifest.json';
$orig = file_get_contents($manifestFile);
$tampered = json_decode($orig, true);
$firstFile = array_key_first($tampered['files']);
file_put_contents($pkg . '/' . $firstFile, 'x', FILE_APPEND);
[$tc, , $terr] = $run(PHP_BINARY . ' bin/restore.php --from=' . escapeshellarg($pkg)
    . ' --target-dsn=' . escapeshellarg('sqlite:' . $tmp . '/otro.sqlite')
    . ' --target-dir=' . escapeshellarg($tmp . '/otro'));
check('checksum adulterado rechazado', $tc !== 0 && str_contains($terr, 'Checksum'));

// Deshacer la adulteración para probar el destino vivo con paquete íntegro.
$f = $pkg . '/' . $firstFile;
file_put_contents($f, substr((string)file_get_contents($f), 0, -1));
// Destino vivo rechazado.
[$vc, , $verr] = $run(PHP_BINARY . ' bin/restore.php --from=' . escapeshellarg($pkg)
    . ' --target-dsn=' . escapeshellarg('sqlite:' . $dbFile)
    . ' --target-dir=' . escapeshellarg($tmp . '/vivo'));
check('restaurar sobre la base viva rechazado', $vc !== 0 && str_contains($verr, 'base viva'));

echo "\nPanel+backup: $pass OK, $fail FAIL\n";
exit($fail === 0 ? 0 : 1);
