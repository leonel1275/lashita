<?php
declare(strict_types=1);

// Tests gateway MercadoPago real (staging + test). HTTP fake inyectado:
// sin red, sin credenciales reales, sin cobros.
// Uso: php tests/mp_gateway.php

$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-mp-gateway-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
$env = [
    'LASHITA_DB_DSN' => 'sqlite:' . $dbFile,
    'LASHITA_ENV' => 'staging',
    'LASHITA_CONFIG_FILE' => sys_get_temp_dir() . '/lashita-sin-config-' . getmypid() . '.php',
    'LASHITA_INTEGRATION_ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
];
foreach ($env as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
register_shutdown_function(function () use ($dbFile) { @unlink($dbFile); });

require $root . '/src/bootstrap.php';
require $root . '/src/mp_gateway.php'; // trae integrations.php (interfaz + cifrado)

// Tabla mínima con las columnas que usa el gateway/factory.
q('CREATE TABLE mp_connections (
    tenant_id INTEGER PRIMARY KEY,
    status VARCHAR(20) NOT NULL DEFAULT \'pending\',
    connection_mode VARCHAR(20) NOT NULL DEFAULT \'manual\',
    environment VARCHAR(20) NOT NULL DEFAULT \'test\',
    public_key TEXT NULL,
    access_token_enc TEXT NULL,
    refresh_token_enc TEXT NULL,
    webhook_secret_enc TEXT NULL,
    provider_account_id TEXT NULL,
    revoked_at TEXT NULL
)');

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}
function expect_throws(string $name, callable $fn, string $class, string $needle = ''): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $ex) {
        check($name, $ex instanceof $class
            && ($needle === '' || str_contains($ex->getMessage(), $needle)),
            'dio ' . get_class($ex) . ': ' . $ex->getMessage());
        return $ex;
    }
    check($name, false, 'no lanzó excepción');
    return null;
}
/** Cliente HTTP fake: registra pedidos y responde de una cola. */
function fake_http(array $responses, array &$calls): callable
{
    return function (string $method, string $url, array $headers,
                     ?string $body, int $timeout) use (&$responses, &$calls): array {
        $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers,
                    'body' => $body, 'timeout' => $timeout];
        if ($responses === []) throw new RuntimeException('fake sin respuesta preparada');
        $next = array_shift($responses);
        if ($next instanceof Throwable) throw $next;
        return ['status' => $next[0],
                'body' => is_string($next[1]) ? $next[1] : json_encode($next[1])];
    };
}

$testPublic = 'TEST-publica-fake-1111';
$testAccess = 'TEST-access-fake-2222-secreto';
$prodPublic = 'APP_USR-publica-fake-3333';
$prodAccess = 'APP_USR-access-fake-4444-secreto';

function seed_connection(int $tenantId, string $environment, string $mode,
                         ?string $public, ?string $access): void
{
    q('INSERT OR REPLACE INTO mp_connections
       (tenant_id,status,connection_mode,environment,public_key,access_token_enc)
       VALUES (?,?,?,?,?,?)',
        [$tenantId, 'pending', $mode, $environment, $public,
         $access !== null ? integration_encrypt($access) : null]);
}
seed_connection(1, 'test', 'manual', $testPublic, $testAccess);
seed_connection(2, 'test', 'manual', $prodPublic, $prodAccess); // APP_USR en test
seed_connection(3, 'production', 'manual', $prodPublic, $prodAccess);
seed_connection(4, 'test', 'oauth', null, $testAccess);
seed_connection(5, 'test', 'manual', $testPublic, null);

echo "== Elegibilidad sandbox ==\n";
$e = mp_sandbox_eligibility(1);
check('TEST- en staging+test es elegible', $e['eligible'] === true && $e['code'] === 'ok');
check('elegibilidad no expone valores',
    !str_contains(json_encode($e), $testAccess) && !str_contains(json_encode($e), $testPublic));
$e = mp_sandbox_eligibility(2);
check('APP_USR en test es preliminarmente elegible (manda titular)',
    $e['eligible'] === true && str_contains($e['reason'], 'APP_USR'));
check('elegibilidad APP_USR no expone valores',
    !str_contains(json_encode($e), $prodAccess) && !str_contains(json_encode($e), $prodPublic));
$e = mp_sandbox_eligibility(['environment' => 'test', 'connection_mode' => 'manual',
    'public_key' => $prodPublic, 'access_token' => $testAccess]);
check('par mezclado public APP_USR con access TEST- no elegible', $e['eligible'] === false);
$e = mp_sandbox_eligibility(['environment' => 'test', 'connection_mode' => 'manual',
    'public_key' => $testPublic, 'access_token' => 'sin-prefijo-conocido-123']);
