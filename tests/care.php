<?php
declare(strict_types=1);

// Tests rebanada 3: ficha, consentimiento, privacidad, lista de espera,
// no-show, seguimiento y stock sobre SQLite temporal.
// Uso: php tests/care.php

$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-care-test-' . getmypid() . '.sqlite';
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
require $root . '/src/care.php';

$pass = 0; $fail = 0; $failures = [];
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL  $name $extra\n"; }
}
function throws(callable $fn): bool
{
    try { $fn(); return false; } catch (DomainException) { return true; }
}

$env = ['LASHITA_DB_DSN' => 'sqlite:' . $dbFile, 'LASHITA_ENV' => 'test',
        'LASHITA_SEED_PASSWORD' => 'clave-de-test-123', 'PATH' => getenv('PATH')];
$proc = proc_open(PHP_BINARY . ' bin/seed.php', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
if (proc_close($proc) !== 0) { fwrite(STDERR, "seed falló: $err\n"); exit(1); }
register_shutdown_function(fn() => @unlink($dbFile));

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$other = one("SELECT * FROM tenants WHERE slug != 'estudio-ejemplo' ORDER BY id LIMIT 1");
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");
$reception = one("SELECT * FROM users WHERE email = 'recepcion@estudio-ejemplo.test'");
$julietaUser = one("SELECT * FROM users WHERE email = 'julieta@estudio-ejemplo.test'");
$camilaUser = one("SELECT * FROM users WHERE email = 'camila@estudio-ejemplo.test'");
$pros = [];
foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = $p;
$setId = (int)one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid])['id'];
$maria = one("SELECT * FROM clients WHERE tenant_id = ? AND phone LIKE '%5555 0001'", [$tid]);
check('seed rebanada 3: ficha María + stock + espera',
    $maria && care_profile($tid, (int)$maria['id'])
    && (int)one('SELECT COUNT(*) c FROM stock_items WHERE tenant_id = ?', [$tid])['c'] >= 4
    && (int)one("SELECT COUNT(*) c FROM waitlist WHERE tenant_id = ? AND status = 'waiting'", [$tid])['c'] >= 2);

echo "== Ficha y permisos ==\n";
// Turno de María con Julieta para habilitar acceso empleada.
$slots = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
$slot = $slots[0]['starts_at'] ?? null;
check('hay hueco para turno de prueba', $slot !== null);
[$apptId] = create_appointment($tid, (int)$maria['id'], (int)$pros['Julieta']['id'], [$setId], $slot, 'panel', (int)$owner['id'], true);
check('empleada ve ficha de su clienta de turno',
    care_client_for_user($julietaUser, (int)$maria['id'], true)['id'] == $maria['id']);
check('acceso sensible auditado',
    (int)one("SELECT COUNT(*) c FROM audit_log WHERE tenant_id = ? AND action = 'client_sensitive_viewed' AND entity_id = ?",
        [$tid, (int)$maria['id']])['c'] >= 1);
check('empleada sin turno no ve la ficha',
    throws(fn() => care_client_for_user($camilaUser, (int)$maria['id'])));
$otherClient = one('SELECT * FROM clients WHERE tenant_id = ? ORDER BY id LIMIT 1', [(int)$other['id']]);
check('tenant cruzado bloqueado',
    !$otherClient || throws(fn() => care_client_for_user($owner, (int)$otherClient['id'])));
check('recepción no edita ficha técnica',
    throws(fn() => care_save_profile($reception, (int)$maria['id'], ['lash_set' => 'X'])));
care_save_profile($julietaUser, (int)$maria['id'], [
    'lash_set' => 'Volumen 3D', 'lash_curl' => 'D', 'lash_length' => '9-12', 'lash_thickness' => '0.07',
    'lash_mapping' => 'Gato', 'lash_adhesive' => 'Adhesivo X', 'allergy' => 'Látex',
    'maintenance_days' => 21, 'hair_formula' => '7.1 + 20 vol', 'hair_tones' => '7.1',
    'hair_proportions' => '1:1,5', 'hair_developer' => '20 vol', 'hair_processing_min' => 35,
    'notes_internal' => 'nota que empleada no puede guardar',
]);
$profile = care_profile($tid, (int)$maria['id']);
check('ficha lash + peluquería guardada, nota interna de empleada ignorada',
    $profile['lash_mapping'] === 'Gato' && $profile['hair_formula'] === '7.1 + 20 vol'
    && ($profile['notes_internal'] ?? '') !== 'nota que empleada no puede guardar');
$visit = care_add_visit($julietaUser, (int)$maria['id'],
    ['appointment_id' => $apptId, 'lash_mapping' => 'Gato',
     'hair_formula' => '7.1 + 20 vol', 'products_used' => 'Adhesivo X']);
