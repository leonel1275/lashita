<?php
declare(strict_types=1);

// Seed idempotente rebanada 3: ficha/consentimiento/espera/stock de ejemplo.
// No toca contraseñas ni datos reales; todo rotulado como ejemplo en staging.

function seed_slice3(): void
{
    migrate();
    $tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
    if (!$tenant) return;
    $tid = (int)$tenant['id'];
    $owner = one("SELECT * FROM users WHERE tenant_id = ? AND role = 'owner' ORDER BY id LIMIT 1", [$tid]);
    if (!$owner) return;

    // Ciclos de mantenimiento para próximo turno sugerido.
    foreach ([
        'Set completo de pestañas' => 21,
        'Mantenimiento' => 21,
        'Lifting de pestañas' => 42,
        'Perfilado de cejas' => 28,
    ] as $name => $days) {
        q('UPDATE services SET maintenance_cycle_days = ?
           WHERE tenant_id = ? AND name = ? AND maintenance_cycle_days = 0',
            [$days, $tid, $name]);
    }
    q('UPDATE salon_settings SET no_show_threshold = 1, no_show_deposit_percent = 100,
       followup_hours = 48, guarantee_days = 7 WHERE tenant_id = ?', [$tid]);

    care_ensure_consent_templates($tid, (int)$owner['id']);

    $maria = find_or_create_client($tid, 'María C.', '11 5555 0001');
    if (empty($maria['anonymized_at'])) {
        q("UPDATE clients SET allergy = 'Látex', notes_visible = 'Prefiere volumen natural (ejemplo)'
           WHERE id = ? AND tenant_id = ?", [$maria['id'], $tid]);
        if (!care_profile($tid, (int)$maria['id'])) {
            care_save_profile($owner, (int)$maria['id'], [
                'lash_set' => 'Volumen ruso suave (ejemplo)',
                'lash_curl' => 'D', 'lash_length' => '8-12 mm',
                'lash_thickness' => '0.07', 'lash_mapping' => 'Ojo de gato suave (ejemplo)',
                'lash_adhesive' => 'Adhesivo ejemplo A', 'maintenance_days' => 21,
                'hair_formula' => 'Ejemplo: 7.1 + 7.0', 'hair_tones' => 'Rubio ceniza (ejemplo)',
                'hair_proportions' => '1:1,5 (ejemplo)', 'hair_developer' => '20 vol (ejemplo)',
                'hair_processing_min' => 35,
                'notes_visible' => 'Prefiere volumen natural (ejemplo)',
                'notes_internal' => 'Nota interna de ejemplo: solo dueña.',
            ]);
        }
        $visitExists = one("SELECT id FROM client_visits
                            WHERE tenant_id = ? AND client_id = ? AND service_label LIKE '%ejemplo%'",
            [$tid, $maria['id']]);
        if (!$visitExists) {
            $valentina = one("SELECT id FROM professionals WHERE tenant_id = ? AND name = 'Valentina'", [$tid]);
            care_add_visit($owner, (int)$maria['id'], [
                'professional_id' => $valentina['id'] ?? null,
                'service_label' => 'Set completo de pestañas (ejemplo)',
                'visit_at' => date('Y-m-d H:i:s', strtotime('-21 days 11:00')),
                'lash_set' => 'Volumen ruso suave (ejemplo)', 'lash_curl' => 'D',
                'lash_length' => '8-12 mm', 'lash_thickness' => '0.07',
                'lash_mapping' => 'Ojo de gato suave (ejemplo)',
                'lash_adhesive' => 'Adhesivo ejemplo A',
                'products_used' => 'Adhesivo ejemplo A; parches sin látex (ejemplo)',
                'notes_visible' => 'Sin molestias al terminar (ejemplo)',
                'notes_internal' => 'Nota interna de ejemplo: solo dueña.',
                'maintenance_days' => 21,
            ]);
        }
        foreach (['treatment', 'patch_test', 'photo'] as $kind) {
            if (!care_latest_consent($tid, (int)$maria['id'], $kind)) {
                care_record_consent($tid, (int)$maria['id'], $kind, 'accepted',
                    'seed_staging', null,
                    $kind === 'patch_test' ? 'accepted' : null, (int)$owner['id']);
            }
        }
    }

    // Turno futuro de ejemplo María con Julieta: la empleada de staging
    // puede abrir su ficha (solo sus clientas de turno).
    $julietaSeed = one("SELECT id FROM professionals WHERE tenant_id = ? AND name = 'Julieta'", [$tid]);
    $setSeed = one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid]);
    if ($julietaSeed && $setSeed && empty($maria['anonymized_at'])) {
        $future = one("SELECT id FROM appointments
                       WHERE tenant_id = ? AND client_id = ? AND professional_id = ?
                         AND status IN ('pending_deposit','confirmed') AND starts_at > ?",
            [$tid, $maria['id'], $julietaSeed['id'], now_str()]);
        if (!$future) {
            $slots = available_slots($tid, [(int)$setSeed['id']], (int)$julietaSeed['id'], 7);
            if ($slots) {
                try {
                    create_appointment($tid, (int)$maria['id'], (int)$julietaSeed['id'],
                        [(int)$setSeed['id']], $slots[0]['starts_at'], 'panel',
                        (int)$owner['id'], true);
                } catch (DomainException) { /* hueco ocupado: no rompe el seed */ }
            }
        }
    }

    // Ana con historial de ejemplo para probar seña reforzada sin exponerlo público.
    $ana = find_or_create_client($tid, 'Ana R.', '11 5555 0002');
    if (empty($ana['anonymized_at'])) {
        $risk = one("SELECT id FROM client_risk_events
                     WHERE tenant_id = ? AND client_id = ? AND type = 'seed_example'", [$tid, $ana['id']]);
        if (!$risk) {
            q('UPDATE clients SET no_show_count = CASE WHEN no_show_count < 1 THEN 1 ELSE no_show_count END WHERE id = ? AND tenant_id = ?',
                [$ana['id'], $tid]);
            q('INSERT INTO client_risk_events
               (tenant_id,client_id,appointment_id,type,amount_cents,reason,created_by,created_at)
               VALUES (?,?,NULL,?,?,?,?,?)',
                [$tid, $ana['id'], 'seed_example', 0,
                 'Historial de ejemplo para probar seña 100%', (int)$owner['id'], now_str()]);
        }
    }

    // Lista de espera de ejemplo: dos personas, orden justo por llegada.
    $set = one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid]);
    $julieta = one("SELECT id FROM professionals WHERE tenant_id = ? AND name = 'Julieta'", [$tid]);
    if ($set) {
        foreach ([
            ['Espera Ejemplo Uno', '11 5555 0101', null],
            ['Espera Ejemplo Dos', '11 5555 0102', $julieta['id'] ?? null],
        ] as [$name, $phone, $professionalId]) {
            $exists = one('SELECT id FROM waitlist WHERE tenant_id = ? AND phone = ? AND status IN (\'waiting\',\'offered\')',
                [$tid, $phone]);
            if (!$exists) {
                care_waitlist_create($tid, $name, $phone, [(int)$set['id']],
                    $professionalId ? (int)$professionalId : null,
                    ['weekdays' => [1, 2, 3, 4, 5, 6], 'time_from' => '10:00', 'time_to' => '18:00',
                     'notes' => 'Ejemplo de staging'],
                    'panel', (int)$owner['id']);
            }
        }
    }

    // Stock simple de insumos caros.
    foreach ([
        ['Adhesivo de pestañas (ejemplo)', 'use', 'frasco', 2, 2],
        ['Pestañas volumen 0.07 (ejemplo)', 'use', 'caja', 6, 2],
        ['Sérum de pestañas (ejemplo)', 'sale', 'unidad', 4, 2],
        ['Tintura 7.1 (ejemplo)', 'use', 'tubo', 1, 2],
    ] as [$name, $kind, $unit, $qty, $minQty]) {
        $exists = one('SELECT id FROM stock_items WHERE tenant_id = ? AND name = ?', [$tid, $name]);
        if (!$exists) care_stock_create($owner, $name, $kind, $unit, $qty, $minQty);
    }
}
