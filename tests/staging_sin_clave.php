<?php
declare(strict_types=1);

// Staging: guardar/probar/rotar/desconectar credenciales MP y MCP sin
// confirmación de clave de dueña, incluso con login normal (no acceso
// rápido). Fuera de staging la confirmación sigue obligatoria: eso lo
// cubre tests/integrations.php con LASHITA_ENV=test y clave equivocada.
// Uso: php tests/staging_sin_clave.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? 8797);
$base = "http://127.0.0.1:$port";
$dbFile = sys_get_temp_dir() . '/lashita-staging-sin-clave-' . getmypid() . '.sqlite';
@unlink($dbFile);
$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'staging',
    'LASHITA_SEED_PASSWORD' => 'clave-de-test-123',
    'LASHITA_INTEGRATION_ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
    'PATH' => getenv('PATH'),
];
foreach ($env as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
$run = function (string $cmd) use ($env, $root) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) { fwrite(STDERR, "$cmd falló:\n$out\n$err\n"); exit(1); }
};
$run(PHP_BINARY . ' bin/migrate.php');
$run(PHP_BINARY . ' bin/seed.php');
$run(PHP_BINARY . ' bin/seed_slice5.php');
$server = proc_open(PHP_BINARY . " -S 127.0.0.1:$port -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', '/tmp/lashita-staging-sin-clave-server.log', 'a'],
     2 => ['file', '/tmp/lashita-staging-sin-clave-server.log', 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($server, $dbFile) {
    proc_terminate($server); @unlink($dbFile);
});
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents($base . '/salud');
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/mp_mcp.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}
function http(string $method, string $url, ?array $data, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, (string)$body];
}
function csrf(string $html): string
{
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m);
    return $m[1] ?? '';
}
$jar = fn($n) => sys_get_temp_dir() . "/lashita-sin-clave-jar-$n-" . getmypid() . '.txt';
foreach (['duena', 'recepcion'] as $n) @unlink($jar($n));
$tid = (int)one("SELECT id FROM tenants WHERE slug = 'estudio-ejemplo'")['id'];

// Login NORMAL con correo/clave (no acceso rápido): el caso de Leonel.
[, $html] = http('GET', $base . '/login', null, $jar('duena'));
[$code] = http('POST', $base . '/login',
    ['_csrf' => csrf($html), 'email' => 'duena@estudio-ejemplo.test',
     'password' => 'clave-de-test-123'], $jar('duena'));
check('dueña ingresa con login normal', $code === 302, "dio $code");

[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
check('staging no muestra campo clave de dueña', !str_contains($html, 'name="owner_password"'));
check('staging rotula sin confirmación de clave',
    str_contains($html, 'Staging: sin confirmación de clave'));

// Guardar MP sin owner_password
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
[$code] = http('POST', $base . '/integraciones/mercadopago/credenciales', [
    '_csrf' => csrf($html), 'environment' => 'test',
    'public_key' => 'APP_USR-dummy-publica-1111',
    'access_token' => 'APP_USR-dummy-access-2222',
    'webhook_secret' => 'dummy-webhook-3333', 'intent' => 'save'], $jar('duena'));
$row = mp_connection($tid);
check('MP guarda sin clave de dueña en staging', $code === 302
    && !empty($row['access_token_enc']) && $row['access_token_last4'] === '2222');

// Rotar MP sin owner_password
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/credenciales', [
    '_csrf' => csrf($html), 'environment' => 'test', 'public_key' => '',
    'access_token' => 'APP_USR-dummy-rotado-4444', 'webhook_secret' => '',
    'intent' => 'rotate'], $jar('duena'));
check('MP rota sin clave de dueña en staging',
    mp_connection($tid)['access_token_last4'] === '4444');

// Guardar MCP sin owner_password (solo guardar: sin red)
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
[$code] = http('POST', $base . '/integraciones/mcp/credenciales', [
    '_csrf' => csrf($html), 'public_key' => 'APP_USR-dummy-mcp-5555',
    'access_token' => 'APP_USR-dummy-mcp-6666', 'client_secret' => 'dummy-secret-7777',
    'mp_user_id' => '166311971', 'application_id' => '5086601936936443',
    'intent' => 'save'], $jar('duena'));
$mcp = mp_mcp_connection($tid);
check('MCP guarda sin clave de dueña en staging', $code === 302
    && !empty($mcp['access_token_enc']) && $mcp['access_token_last4'] === '6666'
    && $mcp['client_secret_last4'] === '7777');

// Máscaras visibles, secretos no
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
check('máscaras visibles sin filtrar secretos',
    str_contains($html, '••••4444') && str_contains($html, '••••6666')
    && !str_contains($html, 'dummy-rotado') && !str_contains($html, 'dummy-mcp'));

// Desconectar ambos sin owner_password
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mercadopago/revocar', ['_csrf' => csrf($html)], $jar('duena'));
check('MP desconecta sin clave en staging', empty(mp_connection($tid)['access_token_enc']));
[, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
http('POST', $base . '/integraciones/mcp/desconectar', ['_csrf' => csrf($html)], $jar('duena'));
check('MCP desconecta sin clave en staging', empty(mp_mcp_connection($tid)['access_token_enc']));

// Roles: recepción sigue 403
[, $html] = http('GET', $base . '/login', null, $jar('recepcion'));
http('POST', $base . '/login',
    ['_csrf' => csrf($html), 'email' => 'recepcion@estudio-ejemplo.test',
     'password' => 'clave-de-test-123'], $jar('recepcion'));
[$code] = http('GET', $base . '/integraciones', null, $jar('recepcion'));
check('recepción 403 en staging', $code === 403, "dio $code");

echo "\n$pass OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
