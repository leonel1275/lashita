<?php
declare(strict_types=1);

// Tests P2 simulación mes: crédito visible/aplicable, comprobante de
// transferencia y desglose de comisión mixta. Motor + HTTP real.
// Uso: php tests/p2.php [puerto]

$root = dirname(__DIR__);
$port = (int)($argv[1] ?? (8800 + (getmypid() % 400)));
$base = "http://127.0.0.1:$port";
$dbFile = sys_get_temp_dir() . '/lashita-p2-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
$env = ['LASHITA_DB_DSN' => 'sqlite:' . $dbFile, 'LASHITA_ENV' => 'test',
        'LASHITA_SEED_PASSWORD' => 'clave-de-test-123', 'PATH' => getenv('PATH')];
foreach ($env as $k => $v) putenv("$k=$v");
$run = function (string $cmd) use ($env, $root) {
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) { fwrite(STDERR, "$cmd falló:\n$out\n$err\n"); exit(1); }
};
$run(PHP_BINARY . ' bin/migrate.php');
$run(PHP_BINARY . ' bin/seed.php');

require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/layout.php';
require $root . '/src/auth.php';
require $root . '/src/booking.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/pages/money.php';

$pass = 0; $fail = 0; $failures = [];
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL  $name $extra\n"; }
}

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");
$reception = one("SELECT * FROM users WHERE email = 'recepcion@estudio-ejemplo.test'");
$pros = [];
foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = $p;

echo "== P2-1 crédito: libro, origen, vencimiento, aplicación ==\n";
$client = find_or_create_client($tid, 'Clienta Crédito P2', '11 7000 1001');
$otherClient = find_or_create_client($tid, 'Clienta Sin Crédito P2', '11 7000 1002');
grant_client_credit($tid, (int)$client['id'], 1000000, 'Seña del turno cancelado #999 (test)',
    null, null, 'p2-grant-1', (int)$owner['id'], date('Y-m-d H:i:s', strtotime('+90 days')));
grant_client_credit($tid, (int)$client['id'], 1000000, 'duplicado', null, null,
    'p2-grant-1', (int)$owner['id']);
$summary = client_credit_summary($tid, (int)$client['id']);
check('crédito cargado una sola vez con origen y vencimiento',
    $summary['balance_cents'] === 1000000 && $summary['next_expiry'] !== null
    && str_contains($summary['entries'][0]['origin'], 'turno cancelado'));
check('otra clienta no ve ese crédito',
    client_credit_summary($tid, (int)$otherClient['id'])['balance_cents'] === 0);

$liftId = (int)one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Lifting de pestañas'", [$tid])['id'];
$slots = available_slots($tid, [$liftId], (int)$pros['Camila']['id'], 7);
[$apptId, $token] = create_appointment($tid, (int)$client['id'], (int)$pros['Camila']['id'],
    [$liftId], $slots[0]['starts_at'], 'public', null, true);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
$applied = apply_credit_to_appointment($appt, null, null);
$appliedAgain = apply_credit_to_appointment(one('SELECT * FROM appointments WHERE id = ?', [$apptId]), null, null);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
check('crédito aplicado a la seña sin duplicar',
    $applied === 1000000 && $appliedAgain === 0
    && (int)$appt['deposit_paid_cents'] === 1000000
    && client_credit_summary($tid, (int)$client['id'])['balance_cents'] === 0,
    json_encode([$applied, $appliedAgain, $appt['deposit_paid_cents']]));

// Crédito al cobrar + anulación lo devuelve.
grant_client_credit($tid, (int)$client['id'], 500000, 'Crédito de prueba cobro', null, null,
    'p2-grant-2', (int)$owner['id']);
$sale = create_sale_for_appointment($reception, $appt, [], 0, 0, (int)$appt['deposit_paid_cents']);
register_sale_payment($sale, 'deposit', 1000000, 'deposit-sale-' . $sale['id'], (int)$reception['id']);
$sale = sale_by_id($tid, (int)$sale['id']);
register_sale_payment($sale, 'credit', 500000, 'credit-sale-' . $sale['id'], (int)$reception['id']);
register_sale_payment($sale, 'credit', 500000, 'credit-sale-' . $sale['id'], (int)$reception['id']);
$sale = sale_by_id($tid, (int)$sale['id']);
check('crédito al cobrar una sola vez y visible en venta',
    (int)$sale['credit_applied_cents'] === 500000
    && client_credit_summary($tid, (int)$client['id'])['balance_cents'] === 0);