check('visita ligada a turno y reutiliza fórmula',
    (int)$visit['id'] > 0
    && (int)care_add_visit($julietaUser, (int)$maria['id'], ['appointment_id' => $apptId])['id'] === (int)$visit['id']
    && care_profile($tid, (int)$maria['id'])['hair_formula'] === '7.1 + 20 vol');

echo "== Consentimiento versionado, parche y foto ==\n";
$ana = find_or_create_client($tid, 'Clienta Consentimiento', '11 7000 1111');
care_ensure_consent_templates($tid, (int)$owner['id']);
check('foto sin permiso bloqueada',
    throws(fn() => care_store_client_photo($owner, (int)$ana['id'],
        ['tmp_name' => __FILE__, 'size' => 10, 'error' => UPLOAD_ERR_OK], null, null, true)));
check('bloqueo de foto auditado',
    (int)one("SELECT COUNT(*) c FROM audit_log WHERE tenant_id = ? AND action = 'client_photo_blocked_no_consent'",
        [$tid])['c'] >= 1);
care_record_consent($tid, (int)$ana['id'], 'patch_test', 'accepted', 'public_link', null, 'rejected', null);
$patch = care_latest_consent($tid, (int)$ana['id'], 'patch_test');
check('parche ofrecida/rechazada registrada con versión y canal',
    $patch['patch_status'] === 'rejected' && (int)$patch['version'] === 1
    && $patch['channel'] === 'public_link');
