<?php
declare(strict_types=1);

// Tests Servidor MCP de Mercado Pago en administración: guardado cifrado,
// máscara, roles 403, aislamiento por tenant y prueba con transporte fake
// inyectable (éxito lista tools, 401, timeout). Sin red real ni claves reales.
// Uso: php tests/mp_mcp.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? 8796);
$base = "http://127.0.0.1:$port";
$dbFile = sys_get_temp_dir() . '/lashita-mcp-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'test',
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
    [0 => ['pipe', 'r'], 1 => ['file', '/tmp/lashita-mcp-server.log', 'a'],
     2 => ['file', '/tmp/lashita-mcp-server.log', 'a']], $pipes, $root, $env);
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
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15]);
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
function login(string $base, string $email, string $jar): bool
{
    [, $html] = http('GET', $base . '/login', null, $jar);
    [$code] = http('POST', $base . '/login',
        ['_csrf' => csrf($html), 'email' => $email, 'password' => 'clave-de-test-123'], $jar);
    return $code === 302;
}
$jar = fn($n) => sys_get_temp_dir() . "/lashita-mcp-jar-$n-" . getmypid() . '.txt';
foreach (['duena', 'recepcion', 'julieta', 'otra'] as $n) @unlink($jar($n));

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$other = one("SELECT * FROM tenants WHERE slug != 'estudio-ejemplo' ORDER BY id LIMIT 1");
$otid = (int)$other['id'];
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");

echo "== Guardado cifrado y máscara ==\n";
check('desconectado por defecto', mp_mcp_connection($tid)['status'] === 'disconnected');
mp_mcp_save($tid, (int)$owner['id'], 'APP_USR-publica-de-prueba-1111',
    'APP_USR-token-de-prueba-2222', '166311971', '5086601936936443', false,
    'secreto-cliente-de-prueba-3333');
$row = mp_mcp_connection($tid);
check('claves guardadas cifradas, no en claro',
    !str_contains((string)$row['public_key_enc'], 'publica-de-prueba')
    && !str_contains((string)$row['access_token_enc'], 'token-de-prueba')
    && !str_contains((string)$row['client_secret_enc'], 'secreto-cliente')
    && integration_decrypt($row['access_token_enc']) === 'APP_USR-token-de-prueba-2222'
    && integration_decrypt($row['client_secret_enc']) === 'secreto-cliente-de-prueba-3333');
$pub = mp_mcp_public($row);
check('pantalla solo últimos 4', $pub['public_key_masked'] === '••••1111'
    && $pub['access_token_masked'] === '••••2222'
    && $pub['client_secret_masked'] === '••••3333'
    && !isset($pub['public_key_enc']) && !isset($pub['access_token_enc'])
    && !isset($pub['client_secret_enc']));
check('ids guardados', $row['mp_user_id'] === '166311971'
    && $row['application_id'] === '5086601936936443');
$audit = one("SELECT detail FROM audit_log WHERE tenant_id = ? AND action = 'mp_mcp_credentials_saved'", [$tid]);
check('auditoría sin valores', $audit && !str_contains((string)$audit['detail'], 'prueba-'));
try {
    mp_mcp_save($tid, (int)$owner['id'], '', '', 'no-numerico', '5086601936936443');
    check('User ID no numérico rechazado', false);
} catch (DomainException) { check('User ID no numérico rechazado', true); }
mp_mcp_save($tid, (int)$owner['id'], '', '', '166311971', '5086601936936443');
check('campo vacío conserva la clave guardada',
    integration_decrypt(mp_mcp_connection($tid)['access_token_enc']) === 'APP_USR-token-de-prueba-2222'
    && integration_decrypt(mp_mcp_connection($tid)['client_secret_enc']) === 'secreto-cliente-de-prueba-3333');

echo "== Prueba MCP con transporte fake ==\n";
$calls = [];
$fakeOk = function (array $payload, ?string $session, string $token) use (&$calls) {
    $calls[] = [$payload['method'], $session, $token === 'APP_USR-token-de-prueba-2222'];
    return match ($payload['method']) {
        'initialize' => ['status' => 200, 'session_id' => 'sesion-fake', 'error' => null,
            'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1,
                'result' => ['protocolVersion' => '2025-03-26']])],
        'notifications/initialized' => ['status' => 202, 'body' => '', 'session_id' => null, 'error' => null],
        'tools/list' => ['status' => 200, 'session_id' => null, 'error' => null,
            'body' => "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'id' => $payload['id'],
                'result' => ['tools' => [['name' => 'search_documentation'],
                                          ['name' => 'create_test_user']]]]) . "\n\n"],
        default => ['status' => 400, 'body' => '', 'session_id' => null, 'error' => null],
    };
};
$r = mp_mcp_test($tid, (int)$owner['id'], $fakeOk);
check('éxito: conectado y lista tools (SSE)', $r['ok']
    && $r['tools'] === ['search_documentation', 'create_test_user']
    && str_contains($r['detail'], '2 herramienta'));