void_sale($owner, (int)$sale['id'], 'Anulación test P2');
check('anular devuelve el crédito a la clienta',
    client_credit_summary($tid, (int)$client['id'])['balance_cents'] === 500000);

echo "== P2-2 transferencia: comprobante / sin comprobante / caja ==\n";
$slots2 = available_slots($tid, [$liftId], (int)$pros['Camila']['id'], 7);
[$appt2Id] = create_appointment($tid, (int)$otherClient['id'], (int)$pros['Camila']['id'],
    [$liftId], $slots2[1]['starts_at'] ?? $slots2[0]['starts_at'], 'internal', (int)$owner['id'], true);
$appt2 = one('SELECT * FROM appointments WHERE id = ?', [$appt2Id]);
$sale2 = create_sale_for_appointment($reception, $appt2,
    [['kind' => 'product', 'name' => 'Sérum P2', 'qty' => 1, 'unit' => 300000, 'total' => 300000]],
    0, 100000, 0);
$blocked = false;
try {
    register_sale_payment($sale2, 'transfer', 400000, 'p2-tr-sin-nada', (int)$reception['id']);
} catch (DomainException) { $blocked = true; }
check('transferencia sin comprobante ni motivo bloqueada', $blocked);

// PNG 1x1 válido como comprobante.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
$tmpProof = tempnam(sys_get_temp_dir(), 'proof-') . '.png';
file_put_contents($tmpProof, $png);
$payment = register_sale_payment($sale2, 'transfer', 400000, 'p2-tr-con-comprobante',
    (int)$reception['id'], '', ['proof_file' => [
        'error' => UPLOAD_ERR_OK, 'size' => strlen($png), 'tmp_name' => $tmpProof,
        'name' => 'comprobante.png',
    ]]);
check('comprobante guardado pendiente de verificar fuera del docroot',
    $payment['proof_status'] === 'pending_verification'
    && !empty($payment['proof_storage_name'])
    && is_file(transfer_proof_dir() . '/' . $payment['proof_storage_name'])
    && !str_contains(transfer_proof_dir(), '/public'));
$cash = cash_summary($tid, date('Y-m-d'));
check('caja distingue transferencia pendiente',
    $cash['transfer_proof']['pending_verification'] >= 400000, json_encode($cash['transfer_proof']));
verify_transfer_proof($reception, (int)$payment['id']);
$cash = cash_summary($tid, date('Y-m-d'));
check('verificar mueve a verificadas en caja',
    $cash['transfer_proof']['verified'] >= 400000
    && one('SELECT proof_status FROM sale_payments WHERE id = ?', [$payment['id']])['proof_status'] === 'verified');

$tmpBad = tempnam(sys_get_temp_dir(), 'proof-bad-') . '.txt';
file_put_contents($tmpBad, 'no soy comprobante');
$badBlocked = false;
try {
    register_sale_payment($sale2, 'transfer', 100000, 'p2-tr-archivo-malo',
        (int)$reception['id'], '', ['proof_file' => [
            'error' => UPLOAD_ERR_OK, 'size' => 18, 'tmp_name' => $tmpBad, 'name' => 'x.txt',
        ]]);
} catch (DomainException) { $badBlocked = true; }
check('archivo que no es foto/PDF rechazado', $badBlocked);

$without = register_sale_payment($sale2, 'transfer', 200000, 'p2-tr-sin-comprobante-ok',
    (int)$reception['id'], '', ['proof_without_reason' => 'Mostró la app, no pudo descargar',
    'proof_authorized_by' => (int)$reception['id']]);
check('sin comprobante con motivo y autorización registrado',
    $without['proof_status'] === 'without_proof' && $without['proof_reason'] !== '');
register_sale_payment($sale2, 'cash', 100000, 'p2-efectivo-libre', (int)$reception['id']);
check('efectivo no se bloquea por comprobante', true);

echo "== P2-3 mixto: fijo + % servicios + % productos ==\n";
$sale2 = sale_by_id($tid, (int)$sale2['id']);
$due = commission_due_for_sale($sale2);
check('comisión separada servicios/productos sin propina',
    $due['service_commission_cents'] > 0 && $due['product_commission_cents'] > 0
    && $due['amount_cents'] === $due['service_commission_cents'] + $due['product_commission_cents'],
    json_encode($due));