care_record_consent($tid, (int)$ana['id'], 'photo', 'accepted', 'public_link', null, null, null);
$png = tempnam(sys_get_temp_dir(), 'lash-photo-') . '.png';
file_put_contents($png, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
$photo = care_store_client_photo($owner, (int)$ana['id'],
    ['tmp_name' => $png, 'size' => filesize($png), 'error' => UPLOAD_ERR_OK], null, null, true);
$photoId = (int)$photo['id'];
check('foto con permiso guardada privada fuera de public/',
    $photo && is_file(care_photo_dir() . '/' . $photo['storage_name'])
    && !str_contains($photo['storage_name'], 'public'));
care_create_template_version($owner, 'photo', 'Permiso de foto v2', 'Texto nuevo de ejemplo.');
check('aceptación v1 no cuenta como vigente tras v2',
    !care_consent_is_current(care_latest_consent($tid, (int)$ana['id'], 'photo'),
        care_active_template($tid, 'photo'))
    && care_latest_consent($tid, (int)$ana['id'], 'photo')['body_snapshot'] !== 'Texto nuevo de ejemplo.');
care_record_consent($tid, (int)$ana['id'], 'photo', 'accepted', 'public_link', null, null, null);
check('aceptación v2 vigente', care_consent_is_current(care_latest_consent($tid, (int)$ana['id'], 'photo'), care_active_template($tid, 'photo')));
care_revoke_consent($tid, (int)$ana['id'], 'photo', 'Pedido de la clienta', (int)$owner['id']);
$photoAfter = one('SELECT * FROM client_photos WHERE id = ?', [$photoId]);
check('revocación foto bloquea uso público y vigencia',
    !care_consent_is_current(care_latest_consent($tid, (int)$ana['id'], 'photo'),
        care_active_template($tid, 'photo'))
    && (int)$photoAfter['public_allowed'] === 0 && !empty($photoAfter['revoked_at']));

echo "== Lista de espera: oferta, rechazo, vencimiento, aceptación ==\n";
// Hueco futuro con Valentina; tres personas compatibles en orden.
$slotsV = available_slots($tid, [$setId], (int)$pros['Valentina']['id'], 7);
$slotV = $slotsV[2]['starts_at'] ?? $slotsV[0]['starts_at'];
$holder = find_or_create_client($tid, 'Titular Hueco', '11 7000 2222');
[$heldId] = create_appointment($tid, (int)$holder['id'], (int)$pros['Valentina']['id'], [$setId], $slotV, 'panel', (int)$owner['id'], true);
q("UPDATE waitlist SET status = 'cancelled' WHERE tenant_id = ? AND name LIKE 'Espera Ejemplo%'", [$tid]);
$w1 = care_waitlist_create($tid, 'Espera A', '11 7000 3001', [$setId], null, [], 'public', null);
$w2 = care_waitlist_create($tid, 'Espera B', '11 7000 3002', [$setId], null, [], 'public', null);
$w3 = care_waitlist_create($tid, 'Espera C', '11 7000 3003', [$setId], null, [], 'panel', (int)$reception['id']);
check('token de espera no se guarda en claro',
    one('SELECT public_token_hash FROM waitlist WHERE id = ?', [$w1['id']])['public_token_hash'] !== $w1['token']);
q("UPDATE appointments SET status = 'cancelled' WHERE id = ?", [$heldId]);
$held = one('SELECT * FROM appointments WHERE id = ?', [$heldId]);
$offer = care_release_appointment_slot($held);
$firstWait = one('SELECT * FROM waitlist WHERE id = ?', [$offer['waitlist_id']]);
check('cancelación ofrece al primero compatible (orden justo)',
    $offer && (int)$offer['waitlist_id'] === (int)$w1['id'], json_encode($firstWait));
$offerRow = one('SELECT * FROM waitlist_offers WHERE id = ?', [$offer['id']]);
check('oferta vence en ~30 minutos',
    abs(strtotime($offerRow['expires_at']) - (time() + 1800)) < 120);
$blockEnd = date('Y-m-d H:i:s', strtotime($slotV) + 150 * 60);
check('hueco ofrecido no se vende por reserva pública',
    !slot_is_free($tid, (int)$pros['Valentina']['id'], $slotV, $blockEnd));
// Token de la oferta: no lo tenemos en claro salvo vía notificación; lo regeneramos para test.
$offerToken = bin2hex(random_bytes(24));
q('UPDATE waitlist_offers SET public_token_hash = ? WHERE id = ?', [hash('sha256', $offerToken), $offer['id']]);
care_reject_waitlist_offer($offerToken);
$nextOffer = one("SELECT * FROM waitlist_offers WHERE tenant_id = ? AND starts_at = ? AND status = 'offered' ORDER BY id DESC LIMIT 1",
    [$tid, $slotV]);
check('rechazo pasa a la siguiente persona',
    $nextOffer && (int)$nextOffer['waitlist_id'] === (int)$w2['id']);
// Vencer la oferta vigente y verificar pase.
q('UPDATE waitlist_offers SET expires_at = ? WHERE id = ?',
    [date('Y-m-d H:i:s', time() - 60), $nextOffer['id']]);
care_expire_waitlist_offers($tid);
$afterExpire = one("SELECT * FROM waitlist_offers WHERE tenant_id = ? AND starts_at = ? AND status = 'offered' ORDER BY id DESC LIMIT 1",
    [$tid, $slotV]);
check('vencimiento pasa a la siguiente persona',
    $afterExpire && (int)$afterExpire['waitlist_id'] === (int)$w3['id']);
// Aceptar la oferta vigente.
$acceptToken = bin2hex(random_bytes(24));
q('UPDATE waitlist_offers SET public_token_hash = ? WHERE id = ?', [hash('sha256', $acceptToken), $afterExpire['id']]);
$result = care_accept_waitlist_offer($acceptToken);
$acceptedAppt = one('SELECT * FROM appointments WHERE id = ?', [$result['appointment_id']]);
check('aceptar crea turno pendiente de seña sin solapar',
    $acceptedAppt['status'] === 'pending_deposit' && $acceptedAppt['starts_at'] === $slotV);
check('doble aceptación bloqueada', throws(fn() => care_accept_waitlist_offer($acceptToken)));
check('token oferta ajeno/inválido rechazado',
    care_offer_by_token(str_repeat('a', 48)) === null);
// Cancelar espera por link seguro.
$wCancel = care_waitlist_create($tid, 'Espera Cancelar', '11 7000 3009', [$setId], null, [], 'public', null);
care_cancel_waitlist_by_token($wCancel['token']);
check('cancelar espera por link seguro',
    one('SELECT status FROM waitlist WHERE id = ?', [$wCancel['id']])['status'] === 'cancelled');

echo "== Seña vencida libera y ofrece ==\n";
$slotsJ = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
$slotJ = end($slotsJ)['starts_at'];
$pendingClient = find_or_create_client($tid, 'Seña Vencida', '11 7000 4444');
[$pendingId] = create_appointment($tid, (int)$pendingClient['id'], (int)$pros['Julieta']['id'], [$setId], $slotJ, 'public', null, true);
q('UPDATE appointments SET created_at = ? WHERE id = ?',
    [date('Y-m-d H:i:s', time() - 3 * 3600), $pendingId]);
$wDeposit = care_waitlist_create($tid, 'Espera Seña', '11 7000 4445', [$setId], (int)$pros['Julieta']['id'], [], 'public', null);
care_expire_pending_deposits($tid);
check('seña vencida cancela turno y ofrece hueco',
    one('SELECT status FROM appointments WHERE id = ?', [$pendingId])['status'] === 'cancelled'
    && (int)one("SELECT COUNT(*) c FROM waitlist_offers WHERE tenant_id = ? AND starts_at = ? AND status = 'offered'",
        [$tid, $slotJ])['c'] >= 1);

echo "== No-show y seña reforzada ==\n";
$slotsC = available_slots($tid, [$setId], (int)$pros['Valentina']['id'], 14);
$noShowClient = find_or_create_client($tid, 'Clienta NoShow', '11 7000 5555');
[$nsId] = create_appointment($tid, (int)$noShowClient['id'], (int)$pros['Valentina']['id'], [$setId],
    end($slotsC)['starts_at'], 'panel', (int)$owner['id'], true);
care_mark_no_show($reception, $nsId, 'No vino y no avisó', 1000000);
care_mark_no_show($reception, $nsId, 'Repetido', 1000000);
$nsClient = one('SELECT * FROM clients WHERE id = ?', [$noShowClient['id']]);
check('no-show una sola vez con deuda e historial',
    (int)$nsClient['no_show_count'] === 1 && (int)$nsClient['debt_cents'] === 1000000
    && (int)one("SELECT COUNT(*) c FROM client_risk_events WHERE client_id = ? AND type = 'no_show'",
        [$noShowClient['id']])['c'] === 1);
check('empleada no marca no-show', throws(fn() => care_mark_no_show($julietaUser, $nsId, 'x', 0)));
$slotsC2 = available_slots($tid, [$setId], (int)$pros['Valentina']['id'], 14);
[$ns2Id] = create_appointment($tid, (int)$noShowClient['id'], (int)$pros['Valentina']['id'], [$setId],
    $slotsC2[count($slotsC2) - 2]['starts_at'], 'public', null, true);
$ns2 = one('SELECT * FROM appointments WHERE id = ?', [$ns2Id]);
check('próxima reserva pide seña 100% configurable',
    (int)$ns2['deposit_required_percent'] === 100 && (int)$ns2['deposit_cents'] === (int)$ns2['total_cents']);

echo "== Seguimiento al cobrar y stock ==\n";
$apptRow = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
$sale = create_sale_for_appointment($owner, $apptRow, [], 0, 0, 0);
register_sale_payment($sale, 'cash', (int)$sale['total_due_cents'], 'care-test-pago-' . $sale['id'], (int)$owner['id']);
refresh_sale_totals((int)$sale['id']);
refresh_sale_totals((int)$sale['id']);
$tasks = all('SELECT * FROM followup_tasks WHERE tenant_id = ? AND appointment_id = ?', [$tid, $apptId]);
$kinds = array_map(fn($t) => $t['type'], $tasks);
check('48h + garantía + próximo turno sin duplicar',
    count($tasks) === 3 && in_array('followup_48h', $kinds, true)
    && in_array('guarantee', $kinds, true) && in_array('next_appointment', $kinds, true),
    json_encode($kinds));
$item = one("SELECT * FROM stock_items WHERE tenant_id = ? AND name LIKE 'Adhesivo%'", [$tid]);
care_stock_adjust($reception, (int)$item['id'], -1, 'use', 'Usado en set completo');
check('stock ajuste con motivo y movimiento',
    (int)one('SELECT qty FROM stock_items WHERE id = ?', [$item['id']])['qty'] === (int)$item['qty'] - 1);
check('stock no negativo y motivo obligatorio',
    throws(fn() => care_stock_adjust($owner, (int)$item['id'], -999, 'use', 'x'))
    && throws(fn() => care_stock_adjust($owner, (int)$item['id'], -1, 'use', '')));
check('empleada no ajusta stock',
    throws(fn() => care_stock_adjust($julietaUser, (int)$item['id'], -1, 'use', 'x')));

echo "== Anonimización conserva ventas ==\n";
$saleBefore = one('SELECT * FROM sales WHERE id = ?', [$sale['id']]);
care_anonymize_client($owner, (int)$maria['id'], 'Pedido de la clienta');
$mariaAfter = one('SELECT * FROM clients WHERE id = ?', [$maria['id']]);
$saleAfter = one('SELECT * FROM sales WHERE id = ?', [$sale['id']]);
check('anonimiza datos personales y conserva venta',
    !empty($mariaAfter['anonymized_at']) && empty($mariaAfter['phone'])
    && !care_profile($tid, (int)$maria['id'])
    && $saleAfter && (int)$saleAfter['total_due_cents'] === (int)$saleBefore['total_due_cents']);
check('anonimización auditada',
    (int)one("SELECT COUNT(*) c FROM audit_log WHERE tenant_id = ? AND action = 'client_anonymized' AND entity_id = ?",
        [$tid, (int)$maria['id']])['c'] === 1);
check('recepción no anonimiza', throws(fn() => care_anonymize_client($reception, (int)$ana['id'], 'x')));

echo "\n$pass OK, $fail FAIL\n";
if ($failures) { echo 'Fallaron: ' . implode('; ', $failures) . "\n"; exit(1); }
