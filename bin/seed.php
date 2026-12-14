<?php
declare(strict_types=1);

// Seed de staging: 2 salones para probar aislamiento. Datos de ejemplo.
// Claves: si LASHITA_SEED_PASSWORD está seteada se usa esa (tests); si no,
// se genera una temporal por usuaria y se imprime UNA vez por stdout.
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/seed_slice2.php';
require $root . '/src/seed_slice3.php';

migrate();

$fixed = env('LASHITA_SEED_PASSWORD');
$credentials = [];

function seed_user(int $tenantId, ?int $branchId, ?int $professionalId, string $name, string $email, string $role): void
{
    global $fixed, $credentials;
    $pass = $fixed ?: bin2hex(random_bytes(6));
    $existing = one('SELECT id FROM users WHERE email = ?', [$email]);
    if ($existing) {
        q('UPDATE users SET password_hash = ?, must_change_password = ?, active = 1 WHERE id = ?',
            [password_hash($pass, PASSWORD_DEFAULT), $fixed ? 0 : 1, $existing['id']]);
    } else {
        q('INSERT INTO users (tenant_id,branch_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $branchId, $professionalId, $name, $email, password_hash($pass, PASSWORD_DEFAULT),
             $role, 1, $fixed ? 0 : 1, now_str()]);
    }
    $credentials[] = ['email' => $email, 'role' => $role, 'password' => $pass];
}

function seed_salon(string $slug, string $name, array $opts): array
{
    $tenant = one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
    if (!$tenant) {
        q('INSERT INTO tenants (slug,name,status,created_at) VALUES (?,?,?,?)', [$slug, $name, 'active', now_str()]);
        $tenant = one('SELECT * FROM tenants WHERE id = ?', [last_id()]);
    }
    $tid = (int)$tenant['id'];
    $branch = one('SELECT * FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tid]);
    if (!$branch) {
        q('INSERT INTO branches (tenant_id,name) VALUES (?,?)', [$tid, 'Sucursal principal']);
        $branch = one('SELECT * FROM branches WHERE id = ?', [last_id()]);
    }
    salon_settings($tid);
    q('UPDATE salon_settings SET booking_window_days = 7, allow_next_week = 0, deposit_percent = 50,
       cancel_hours = 24, resources_count = ?, resource_name = ?, policy_text = ? WHERE tenant_id = ?',
        [$opts['resources'], 'camillas',
         'Seña del 50% para confirmar. Cancelás hasta 24 h antes y la seña queda como crédito. '
         . 'Con menos de 24 h o si no venís, la seña se pierde. Si cancela el salón, devolución completa.',
         $tid]);
    for ($d = 0; $d <= 6; $d++) {
        $closed = ($d === 0) ? 1 : 0;
        if (opening_for($tid, $d)) {
            q('UPDATE opening_hours SET opens=?,closes=?,closed=? WHERE tenant_id=? AND weekday=?',
                ['10:00', '18:00', $closed, $tid, $d]);
        } else {
            q('INSERT INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,?)',
                [$tid, $d, '10:00', '18:00', $closed]);
        }
    }
    return [$tid, (int)$branch['id']];
}

function seed_professional(int $tid, int $branchId, string $name, string $specialty, array $days, string $start, string $end, int $sort): int
{
    $pro = one('SELECT * FROM professionals WHERE tenant_id = ? AND name = ?', [$tid, $name]);
    if (!$pro) {
        q('INSERT INTO professionals (tenant_id,branch_id,name,specialty_public,active,sort) VALUES (?,?,?,?,1,?)',
            [$tid, $branchId, $name, $specialty, $sort]);
        $pro = one('SELECT * FROM professionals WHERE id = ?', [last_id()]);
    }
    $pid = (int)$pro['id'];
    q('DELETE FROM professional_hours WHERE professional_id = ? AND tenant_id = ?', [$pid, $tid]);
    foreach ($days as $d) {
        q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end)
           VALUES (?,?,?,?,?,?,?)', [$tid, $pid, $d, $start, $end, '14:00', '15:00']);
    }
    return $pid;
}