check('orden initialize → initialized → tools/list con sesión y bearer',
    array_column($calls, 0) === ['initialize', 'notifications/initialized', 'tools/list']
    && $calls[1][1] === 'sesion-fake' && $calls[2][1] === 'sesion-fake'
    && $calls[0][2] === true);
check('estado y tools persistidos', mp_mcp_connection($tid)['status'] === 'connected'
    && (int)mp_mcp_connection($tid)['tools_count'] === 2);

$fake401 = fn(array $p, ?string $s, string $t) =>
    ['status' => 401, 'body' => '{"error":"unauthorized"}', 'session_id' => null, 'error' => null];
$r = mp_mcp_test($tid, (int)$owner['id'], $fake401);
check('401 = token rechazado, sin filtrar token', !$r['ok']
    && str_contains($r['detail'], 'token rechazado')
    && !str_contains($r['detail'], 'token-de-prueba')
    && mp_mcp_connection($tid)['status'] === 'error');

$fakeTimeout = fn(array $p, ?string $s, string $t) =>
    ['status' => 0, 'body' => '', 'session_id' => null, 'error' => 'timeout'];
$r = mp_mcp_test($tid, (int)$owner['id'], $fakeTimeout);
check('timeout claro', !$r['ok'] && str_contains($r['detail'], 'timeout'));

echo "== Aislamiento por tenant ==\n";
check('otro salón no ve credenciales ajenas',
    empty(mp_mcp_connection($otid)['access_token_enc'])
    && mp_mcp_connection($otid)['status'] === 'disconnected');
mp_mcp_disconnect($tid, (int)$owner['id']);
$row = mp_mcp_connection($tid);
check('desconectar borra claves y conserva ids', $row['status'] === 'disconnected'
    && empty($row['access_token_enc']) && empty($row['public_key_enc']) && empty($row['client_secret_enc'])
    && $row['mp_user_id'] === '166311971');

echo "== HTTP: roles y sección ==\n";
check('dueña ingresa', login($base, 'duena@estudio-ejemplo.test', $jar('duena')));
[$code, $html] = http('GET', $base . '/integraciones', null, $jar('duena'));
check('sección MCP visible con ids pre-cargados', $code === 200
    && str_contains($html, 'Servidor MCP de Mercado Pago')
    && str_contains($html, 'value="166311971"')
    && str_contains($html, 'value="5086601936936443"')
    && str_contains($html, 'Guardar y probar conexión MCP'));
check('recepción ingresa', login($base, 'recepcion@estudio-ejemplo.test', $jar('recepcion')));
check('empleada ingresa', login($base, 'julieta@estudio-ejemplo.test', $jar('julieta')));
foreach (['recepcion', 'julieta'] as $roleJar) {
    [$code] = http('GET', $base . '/integraciones', null, $jar($roleJar));
    check("$roleJar 403 en integraciones", $code === 403);
    [, $home] = http('GET', $base . '/', null, $jar($roleJar));
    [$code] = http('POST', $base . '/integraciones/mcp/credenciales',
        ['_csrf' => csrf($home), 'public_key' => 'x', 'access_token' => 'y',
         'mp_user_id' => '1', 'application_id' => '2'], $jar($roleJar));
    check("$roleJar 403 al guardar MCP", $code === 403);
    [$code] = http('POST', $base . '/integraciones/mcp/probar',
        ['_csrf' => csrf($home)], $jar($roleJar));
    check("$roleJar 403 al probar MCP", $code === 403);
}
check('dueña otro salón ingresa', login($base, 'duena@salon-otro.test', $jar('otra')));
[$code, $html] = http('GET', $base . '/integraciones', null, $jar('otra'));
check('otro salón ve su propia sección sin claves ajenas', $code === 200
    && str_contains($html, 'Servidor MCP de Mercado Pago')
    && !str_contains($html, '••••2222'));

echo "\n$pass OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
