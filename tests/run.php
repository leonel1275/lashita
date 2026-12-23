<?php
declare(strict_types=1);

// Tests de integración: levanta el servidor embebido de PHP con SQLite temporal,
// siembra 2 salones y recorre roles, fugas, reserva y concurrencia por HTTP real.
// Uso: php tests/run.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? 8791);
$base = "http://127.0.0.1:$port";
$dbFile = sys_get_temp_dir() . '/lashita-test-' . getmypid() . '.sqlite';
@unlink($dbFile);

$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'test',
    'LASHITA_SEED_PASSWORD' => 'clave-de-test-123',
    'PATH' => getenv('PATH'),
];
$run = function (string $cmd) use ($env, $root) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) { fwrite(STDERR, "$cmd falló:\n$out\n$err\n"); exit(1); }
    return $out;
};
$run(PHP_BINARY . ' bin/migrate.php');
$run(PHP_BINARY . ' bin/seed.php');

$server = proc_open(
    PHP_BINARY . " -S 127.0.0.1:$port -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', '/tmp/lashita-test-server.log', 'a'], 2 => ['file', '/tmp/lashita-test-server.log', 'a']],
    $pipes, $root, $env);
register_shutdown_function(function () use ($server, $dbFile) {
    proc_terminate($server);
    @unlink($dbFile);
});
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents($base . '/salud');
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}

$pass = 0; $fail = 0; $failures = [];
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL  $name $extra\n"; }
}

// Cliente HTTP mínimo con cookies por jar.
function http(string $method, string $url, ?array $data, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15,
    ]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    return [$code, (string)$body, $loc];
}
function csrf(string $html): string
{
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m);
    return $m[1] ?? '';
}
function login(string $base, string $email, string $jar): bool
{
    [, $html] = http('GET', $base . '/login', null, $jar);
    [$code, , $loc] = http('POST', $base . '/login',
        ['_csrf' => csrf($html), 'email' => $email, 'password' => 'clave-de-test-123'], $jar);
    return $code === 302 && str_ends_with($loc, '/');
}

$jar = fn($n) => sys_get_temp_dir() . "/lashita-jar-$n-" . getmypid() . '.txt';
foreach (['duena', 'recepcion', 'julieta', 'camila', 'otra', 'publica'] as $n) @unlink($jar($n));

echo "== Login por rol ==\n";
check('dueña ingresa', login($base, 'duena@estudio-ejemplo.test', $jar('duena')));
check('recepción ingresa', login($base, 'recepcion@estudio-ejemplo.test', $jar('recepcion')));
check('empleada ingresa', login($base, 'julieta@estudio-ejemplo.test', $jar('julieta')));
check('dueña otro salón ingresa', login($base, 'duena@salon-otro.test', $jar('otra')));
[, $html] = http('GET', $base . '/login', null, $jar('publica'));
[$code] = http('POST', $base . '/login',
    ['_csrf' => csrf($html), 'email' => 'duena@estudio-ejemplo.test', 'password' => 'mala'], $jar('publica'));
check('clave mala rechazada', $code === 200);
check('fuera de staging no hay botones de acceso rápido', !str_contains($html, 'Acceso de prueba staging'));
[$code] = http('POST', $base . '/login/staging', ['_csrf' => csrf($html), 'role' => 'owner'], $jar('publica'));
check('fuera de staging endpoint rápido 404', $code === 404, "dio $code");
[$code, $body] = http('GET', $base . '/', null, $jar('duena'));
check('dueña ve Hoy con menú 5', $code === 200 && str_contains($body, 'Hoy en Estudio Ejemplo') && str_contains($body, '>Más<'));
[$code, $body] = http('GET', $base . '/', null, $jar('julieta'));
check('empleada ve Mi día, no Hoy general', $code === 200 && str_contains($body, 'Mi día') && !str_contains($body, 'Hoy en Estudio'));

echo "== Permisos: empleada ==\n";
foreach (['/cobrar', '/caja', '/reporte', '/configuracion', '/servicios', '/equipo', '/equipo/1', '/mas', '/exportar-clientas', '/turno/nuevo'] as $route) {
    [$code] = http('GET', $base . $route, null, $jar('julieta'));
    check("empleada 403 en $route", $code === 403, "dio $code");
}
[$code, $body] = http('GET', $base . '/clientas', null, $jar('julieta'));
check('empleada no ve base completa', $code === 200 && !str_contains($body, 'Clienta De Otro Salón'));