check('prefijo desconocido no elegible', $e['eligible'] === false);
check('ambiente production bloqueado en staging',
    mp_sandbox_eligibility(3)['eligible'] === false
    && mp_sandbox_eligibility(3)['code'] === 'environment_production');
check('app_env production bloqueado',
    mp_sandbox_eligibility(1, 'production')['code'] === 'app_env_production');
check('app_env local bloqueado',
    mp_sandbox_eligibility(1, 'local')['eligible'] === false);
check('oauth con access TEST- elegible', mp_sandbox_eligibility(4)['eligible'] === true);
check('sin access token no elegible', mp_sandbox_eligibility(5)['eligible'] === false);
check('tenant sin conexión no elegible', mp_sandbox_eligibility(99)['eligible'] === false);
check('modo no soportado no elegible',
    mp_sandbox_eligibility(['environment' => 'test', 'connection_mode' => 'otro',
        'public_key' => $testPublic, 'access_token' => $testAccess])['eligible'] === false);

echo "== Factory: bloqueos antes de la red ==\n";
$meTest = [200, ['id' => 3117964430, 'nickname' => 'TESTUSER123', 'site_id' => 'MLA', 'tags' => ['test_user']]];
$meReal = [200, ['id' => 166311971, 'nickname' => 'HOSTINTIVA', 'site_id' => 'MLA', 'tags' => []]];
$calls = [];
$gw = mp_gateway_for_tenant(1, fake_http([$meTest], $calls));
check('factory staging+test+TEST- legado con titular test_user devuelve gateway real',
    $gw instanceof RealMercadoPagoGateway && $gw instanceof MercadoPagoGateway);
check('factory verifico /users/me antes de operar',
    ($calls[0]['url'] ?? '') === 'https://api.mercadopago.com/users/me');
$calls = [];
$gw = mp_gateway_for_tenant(2, fake_http([$meTest], $calls));
check('factory acepta APP_USR de prueba con titular test_user',
    $gw instanceof RealMercadoPagoGateway);
expect_throws('factory rechaza APP_USR real en ambiente Prueba sin operar',
    fn() => mp_gateway_for_tenant(2, fake_http([$meReal], $calls)),
    DomainException::class, 'cuenta real');
expect_throws('factory con /users/me caido no opera',
    fn() => mp_gateway_for_tenant(2, fake_http([new RuntimeException('red caida')], $calls)),
    DomainException::class, 'no se opera');
expect_throws('factory bloquea environment production en staging',
    fn() => mp_gateway_for_tenant(3, fake_http([], $calls)), DomainException::class, 'production');
expect_throws('factory bloquea app_env production',
    fn() => mp_gateway_for_tenant(1, fake_http([], $calls), 'production'),
    DomainException::class, 'producción');
expect_throws('factory bloquea app_env local',
    fn() => mp_gateway_for_tenant(1, fake_http([], $calls), 'local'), DomainException::class, 'staging');
expect_throws('factory bloquea tenant sin conexión',
    fn() => mp_gateway_for_tenant(99, fake_http([], $calls)), DomainException::class);
check('bloqueos de ambiente/tenant no llamaron a la red extra', count($calls) === 1);

echo "== Clase directa: bloqueos ==\n";
expect_throws('constructor bloquea app_env production',
    fn() => new RealMercadoPagoGateway(1, $testAccess, 'test', 'production'),
    DomainException::class, 'producción');
expect_throws('constructor bloquea environment production',
    fn() => new RealMercadoPagoGateway(1, $prodAccess, 'production', 'staging'),
    DomainException::class, 'production');
check('constructor acepta APP_USR (guarda de titular en factory)',
    new RealMercadoPagoGateway(1, $prodAccess, 'test', 'staging', null, 15,
        'https://api.mercadopago.com', $prodPublic) instanceof RealMercadoPagoGateway);
expect_throws('constructor bloquea par mezclado TEST/APP_USR',
    fn() => new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging', null, 15,
        'https://api.mercadopago.com', $prodPublic), DomainException::class);
expect_throws('constructor bloquea base URL ajena (token no sale)',
    fn() => new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging', null, 15,
        'https://ejemplo.invalid'), DomainException::class);

echo "== createPreference ==\n";
$calls = [];
$gw = mp_gateway_for_tenant(1, fake_http([
    [200, ['id' => 3117964430, 'nickname' => 'TESTUSER123', 'site_id' => 'MLA', 'tags' => ['test_user']]],
    [201, ['id' => 'pref-123',
           'init_point' => 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-123',
           'sandbox_init_point' => 'https://sandbox.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-123',
           'external_reference' => 'lashita:t1:deposit:a1:s0:abc']],
], $calls), null, 7);
$pref = $gw->createPreference([
    'items' => [['title' => 'Seña', 'quantity' => 1, 'currency_id' => 'ARS', 'unit_price' => 100.0]],
    'external_reference' => 'lashita:t1:deposit:a1:s0:abc',
]);
check('preferencia prefiere sandbox_init_point en test',
    $pref['id'] === 'pref-123'
    && str_contains($pref['init_point'], 'sandbox.mercadopago')
    && $pref['checkout_url'] === $pref['init_point'] && $pref['sandbox'] === true);