function seed_service(int $tid, string $category, string $name, string $desc, int $price, int $duration, int $prep, array $proIds, int $sort): int
{
    $cat = one('SELECT * FROM categories WHERE tenant_id = ? AND name = ?', [$tid, $category]);
    if (!$cat) {
        q('INSERT INTO categories (tenant_id,name,tagline,sort,active) VALUES (?,?,?,?,1)',
            [$tid, $category, 'Resultados que se ven', $sort]);
        $cat = one('SELECT * FROM categories WHERE id = ?', [last_id()]);
    }
    $svc = one('SELECT * FROM services WHERE tenant_id = ? AND name = ?', [$tid, $name]);
    if (!$svc) {
        q('INSERT INTO services (tenant_id,category_id,name,description,price_cents,duration_min,prep_min,sort,active)
           VALUES (?,?,?,?,?,?,?,?,1)',
            [$tid, $cat['id'], $name, $desc, $price, $duration, $prep, $sort]);
        $svc = one('SELECT * FROM services WHERE id = ?', [last_id()]);
    }
    foreach ($proIds as $pid) {
        $exists = one('SELECT 1 AS x FROM service_professionals WHERE service_id = ? AND professional_id = ?', [$svc['id'], $pid]);
        if (!$exists) q('INSERT INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)',
            [$tid, $svc['id'], $pid]);
    }
    return (int)$svc['id'];
}

// --- Salón 1: Estudio Ejemplo ---
[$t1, $b1] = seed_salon('estudio-ejemplo', 'Estudio Ejemplo', ['resources' => 2]);
$valentina = seed_professional($t1, $b1, 'Valentina', 'Lashista · dueña', [1, 2, 3, 4, 5, 6], '10:00', '18:00', 1);
$julieta = seed_professional($t1, $b1, 'Julieta', 'Lashista', [1, 2, 3, 4, 5], '10:00', '18:00', 2);
$camila = seed_professional($t1, $b1, 'Camila', 'Cejas y lifting', [2, 3, 4, 5, 6], '11:00', '18:00', 3);

seed_service($t1, 'Pestañas', 'Set completo de pestañas', 'Volumen a medida según tu ojo.', 4500000, 120, 15, [$valentina, $julieta], 1);
seed_service($t1, 'Pestañas', 'Mantenimiento', 'Relleno a los 14/21 días.', 2800000, 60, 10, [$valentina, $julieta], 2);
seed_service($t1, 'Pestañas', 'Lifting de pestañas', 'Curvatura natural sin extensiones.', 2200000, 60, 10, [$valentina, $camila], 3);
seed_service($t1, 'Cejas', 'Perfilado de cejas', 'Diseño según tu rostro.', 900000, 30, 5, [$julieta, $camila], 4);

seed_user($t1, $b1, $valentina, 'Valentina (dueña)', 'duena@estudio-ejemplo.test', 'owner');
seed_user($t1, $b1, null, 'Recepción', 'recepcion@estudio-ejemplo.test', 'reception');
seed_user($t1, $b1, $julieta, 'Julieta', 'julieta@estudio-ejemplo.test', 'employee');
seed_user($t1, $b1, $camila, 'Camila', 'camila@estudio-ejemplo.test', 'employee');

// Clientas y turnos de ejemplo en los próximos días hábiles.
$clients = [];
foreach ([['María C.', '11 5555 0001', 'Látex'], ['Ana R.', '11 5555 0002', null], ['Sofía L.', '11 5555 0003', null]] as [$n, $p, $al]) {
    $c = find_or_create_client($t1, $n, $p);
    if ($al) q('UPDATE clients SET allergy = ? WHERE id = ?', [$al, $c['id']]);
    $clients[] = (int)$c['id'];
}
$setCompleto = (int)one('SELECT id FROM services WHERE tenant_id = ? AND name = ?', [$t1, 'Set completo de pestañas'])['id'];
$slots = available_slots($t1, [$setCompleto], $valentina, 7);
if ($slots) {
    try {
        create_appointment($t1, $clients[0], $valentina, [$setCompleto], $slots[0]['starts_at'], 'internal', null, true);
    } catch (DomainException) { /* ya existe de una corrida anterior */ }
}

// --- Salón 2: para probar aislamiento entre tenants ---
[$t2, $b2] = seed_salon('salon-otro', 'Salón Otro (ejemplo)', ['resources' => 1]);
$renata = seed_professional($t2, $b2, 'Renata', 'Lashista', [1, 2, 3, 4, 5, 6], '10:00', '18:00', 1);
seed_service($t2, 'Pestañas', 'Set completo de pestañas', 'Otro salón, otros datos.', 5000000, 120, 15, [$renata], 1);
seed_user($t2, $b2, $renata, 'Renata (dueña)', 'duena@salon-otro.test', 'owner');
find_or_create_client($t2, 'Clienta De Otro Salón', '11 5555 9999');

seed_slice2();
seed_slice3();

echo json_encode(['ok' => true, 'credentials' => $credentials], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