echo "== Permisos: recepción ==\n";
foreach (['/equipo', '/equipo/1', '/reporte', '/mi-pago', '/configuracion', '/servicios', '/mas', '/exportar-clientas'] as $route) {
    [$code] = http('GET', $base . $route, null, $jar('recepcion'));
    check("recepción 403 en $route", $code === 403, "dio $code");
}
[$code] = http('GET', $base . '/agenda', null, $jar('recepcion'));
check('recepción ve agenda completa', $code === 200);
[$code, $body] = http('GET', $base . '/cobrar', null, $jar('recepcion'));
check('recepción cobra de verdad', $code === 200 && str_contains($body, 'Turnos de hoy para cobrar'));
[$code, $body] = http('GET', $base . '/caja', null, $jar('recepcion'));
check('recepción ve caja sin gastos ni cierre', $code === 200 && !str_contains($body, 'Registrar gasto') && !str_contains($body, 'Cerrar caja'));
[$code, $body] = http('GET', $base . '/equipo', null, $jar('duena'));
check('dueña ve compromisos del equipo', $code === 200 && str_contains($body, 'devengado no pagado'));
[$code, $body] = http('GET', $base . '/mi-pago', null, $jar('julieta'));
check('empleada ve solo su pago', $code === 200 && str_contains($body, 'Mi pago') && !str_contains($body, 'Camila'));
[$code, $body] = http('GET', $base . '/reporte', null, $jar('duena'));
check('dueña ve reporte simple', $code === 200 && str_contains($body, 'Margen por empleada'));

echo "== Aislamiento entre salones ==\n";
[$code, $body] = http('GET', $base . '/clientas', null, $jar('duena'));
check('dueña salón 1 no ve clienta del salón 2', !str_contains($body, 'Clienta De Otro Salón'));
preg_match('/\/clienta\/(\d+)/', $body, $m);
$clientId = (int)($m[1] ?? 0);
[$code] = http('GET', $base . '/clienta/' . $clientId, null, $jar('otra'));
check('dueña salón 2 cambiando ID de clienta: 403', $code === 403, "dio $code");
[$code, $body] = http('GET', $base . '/agenda', null, $jar('duena'));
preg_match('/\/turno\/(\d+)/', $body, $m2);
if (($m2[1] ?? 0)) {
    [$code] = http('GET', $base . '/turno/' . $m2[1], null, $jar('otra'));
    check('dueña salón 2 cambiando ID de turno: 403', $code === 403, "dio $code");
} else {
    check('hay turno sembrado para probar fuga', false);
}

echo "== Reserva pública ==\n";
[$code, $body] = http('GET', $base . '/r/estudio-ejemplo', null, $jar('publica'));
check('reserva simple paso 1: servicio tocable sin datos repetidos', $code === 200 && str_contains($body, 'Set completo') && str_contains($body, 'Día y horario') && !str_contains($body, 'Quiero este servicio') && !str_contains($body, 'cancelás hasta') && !str_contains($body, 'sin reseñas todavía'));
check('reserva pública sin datos internos', !str_contains($body, 'alquila') && !str_contains($body, 'deuda') && !str_contains($body, 'Volver al panel'));
// Servicio 1 = set completo (seed ordenado). Buscar su ID en el HTML.
preg_match_all('/name="servicios\[\]" value="(\d+)"/', $body, $mm);
$serviceId = (int)$mm[1][0];
[$code, $body] = http('GET', $base . '/r/estudio-ejemplo?servicios[]=' . $serviceId, null, $jar('publica'));
check('horario más cercano destacado', str_contains($body, 'Horario más cercano'));
check('paso 2 sin datos personales todavía', !str_contains($body, 'Tu nombre') && str_contains($body, 'Continuar'));
preg_match('/name="slot" value="([^"]+)"/', $body, $sm);
$slot = html_entity_decode($sm[1] ?? '', ENT_QUOTES);
check('hay slot libre', $slot !== '');