$c = $calls[1];
check('POST /checkout/preferences con timeout inyectado',
    $c['method'] === 'POST' && $c['url'] === 'https://api.mercadopago.com/checkout/preferences'
    && $c['timeout'] === 7);
check('headers Authorization Bearer + JSON + idempotency',
    ($c['headers']['Authorization'] ?? '') === 'Bearer ' . $testAccess
    && ($c['headers']['Content-Type'] ?? '') === 'application/json'
    && str_starts_with($c['headers']['X-Idempotency-Key'] ?? '', 'lashita-pref-t1-'));
check('body JSON con external_reference',
    (json_decode($c['body'], true)['external_reference'] ?? '') === 'lashita:t1:deposit:a1:s0:abc');
// Idempotencia estable para la misma intención.
$calls = [];
$gw2 = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[201, ['id' => 'p2', 'sandbox_init_point' => 'https://sandbox.mercadopago.com.ar/x']]], $calls));
$gw2->createPreference(['items' => [['title' => 'Seña']],
    'external_reference' => 'lashita:t1:deposit:a1:s0:abc']);
check('idempotency-key estable por external_reference',
    ($calls[0]['headers']['X-Idempotency-Key'] ?? '') === ($c['headers']['X-Idempotency-Key'] ?? null));
// Respaldo init_point y validaciones.
$calls = [];
$gw3 = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[201, ['id' => 'p3', 'init_point' => 'https://www.mercadopago.com.ar/checkout/x']]], $calls));
check('sin sandbox usa init_point válido',
    str_contains($gw3->createPreference(['items' => [['title' => 'x']]])['init_point'], 'mercadopago.com.ar'));
$calls = [];
$gwBad = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[201, ['id' => 'p4']]], $calls));
expect_throws('preferencia sin init_point rechazada',
    fn() => $gwBad->createPreference(['items' => [['title' => 'x']]]), RuntimeException::class);
$gwBad2 = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[201, ['id' => 'p5', 'sandbox_init_point' => 'https://ejemplo.invalid/pagar']]], $calls));
expect_throws('init_point de host ajeno rechazado',
    fn() => $gwBad2->createPreference(['items' => [['title' => 'x']]]), RuntimeException::class);
$before = count($calls);
expect_throws('preferencia sin ítems no llama a la red',
    fn() => $gwBad2->createPreference([]), DomainException::class);
check('sin ítems no hubo pedido HTTP', count($calls) === $before);

echo "== fetchPayment ==\n";
$calls = [];
$gw = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[200, ['id' => 123456789, 'status' => 'approved',
                      'external_reference' => 'lashita:t1:deposit:a1:s0:abc',
                      'transaction_amount' => 100.0, 'currency_id' => 'ARS']]], $calls));
$payment = $gw->fetchPayment('123456789');
check('fetchPayment devuelve pago aprobado', $payment['status'] === 'approved');
$c = $calls[0];
check('GET /v1/payments/{id} sin body ni idempotency',
    $c['method'] === 'GET' && $c['url'] === 'https://api.mercadopago.com/v1/payments/123456789'
    && $c['body'] === null && !isset($c['headers']['X-Idempotency-Key'])
    && ($c['headers']['Authorization'] ?? '') === 'Bearer ' . $testAccess);
foreach (['abc', '123/456', '', '0', '-5', '12.5'] as $badId) {
    expect_throws("fetchPayment id inválido '$badId'",
        fn() => $gw->fetchPayment($badId), DomainException::class);
}
check('ids inválidos no llamaron a la red', count($calls) === 1);
$gwMismatch = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[200, ['id' => 999, 'status' => 'approved']]], $calls));
expect_throws('pago devuelto distinto al consultado rechazado',
    fn() => $gwMismatch->fetchPayment('123'), RuntimeException::class);

echo "== refund ==\n";
$calls = [];
$gw = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[201, ['id' => 555, 'amount' => 12.34, 'status' => 'approved']]], $calls));
$refund = $gw->refund('123456789', 1234, 'mp-refund-req-1-1234-abcd');
check('refund devuelve devolución aprobada', $refund['status'] === 'approved');
$c = $calls[0];
check('POST /v1/payments/{id}/refunds con amount e idempotency exacta',
    $c['method'] === 'POST'
    && $c['url'] === 'https://api.mercadopago.com/v1/payments/123456789/refunds'
    && (json_decode($c['body'], true)['amount'] ?? null) === 12.34
    && ($c['headers']['X-Idempotency-Key'] ?? '') === 'mp-refund-req-1-1234-abcd'
    && ($c['headers']['Authorization'] ?? '') === 'Bearer ' . $testAccess);
