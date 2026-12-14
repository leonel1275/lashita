<?php
declare(strict_types=1);

// Tests rebanada 2: dinero exacto en centavos sobre SQLite temporal.
// Uso: php tests/money.php

$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-money-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
putenv('LASHITA_DB_DSN=sqlite:' . $dbFile);
putenv('LASHITA_ENV=test');
putenv('LASHITA_SEED_PASSWORD=clave-de-test-123');
$_ENV['LASHITA_DB_DSN'] = 'sqlite:' . $dbFile;

require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/seed_slice2.php';

$pass = 0; $fail = 0; $failures = [];
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL  $name $extra\n"; }
}

// Sembrar con el mismo seed de staging (2 salones + rebanada 2).
$env = ['LASHITA_DB_DSN' => 'sqlite:' . $dbFile, 'LASHITA_ENV' => 'test',
        'LASHITA_SEED_PASSWORD' => 'clave-de-test-123', 'PATH' => getenv('PATH')];
$proc = proc_open(PHP_BINARY . ' bin/seed.php', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
if (proc_close($proc) !== 0) { fwrite(STDERR, "seed falló: $err\n"); exit(1); }
register_shutdown_function(fn() => @unlink($dbFile));

echo "== Dinero exacto ==\n";
check('parse 1.234,56', parse_money_cents('1.234,56') === 123456);
check('parse 45000', parse_money_cents('45000') === 4500000);
check('parse 0,10', parse_money_cents('0,10') === 10);

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");
$reception = one("SELECT * FROM users WHERE email = 'recepcion@estudio-ejemplo.test'");
$julietaUser = one("SELECT * FROM users WHERE email = 'julieta@estudio-ejemplo.test'");
$pros = [];
foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = $p;
check('4 formas de pago sembradas', count($pros) >= 4
    && agreement_at($tid, (int)$pros['Valentina']['id'], date('Y-m-d'))['type'] === 'percent'
    && (agreement_at($tid, (int)$pros['Julieta']['id'], date('Y-m-t'))['type'] ?? '') === 'fixed'
    && agreement_at($tid, (int)$pros['Camila']['id'], date('Y-m-d'))['type'] === 'mixed'
    && agreement_at($tid, (int)$pros['Renata']['id'], date('Y-m-d'))['type'] === 'rent');

echo "== Checkout: seña, descuento, propina, dividido, deuda ==\n";
$setId = (int)one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid])['id'];
$slots = available_slots($tid, [$setId], (int)$pros['Valentina']['id'], 7);
$client = find_or_create_client($tid, 'Clienta Cobro', '11 7000 0001');
[$apptId] = create_appointment($tid, (int)$client['id'], (int)$pros['Valentina']['id'], [$setId],
    $slots[0]['starts_at'], 'internal', (int)$owner['id'], true);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
q('UPDATE appointments SET deposit_paid_cents = deposit_cents WHERE id = ?', [$apptId]);
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
check('seña pactada 50% de $45.000', (int)$appt['deposit_cents'] === 2250000);

$sale = create_sale_for_appointment($owner, $appt,
    [['kind' => 'product', 'name' => 'Sérum', 'qty' => 1, 'unit' => 900000, 'total' => 900000]],
    400000, 100000, 2250000, 'Clienta frecuente');
check('total = 45.000+9.000-4.000+1.000 propina', (int)$sale['total_due_cents'] === 5100000,
    (string)$sale['total_due_cents']);
check('descuento con autorización registrada', (int)$sale['discount_authorized_by'] === (int)$owner['id']);

register_sale_payment($sale, 'deposit', 2250000, 'deposit-sale-' . $sale['id'], (int)$owner['id']);
register_sale_payment($sale, 'deposit', 2250000, 'otra-clave-seña', (int)$owner['id']);
$sale = sale_by_id($tid, (int)$sale['id']);
check('seña aplicada una sola vez', (int)$sale['collected_cents'] === 2250000, (string)$sale['collected_cents']);

register_sale_payment($sale, 'cash', 1000000, 'pago-efectivo-1', (int)$reception['id']);
register_sale_payment($sale, 'transfer', 500000, 'pago-transferencia-1', (int)$reception['id'], '',
    ['proof_without_reason' => 'Mostró la app en caja (test)', 'proof_authorized_by' => (int)$reception['id']]);
$sale = sale_by_id($tid, (int)$sale['id']);
check('pago dividido suma exacto', (int)$sale['collected_cents'] === 3750000);
check('saldo/deuda registrado', $sale['status'] === 'partial' && (int)$sale['balance_cents'] === 1350000);
$clientAfter = one('SELECT debt_cents FROM clients WHERE id = ?', [$client['id']]);
check('deuda en ficha de clienta', (int)$clientAfter['debt_cents'] === 1350000);