[$from, $to] = period_bounds('biweekly');
$settlement = settlement($tid, (int)$pros['Camila']['id'], $from, $to);
check('liquidación mixta suma fijo + servicios + productos + bono − adelanto',
    $settlement['service_commission_cents'] + $settlement['product_commission_cents']
        === $settlement['commission_cents']
    && $settlement['accrued_cents'] === $settlement['fixed_cents'] + $settlement['commission_cents']
        + $settlement['bonus_cents'] + $settlement['deduction_cents'] + $settlement['adjustment_cents']
    && $settlement['balance_cents'] === $settlement['accrued_cents'] - $settlement['paid_total_cents'],
    json_encode(array_intersect_key($settlement, array_flip(
        ['fixed_cents', 'service_commission_cents', 'product_commission_cents', 'commission_cents',
         'accrued_cents', 'balance_cents']))));
$html = settlement_html($settlement, false);
check('desglose en lenguaje simple con venta por venta',
    str_contains($html, 'Sueldo fijo prorrateado')
    && str_contains($html, 'Comisión por servicios')
    && str_contains($html, 'Comisión por productos')
    && str_contains($html, 'Venta por venta')
    && str_contains($html, 'Saldo a pagar'));

echo "== HTTP: clienta, caja, Mi pago, comprobante por rol ==\n";
$server = proc_open(PHP_BINARY . " -S 127.0.0.1:$port -t public public/index.php",
    [0 => ['pipe', 'r'], 1 => ['file', '/tmp/lashita-p2-server.log', 'a'],
     2 => ['file', '/tmp/lashita-p2-server.log', 'a']], $pipes, $root, $env);
register_shutdown_function(function () use ($server, $dbFile) {
    proc_terminate($server); proc_close($server); @unlink($dbFile);
});
for ($i = 0; $i < 50; $i++) {
    $r = @file_get_contents($base . '/salud');
    if ($r && str_contains($r, '"ok":true')) break;
    usleep(100000);
}
function http(string $method, string $url, ?array $data, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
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
$jar = fn($n) => sys_get_temp_dir() . "/lashita-p2-jar-$n-" . getmypid() . '.txt';
foreach (['duena', 'recepcion', 'camila', 'publica'] as $n) @unlink($jar($n));
check('login dueña/recepción/Camila',
    login($base, 'duena@estudio-ejemplo.test', $jar('duena'))
    && login($base, 'recepcion@estudio-ejemplo.test', $jar('recepcion'))
    && login($base, 'camila@estudio-ejemplo.test', $jar('camila')));

[$code, $body] = http('GET', $base . '/t/' . $token, null, $jar('publica'));
check('clienta ve su crédito con origen en link seguro',
    $code === 200 && str_contains($body, 'Crédito a favor')
    && str_contains($body, 'Crédito devuelto por anulación'), "dio $code");
[$code, $body] = http('GET', $base . '/r/estudio-ejemplo?servicios[]=' . $liftId, null, $jar('publica'));
check('reserva explica crédito por link seguro sin pre-marcar',
    $code === 200 && str_contains($body, 'link seguro')
    && !str_contains($body, 'name="use_credit"'));
[$code, $body] = http('GET', $base . '/caja', null, $jar('recepcion'));
check('caja muestra transferencias por estado de comprobante',
    $code === 200 && str_contains($body, 'Transferencias del día')
    && str_contains($body, 'sin comprobante autorizado'));
[$code, $body] = http('GET', $base . '/mi-pago', null, $jar('camila'));
check('Mi pago mixto desglosado en móvil',
    $code === 200 && str_contains($body, 'Sueldo fijo prorrateado')
    && str_contains($body, 'Comisión por servicios')
    && str_contains($body, 'Venta por venta'));
[$code, $body] = http('GET', $base . '/equipo/' . (int)$pros['Camila']['id'], null, $jar('duena'));
check('Equipo dueña ve el mismo desglose mixto',
    $code === 200 && str_contains($body, 'Comisión por productos'));
$proofUrl = $base . '/venta/' . (int)$sale2['id'] . '/pago/' . (int)$payment['id'] . '/comprobante';
[$codeOwner] = http('GET', $proofUrl, null, $jar('duena'));
[$codeReception] = http('GET', $proofUrl, null, $jar('recepcion'));
[$codeEmployee] = http('GET', $proofUrl, null, $jar('camila'));
check('comprobante solo dueña/recepción, empleada 403',
    $codeOwner === 200 && $codeReception === 200 && $codeEmployee === 403,
    "$codeOwner/$codeReception/$codeEmployee");
[$code, $body] = http('GET', $base . '/clienta/' . (int)$client['id'], null, $jar('recepcion'));
check('recepción ve crédito en ficha', $code === 200 && str_contains($body, 'Crédito a favor'));

echo "\nResultado: $pass OK, $fail FAIL\n";
if ($failures) echo 'Fallaron: ' . implode('; ', $failures) . "\n";
exit($fail ? 1 : 0);
