<?php
declare(strict_types=1);

// Seed idempotente rebanada 2: 4 formas de pago comparables + movimientos
// de ejemplo rotulados. No toca contraseñas existentes.

function seed_slice2(): void
{
    migrate();
    $tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
    if (!$tenant) return;
    $tid = (int)$tenant['id'];
    $branch = one('SELECT id FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tid]);
    $branchId = $branch['id'] ?? null;

    // Renata alquiler de camilla en el salón 1 (la del salón 2 es otra).
    $renata = one("SELECT * FROM professionals WHERE tenant_id = ? AND name = 'Renata'", [$tid]);
    if (!$renata) {
        q('INSERT INTO professionals (tenant_id,branch_id,name,specialty_public,active,sort) VALUES (?,?,?,?,1,4)',
            [$tid, $branchId, 'Renata', 'Lashista', ]);
        $renata = one('SELECT * FROM professionals WHERE id = ?', [last_id()]);
        for ($d = 1; $d <= 6; $d++) {
            q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end)
               VALUES (?,?,?,?,?,?,?)', [$tid, $renata['id'], $d, '10:00', '18:00', '14:00', '15:00']);
        }
        // Que haga mantenimiento para poder cobrarle un turno de ejemplo.
        $svc = one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Mantenimiento'", [$tid]);
        if ($svc) {
            q('INSERT INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)',
                [$tid, $svc['id'], $renata['id']]);
        }
    }
    $renataUser = one("SELECT id FROM users WHERE email = 'renata@estudio-ejemplo.test'");
    if (!$renataUser) {
        $fixed = env('LASHITA_SEED_PASSWORD');
        $pass = $fixed ?: bin2hex(random_bytes(6));
        q('INSERT INTO users (tenant_id,branch_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$tid, $branchId, $renata['id'], 'Renata', 'renata@estudio-ejemplo.test',
             password_hash($pass, PASSWORD_DEFAULT), 'employee', 1, $fixed ? 0 : 1, now_str()]);
    }

    $pros = [];
    foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = (int)$p['id'];
    $monthStart = date('Y-m-01');
    $midMonth = date('Y-m-16');
    $agreements = [
        // Valentina porcentaje, Julieta fijo desde mitad de mes (prorrateo),
        // Camila mixto, Renata alquiler de camilla.
        ['Valentina', 'percent', 4000, 1000, 0, 0, 'monthly', 5, $monthStart, 'salon'],
        ['Julieta', 'fixed', 0, 0, 62000000, 0, 'monthly', 5, $midMonth, 'salon'],
        ['Camila', 'mixed', 2000, 1000, 30000000, 0, 'biweekly', 5, $monthStart, 'salon'],
        ['Renata', 'rent', 0, 0, 0, 18000000, 'monthly', 10, $monthStart, 'employee'],
    ];
    $owner = one("SELECT id FROM users WHERE tenant_id = ? AND role = 'owner' ORDER BY id LIMIT 1", [$tid]);
    foreach ($agreements as [$name, $type, $sp, $pp, $fixedC, $rentC, $period, $payDay, $from, $supplies]) {
        if (!isset($pros[$name])) continue;
        $exists = one('SELECT id FROM agreements WHERE tenant_id = ? AND professional_id = ? AND valid_from = ? AND type = ?',
            [$tid, $pros[$name], $from, $type]);
        if ($exists) continue;
        q('INSERT INTO agreements (tenant_id,professional_id,type,service_percent_bp,product_percent_bp,
           fixed_cents,rent_cents,period,pay_day,valid_from,valid_to,supplies_by,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tid, $pros[$name], $type, $sp, $pp, $fixedC, $rentC, $period, $payDay, $from, null,
             $supplies, $owner['id'] ?? null, now_str()]);
    }

    // Caja de hoy abierta con fondo de ejemplo.
    cash_session_for($tid, date('Y-m-d'), true, $owner['id'] ?? null, 2000000);

    // Movimientos de ejemplo idempotentes: gasto, adelanto, bono.
    $today = date('Y-m-d');
    add_cash_movement($tid, $today, 'out', 'expense', 'cash', 850000, 'Insumos',
        'Gasto de ejemplo: adhesivo y parches', null, null, 'seed-expense-1', $owner['id'] ?? null);
    if (isset($pros['Camila']) && $owner) {
        $ownerUser = one('SELECT * FROM users WHERE id = ?', [$owner['id']]);
        register_team_payment($ownerUser, $pros['Camila'], 'advance', 5000000, 'transfer', $today,
            'Adelanto de ejemplo', 'seed-advance-camila-1');
        add_ledger($tid, $pros['Camila'], $today, 'bonus', 2000000, null, null, null,
            'Bono de ejemplo por re-reserva', 'seed-bonus-camila-1', (int)$owner['id']);
    }
    // Ausencia de ejemplo de Julieta (afecta prorrateo del fijo).
    if (isset($pros['Julieta'])) {
        $absDate = date('Y-m-d', strtotime($midMonth . ' +2 days'));
        if ((int)date('w', strtotime($absDate)) === 0) $absDate = date('Y-m-d', strtotime($absDate . ' +1 day'));
        $exists = one('SELECT id FROM attendance WHERE tenant_id = ? AND professional_id = ? AND work_date = ?',
            [$tid, $pros['Julieta'], $absDate]);
        if (!$exists) {
            q('INSERT INTO attendance (tenant_id,professional_id,work_date,status,note,created_by,created_at)
               VALUES (?,?,?,?,?,?,?)',
                [$tid, $pros['Julieta'], $absDate, 'absent', 'Ausencia de ejemplo', $owner['id'] ?? null, now_str()]);
        }
    }
}