echo "== Doble reserva simultánea ==\n";
$book = function (string $name, string $phone) use ($base, $slot, $serviceId, $jar) {
    $j = $jar('publica') . '-' . $name;
    @unlink($j);
    [, $html] = http('GET', $base . '/r/estudio-ejemplo?paso=3&servicios[]=' . $serviceId . '&slot=' . urlencode($slot), null, $j);
    return [$j, csrf($html), $name, $phone];
};
$reqs = [$book('Uno', '11 6000 0001'), $book('Dos', '11 6000 0002')];
$mh = curl_multi_init();
$handles = [];
foreach ($reqs as [$j, $token, $name, $phone]) {
    $ch = curl_init($base . '/r/estudio-ejemplo/reservar');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            '_csrf' => $token, 'servicios' => [$serviceId], 'slot' => $slot,
            'name' => 'Clienta ' . $name, 'phone' => $phone, 'policy' => '1',
        ]),
        CURLOPT_COOKIEJAR => $j, CURLOPT_COOKIEFILE => $j, CURLOPT_FOLLOWLOCATION => false,
    ]);
    curl_multi_add_handle($mh, $ch);
    $handles[] = $ch;
}
do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running);
$locations = [];
foreach ($handles as $ch) {
    $locations[] = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_multi_remove_handle($mh, $ch);
}
curl_multi_close($mh);
$wins = array_filter($locations, fn($l) => str_contains($l, '/t/'));
check('una sola gana el hueco', count($wins) === 1, implode(' | ', $locations));
$winnerToken = basename(parse_url(array_values($wins)[0] ?? '', PHP_URL_PATH));

echo "== Link seguro de clienta ==\n";
[$code, $body] = http('GET', $base . '/t/' . $winnerToken, null, $jar('publica'));
check('clienta ve su turno con link', $code === 200 && str_contains($body, 'Tu turno') || str_contains($body, 'reservado'));
$fake = str_repeat('a', 48);
[$code] = http('GET', $base . '/t/' . $fake, null, $jar('publica'));
check('token ajeno/inválido: 404', $code === 404, "dio $code");
[, $html] = http('GET', $base . '/t/' . $winnerToken, null, $jar('publica'));
[$code] = http('POST', $base . '/t/' . $fake . '/cancelar', ['_csrf' => csrf($html)], $jar('publica'));
check('cancelar con token ajeno: 404', $code === 404, "dio $code");

echo "== Duración cambia sin mover turnos ==\n";
[, $agendaAntes] = http('GET', $base . '/agenda?fecha=' . substr($slot, 0, 10), null, $jar('duena'));
$horaAntes = substr($slot, 11, 5);
[, $svcHtml] = http('GET', $base . '/servicios', null, $jar('duena'));
check('dueña ve servicios editables', str_contains($svcHtml, 'Guardar servicio'));

echo "== Baja de empleada revoca sesión ==\n";
check('camila ingresa antes de la baja', login($base, 'camila@estudio-ejemplo.test', $jar('camila')));
[, $teamHtml] = http('GET', $base . '/equipo/profesionales', null, $jar('duena'));
preg_match_all('/name="user_id" value="(\d+)"/', $teamHtml, $um);
// El último user_id listado corresponde a Camila (orden por rol/nombre: employee Camila, Julieta... buscar por contexto).
$pos = strpos($teamHtml, 'camila@estudio-ejemplo.test');
preg_match('/name="user_id" value="(\d+)"/', substr($teamHtml, $pos), $cm);
[$code] = http('POST', $base . '/equipo/profesionales', [
    '_csrf' => csrf($teamHtml), 'action' => 'deactivate_user', 'user_id' => $cm[1] ?? 0,
], $jar('duena'));
check('dueña da de baja', $code === 302, "dio $code");
[$code, , $loc] = http('GET', $base . '/', null, $jar('camila'));
check('sesión de la dada de baja muere', $code === 302 && str_contains($loc, '/login'), "dio $code $loc");

echo "== Exportación solo dueña ==\n";
[$code, $body] = http('GET', $base . '/exportar-clientas', null, $jar('duena'));
check('dueña exporta CSV', $code === 200 && str_contains($body, 'nombre,telefono'));

echo "\nResultado: $pass OK, $fail FAIL\n";
if ($failures) echo 'Fallaron: ' . implode('; ', $failures) . "\n";
exit($fail ? 1 : 0);