expect_throws('refund importe cero rechazado',
    fn() => $gw->refund('123', 0, 'k-1'), DomainException::class);
expect_throws('refund id no numérico rechazado',
    fn() => $gw->refund('fake-pay-1', 100, 'k-1'), DomainException::class);
expect_throws('refund sin idempotency rechazado',
    fn() => $gw->refund('123', 100, ''), DomainException::class);
check('refund inválido no llamó a la red', count($calls) === 1);

echo "== Errores saneados, sin token ==\n";
$calls = [];
$gwErr = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[401, ['message' => 'invalid token ' . $testAccess . ' Bearer ' . $testAccess,
                      'error' => 'unauthorized']]], $calls));
$ex = expect_throws('error HTTP 401 con detalle saneado',
    fn() => $gwErr->fetchPayment('123'), RuntimeException::class, 'HTTP 401');
check('excepción HTTP no filtra el token',
    $ex !== null && !str_contains($ex->getMessage(), $testAccess)
    && !str_contains($ex->getMessage(), 'TEST-access'));
$gwCause = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[400, ['cause' => [['code' => 'x', 'description' => 'amount invalid ' . $prodAccess]]]]], $calls));
$ex = expect_throws('error con cause saneado',
    fn() => $gwCause->refund('123', 100, 'k-2'), RuntimeException::class, 'amount invalid');
check('cause no filtra credenciales',
    $ex !== null && !str_contains($ex->getMessage(), $prodAccess));
$gwNet = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([new RuntimeException('curl falló con Authorization: Bearer ' . $testAccess)], $calls));
$ex = expect_throws('error de transporte envuelto',
    fn() => $gwNet->fetchPayment('123'), RuntimeException::class, 'No se pudo contactar');
check('transporte no filtra el token',
    $ex !== null && !str_contains($ex->getMessage(), $testAccess));
$gwJson = new RealMercadoPagoGateway(1, $testAccess, 'test', 'staging',
    fake_http([[200, '<html>no json ' . $testAccess . '</html>']], $calls));
$ex = expect_throws('respuesta no JSON rechazada',
    fn() => $gwJson->fetchPayment('123'), RuntimeException::class);
check('respuesta no JSON no filtra el token',
    $ex !== null && !str_contains($ex->getMessage(), $testAccess));


echo "== Guardas de titular /users/me ==\n";
$calls = [];
$v = mp_verify_account($prodAccess, 'test', null, fake_http([$meTest], $calls));
check('APP_USR test_user aceptado en Prueba con detalle enmascarado',
    $v['ok'] === true && str_contains($v['detail'], 'titular de prueba')
    && !str_contains($v['detail'], $prodAccess));
$v = mp_verify_account($prodAccess, 'test', null, fake_http([$meReal], $calls));
check('APP_USR real rechazado en Prueba', $v['ok'] === false && $v['code'] === 'real_owner_in_test');
$v = mp_verify_account($testAccess, 'test', null, fake_http([$meTest], $calls));
check('TEST- legado aceptado en Prueba', $v['ok'] === true);
$v = mp_verify_account($prodAccess, 'production', null, fake_http([$meTest], $calls));
check('test_user rechazado en Produccion', $v['ok'] === false && $v['code'] === 'test_owner_in_production');
$before = count($calls);
$v = mp_verify_account($testAccess, 'production', null, fake_http([], $calls));
check('TEST- rechazado en Produccion sin red',
    $v['ok'] === false && $v['code'] === 'test_credential_in_production' && count($calls) === $before);
$v = mp_verify_account($prodAccess, 'production', null, fake_http([$meReal], $calls));
check('titular real aceptado en Produccion', $v['ok'] === true);
$v = mp_verify_account($prodAccess, 'test', null,
    fake_http([new RuntimeException('timeout')], $calls));
check('/users/me caido = no opera', $v['ok'] === false && $v['code'] === 'users_me_unreachable');
$v = mp_verify_account($prodAccess, 'test', '999999999', fake_http([$meTest], $calls));
check('User ID cargado distinto rechazado', $v['ok'] === false && $v['code'] === 'user_id_mismatch');
$v = mp_verify_account($prodAccess, 'test', null,
    fake_http([[200, ['id' => 1, 'nickname' => 'TESTUSER1', 'site_id' => 'MLB', 'tags' => ['test_user']]]], $calls));
check('site_id no MLA rechazado', $v['ok'] === false && $v['code'] === 'site_not_mla');
check('verificacion no filtra token en detalle',
    !str_contains(json_encode($v), $prodAccess));

echo "\n$pass OK, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);
