<?php
declare(strict_types=1);
// Tests de motor de reserva contra SQLite temporal (sin HTTP).
$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-booking-' . getmypid() . '.sqlite';
@unlink($dbFile);
putenv('LASHITA_DB_DSN=sqlite:' . $dbFile);
putenv('LASHITA_SEED_PASSWORD=clave-de-test-123');
$_ENV['LASHITA_DB_DSN'] = 'sqlite:' . $dbFile;
exec(PHP_BINARY . ' ' . escapeshellarg($root . '/bin/seed.php') . ' > /dev/null');
require $root . '/src/bootstrap.php';
require $root . '/src/booking.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    echo ($ok ? "  OK  " : "FAIL  ") . $name . "\n";
    $ok ? $pass++ : $fail++;
}

$t1 = (int)one("SELECT id FROM tenants WHERE slug='estudio-ejemplo'")['id'];
$set = (int)one("SELECT id FROM services WHERE tenant_id=? AND name='Set completo de pestañas'", [$t1])['id'];
$perfilado = (int)one("SELECT id FROM services WHERE tenant_id=? AND name='Perfilado de cejas'", [$t1])['id'];
$valentina = (int)one("SELECT id FROM professionals WHERE tenant_id=? AND name='Valentina'", [$t1])['id'];
$julieta = (int)one("SELECT id FROM professionals WHERE tenant_id=? AND name='Julieta'", [$t1])['id'];
$camila = (int)one("SELECT id FROM professionals WHERE tenant_id=? AND name='Camila'", [$t1])['id'];

// Ventana 7 días: ningún slot fuera de la ventana.
$slots = available_slots($t1, [$set], null, 7);
$limit = date('Y-m-d', strtotime('+7 days'));
check('slots dentro de ventana 7 días', $slots && max(array_column($slots, 'starts_at')) < $limit);
check('horario más cercano es el primero', $slots[0]['starts_at'] === min(array_column($slots, 'starts_at')));

// Preferencia: solo slots de la elegida.
$pref = available_slots($t1, [$set], $julieta, 7);
check('preferencia filtra profesional', $pref && array_unique(array_column($pref, 'professional_id')) === [$julieta]);

// Multi-servicio: solo quien hace ambos (Julieta), duración sumada.
$multi = professionals_for_services($t1, [$set, $perfilado]);
check('multi-servicio solo profesional compatible', array_map(fn($p) => (int)$p['id'], $multi) === [$julieta]);
$calc = total_block_minutes($t1, services_by_ids($t1, [$set, $perfilado]), $julieta);
check('multi-servicio suma duración+preparación', $calc['block_min'] === 120 + 15 + 30 + 5);
check('multi-servicio suma precio y seña', $calc['total_cents'] === 4500000 + 900000 && $calc['deposit_cents'] === 2700000);

// Camilla llena: con 1 recurso, un turno bloquea a otra profesional libre.
q('UPDATE salon_settings SET resources_count = 1 WHERE tenant_id = ?', [$t1]);
$slot = available_slots($t1, [$set], $valentina, 7)[0];
$client = find_or_create_client($t1, 'Clienta Camilla', '11 7000 0001');
create_appointment($t1, (int)$client['id'], $valentina, [$set], $slot['starts_at'], 'internal', null, true);
$blockEnd = date('Y-m-d H:i:s', strtotime($slot['starts_at']) + 135 * 60);
check('camilla llena bloquea a otra profesional', !slot_is_free($t1, $julieta, $slot['starts_at'], $blockEnd));
q('UPDATE salon_settings SET resources_count = 2 WHERE tenant_id = ?', [$t1]);
check('con 2 camillas la otra profesional sí puede', slot_is_free($t1, $julieta, $slot['starts_at'], $blockEnd));

// Solapamiento misma profesional.
check('misma profesional solapada bloqueada', !slot_is_free($t1, $valentina, $slot['starts_at'], $blockEnd));

// Cambiar duración no mueve turnos ya reservados.
$appt = one('SELECT * FROM appointments WHERE tenant_id=? AND professional_id=? ORDER BY id DESC LIMIT 1', [$t1, $valentina]);
q('UPDATE services SET duration_min = 180 WHERE id = ?', [$set]);
$after = one('SELECT * FROM appointments WHERE id = ?', [$appt['id']]);
check('cambiar duración no mueve el turno', $after['starts_at'] === $appt['starts_at'] && $after['block_ends_at'] === $appt['block_ends_at']);
q('UPDATE services SET duration_min = 120 WHERE id = ?', [$set]);

// Descanso y apertura: 14:30 cae en descanso; domingo cerrado.
$monday = date('Y-m-d', strtotime('next monday'));
check('descanso bloquea', !slot_is_free($t1, $valentina, "$monday 14:30:00", "$monday 15:30:00"));
$sunday = date('Y-m-d', strtotime('next sunday'));
check('domingo cerrado bloquea', !slot_is_free($t1, $valentina, "$sunday 11:00:00", "$sunday 12:00:00"));

// Aislamiento: servicios del otro salón no se mezclan.
$t2 = (int)one("SELECT id FROM tenants WHERE slug='salon-otro'")['id'];
check('servicios aislados por tenant', count(services_by_ids($t1, [$set])) === 1 && count(services_by_ids($t2, [$set])) === 0);

echo "\nResultado motor: $pass OK, $fail FAIL\n";
@unlink($dbFile);
exit($fail ? 1 : 0);