$commission = one("SELECT COALESCE(SUM(amount_cents),0) AS t FROM ledger_entries
                   WHERE sale_id = ? AND type = 'commission'", [$sale['id']])['t'];
// Base comisionable 50.000 (54.000-4.000 descuento), cobrado sin propina 36.500 => 73%.
// Servicio 41.666,67*73%*40% + producto 8.333,33*73%*10% = 12.775,00
check('comisión parcial sin propina, seña incluida', (int)$commission === 1277500, (string)$commission);

echo "== Link simulado idempotente ==\n";
$link = create_payment_link($sale, (int)$owner['id']);
check('link por el saldo exacto', (int)$link['amount_cents'] === 1350000);
resolve_payment_link($tid, (int)$link['id'], 'approved', (int)$owner['id']);
resolve_payment_link($tid, (int)$link['id'], 'approved', (int)$owner['id']);
$sale = sale_by_id($tid, (int)$sale['id']);
check('link aprobado cierra la venta', $sale['status'] === 'closed' && (int)$sale['collected_cents'] === 5100000);
$linkPayments = one("SELECT COUNT(*) AS c FROM sale_payments WHERE sale_id = ? AND method = 'link'", [$sale['id']])['c'];
check('aprobación duplicada no duplica pago', (int)$linkPayments === 1);
$commission = one("SELECT COALESCE(SUM(amount_cents),0) AS t FROM ledger_entries
                   WHERE sale_id = ? AND type IN ('commission','commission_reversal')", [$sale['id']])['t'];
// Final: servicio 41.666,67*40% + producto 8.333,33*10% = 17.500,00 (propina fuera)
check('comisión final congelada sin propina', (int)$commission === 1750000, (string)$commission);
$cashIn = one("SELECT COALESCE(SUM(amount_cents),0) AS t FROM cash_movements
               WHERE tenant_id = ? AND direction = 'in' AND type IN ('sale','deposit')", [$tid])['t'];
check('caja recibió el total una sola vez', (int)$cashIn === 5100000, (string)$cashIn);
$notif = one("SELECT COUNT(*) AS c FROM notifications WHERE tenant_id = ? AND type = 'payment_approved'", [$tid])['c'];
check('aviso a caja, dueña y empleada', (int)$notif >= 2, (string)$notif);
$apptAfter = one('SELECT status FROM appointments WHERE id = ?', [$apptId]);
check('turno cerrado al aprobar', $apptAfter['status'] === 'completed');

echo "== Descuento sin autorización ==\n";
$slots2 = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
$client2 = find_or_create_client($tid, 'Clienta Dos', '11 7000 0002');
[$appt2] = create_appointment($tid, (int)$client2['id'], (int)$pros['Julieta']['id'], [$setId],
    $slots2[0]['starts_at'], 'internal', (int)$owner['id'], true);
$appt2Row = one('SELECT * FROM appointments WHERE id = ?', [$appt2]);
$blocked = false;
try {
    create_sale_for_appointment($julietaUser, $appt2Row, [], 100000, 0, 0);
} catch (DomainException) { $blocked = true; }
check('empleada no aplica descuento sola', $blocked);

echo "== Anulación con reversas ==\n";
void_sale($owner, (int)$sale['id'], 'Cobro cargado por error');
$sale = sale_by_id($tid, (int)$sale['id']);
check('venta anulada', $sale['status'] === 'void');
$commission = one("SELECT COALESCE(SUM(amount_cents),0) AS t FROM ledger_entries
                   WHERE sale_id = ? AND type IN ('commission','commission_reversal')", [$sale['id']])['t'];
check('comisión revertida a cero', (int)$commission === 0, (string)$commission);
$netCash = cash_summary($tid, date('Y-m-d'));
check('caja neta descuenta reversas y gasto/adelanto semilla',
    $netCash['income_cents'] === 0 && $netCash['expense_cents'] === 850000 && $netCash['team_out_cents'] === 5000000,
    json_encode([$netCash['income_cents'], $netCash['expense_cents'], $netCash['team_out_cents']]));

echo "== Fijo prorrateado y ausencia ==\n";
[$mFrom, $mTo] = period_bounds('monthly');
$sJulieta = settlement($tid, (int)$pros['Julieta']['id'], $mFrom, $mTo);
$denominator = scheduled_days($tid, (int)$pros['Julieta']['id'], $mFrom, $mTo);
$worked = scheduled_days($tid, (int)$pros['Julieta']['id'], date('Y-m-16'), $mTo)
    - absent_days($tid, (int)$pros['Julieta']['id'], date('Y-m-16'), $mTo);
$expectedFixed = (int)round(62000000 * $worked / $denominator);
check('fijo desde mitad de mes prorrateado', $sJulieta['fixed_cents'] === $expectedFixed
    && $sJulieta['fixed_cents'] < 62000000 && $sJulieta['fixed_cents'] > 0,
    $sJulieta['fixed_cents'] . ' vs ' . $expectedFixed);
check('fijo no se muestra como comisión', $sJulieta['commission_cents'] === 0);

echo "== Cambio de acuerdo en tramos ==\n";
save_agreement($owner, (int)$pros['Camila']['id'], [
    'type' => 'mixed', 'service_percent_bp' => 2500, 'product_percent_bp' => 1000,
    'fixed_cents' => 36000000, 'rent_cents' => 0, 'period' => 'monthly', 'pay_day' => 5,
    'valid_from' => date('Y-m-16'), 'supplies_by' => 'salon',
]);
$sCamila = settlement($tid, (int)$pros['Camila']['id'], $mFrom, $mTo);
check('liquidación partida en dos tramos', count($sCamila['fixed_segments']) === 2,
    json_encode($sCamila['fixed_segments']));
check('adelanto semilla descuenta saldo', $sCamila['advance_cents'] === 5000000
    && $sCamila['balance_cents'] === $sCamila['accrued_cents'] - 5000000);
check('bono semilla en devengado', $sCamila['bonus_cents'] === 2000000);

echo "== Alquiler de camilla ==\n";
$sRenata = settlement($tid, (int)$pros['Renata']['id'], $mFrom, $mTo);
check('alquiler del mes completo', $sRenata['rent_due_cents'] === 18000000, (string)$sRenata['rent_due_cents']);
register_team_payment($owner, (int)$pros['Renata']['id'], 'rent_payment', 9000000, 'transfer',
    date('Y-m-d'), 'Mitad del alquiler', 'test-rent-1');
$sRenata = settlement($tid, (int)$pros['Renata']['id'], $mFrom, $mTo);
check('deuda de alquiler tras pago parcial', $sRenata['rent_balance_cents'] === 9000000);

echo "== Caja descuenta solo al pagar ==\n";
$before = cash_summary($tid, date('Y-m-d'));
add_ledger($tid, (int)$pros['Valentina']['id'], date('Y-m-d'), 'bonus', 1000000, null, null, null,
    'Bono test', 'test-bonus-valentina', (int)$owner['id']);
$afterAccrual = cash_summary($tid, date('Y-m-d'));
check('devengar no mueve caja', $afterAccrual['net_cents'] === $before['net_cents']);
register_team_payment($owner, (int)$pros['Valentina']['id'], 'payment', 1000000, 'cash',
    date('Y-m-d'), 'Pago bono', 'test-pay-valentina');
$afterPay = cash_summary($tid, date('Y-m-d'));
check('pagar descuenta caja', $afterPay['net_cents'] === $before['net_cents'] - 1000000);

echo "== Período cerrado con candado ==\n";
close_payroll_period($owner, (int)$pros['Julieta']['id'], $mFrom, $mTo);
$locked = false;
try {
    add_ledger($tid, (int)$pros['Julieta']['id'], date('Y-m-d'), 'bonus', 500000, null, null, null,
        'Bono tardío', 'test-bonus-locked', (int)$owner['id']);
} catch (DomainException) { $locked = true; }
check('bono en período cerrado rechazado', $locked);
$adjId = add_ledger($tid, (int)$pros['Julieta']['id'], date('Y-m-d'), 'adjustment', 500000, null, null, null,
    'Ajuste posterior al cierre', 'test-adjustment-locked', (int)$owner['id']);
check('ajuste nuevo sí entra', $adjId !== null);

echo "== Aislamiento entre salones ==\n";
$other = one("SELECT * FROM tenants WHERE slug = 'salon-otro'");
check('venta de otro salón no se ve cambiando ID', sale_by_id((int)$other['id'], (int)$sale['id']) === null);
check('acuerdo de otro salón no se mezcla',
    agreement_at((int)$other['id'], (int)$pros['Valentina']['id'], date('Y-m-d')) === null);

echo "\nResultado: $pass OK, $fail FAIL\n";
if ($failures) echo 'Fallaron: ' . implode('; ', $failures) . "\n";
exit($fail ? 1 : 0);
