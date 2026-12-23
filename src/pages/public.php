<?php
declare(strict_types=1);

// Precio 0 = no publicado: nunca mostrar $0 como si fuera gratis.
function price_label(int $cents, bool $from = false): string
{
    return $cents > 0 ? ($from ? 'desde ' : '') . money($cents) : 'Precio a consultar';
}

function tenant_by_slug(string $slug): ?array
{
    return one("SELECT * FROM tenants WHERE slug = ? AND status = 'active'", [$slug]);
}

function page_public_booking(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) {
        $any = one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
        if ($any) {
            http_response_code(503);
            layout('Reservas pausadas', '<div class="card"><h1>' . e($any['name']) . '</h1>'
                . '<p>Las reservas online están pausadas por el momento. '
                . 'Comunicate directamente con el salón.</p></div>', null, true);
            return;
        }
        http_response_code(404); layout('No encontrado', '<div class="card"><h1>Salón no encontrado</h1></div>'); return;
    }
    $tenantId = (int)$tenant['id'];
    care_expire_pending_deposits($tenantId);
    $settings = salon_settings($tenantId);
    $window = (int)$settings['booking_window_days'];
    $offset = (isset($_GET['semana']) && (int)$settings['allow_next_week'] === 1) ? $window : 0;

    $categories = all('SELECT * FROM categories WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $services = all('SELECT * FROM services WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $selected = array_map('intval', $_GET['servicios'] ?? []);
    $preferred = (int)($_GET['profesional'] ?? 0) ?: null;

    $body = page_title($tenant['name'], 'Reservá tu turno. Disponibilidad de los próximos ' . $window . ' días'
        . ($window === 7 ? ' · 1 semana' : '') . '.');

    // Paso 1: servicios por categoría.
    $body .= '<form method="get" action="/r/' . e($slug) . '">';
    foreach ($categories as $cat) {
        $catServices = array_filter($services, fn($s) => (int)$s['category_id'] === (int)$cat['id']);
        if (!$catServices) continue;
        $body .= '<h2>' . e($cat['name']) . '</h2>';
        if ($cat['tagline']) $body .= '<p class="sub">' . e($cat['tagline']) . '</p>';
        foreach ($catServices as $s) {
            $pct = $s['deposit_percent'] !== null ? (int)$s['deposit_percent'] : (int)$settings['deposit_percent'];
            $thumb = $s['image_path']
                ? '<div class="thumb"><img src="' . e($s['image_path']) . '" alt=""></div>'
                : '<div class="thumb">' . e(mb_substr($s['name'], 0, 1)) . '</div>';
            $body .= '<div class="card svc">' . $thumb . '<div style="flex:1">'
                . '<strong>' . e($s['name']) . '</strong>'
                . '<div class="muted">' . e($s['description'] ?? '') . '</div>'
                . '<div><span class="price">' . price_label((int)$s['price_cents'], (bool)$s['price_from']) . '</span>'
                . ' · ' . (int)$s['duration_min'] . ' min'
                . ((int)$s['price_cents'] > 0 && $pct > 0 ? ' · seña ' . $pct . '%' : ' · sin seña online')
                . ' · cancelás hasta ' . (int)$settings['cancel_hours'] . ' h antes</div>'
                . '<label class="check"><input type="checkbox" name="servicios[]" value="' . (int)$s['id'] . '"'
                . (in_array((int)$s['id'], $selected, true) ? ' checked' : '') . '> Quiero este servicio</label>'
                . '</div></div>' . catalog_service_html($tenantId, $s);
        }
    }

    if ($selected) {
        $pros = professionals_for_services($tenantId, $selected);
        $body .= '<div class="card"><label>¿Con quién?</label>'
            . '<label class="check"><input type="radio" name="profesional" value="0"'
            . (!$preferred ? ' checked' : '') . '> Sin preferencia · primera disponible</label>';
        foreach ($pros as $p) {
            $body .= '<label class="check"><input type="radio" name="profesional" value="' . (int)$p['id'] . '"'
                . ($preferred === (int)$p['id'] ? ' checked' : '') . '> ' . e($p['name'])
                . ' · ' . e($p['specialty_public'] ?? '') . '</label>';
        }
        if (!$pros) $body .= '<p class="flash error">Ninguna profesional hace esa combinación. Elegí un solo servicio.</p>';
        $body .= '<p><button class="btn block" type="submit">Ver horarios libres</button></p></div>';
    } else {
        $body .= '<p><button class="btn block" type="submit">Ver horarios libres</button></p>';
    }
    $body .= '</form>';

    // Paso 2: horarios + datos.
    if ($selected && professionals_for_services($tenantId, $selected)) {
        $slots = available_slots($tenantId, $selected, $preferred, $window, $offset);
        $chosenServices = services_by_ids($tenantId, $selected);
        $total = array_sum(array_map(fn($s) => (int)$s['price_cents'], $chosenServices));
        $body .= '<h2>Horarios libres</h2>';
        if ($slots) {
            $nearest = $slots[0];
            $body .= '<div class="card policy"><strong>Horario más cercano:</strong> '
                . e(fmt_dt($nearest['starts_at'])) . ' con ' . e($nearest['professional_name']) . '</div>';
            if ($preferred) {
                $alt = available_slots($tenantId, $selected, null, $window, $offset);
                if ($alt && $alt[0]['starts_at'] < $nearest['starts_at']) {
                    $body .= '<p class="muted">Antes hay lugar con ' . e($alt[0]['professional_name'])
                        . ' el ' . e(fmt_dt($alt[0]['starts_at'])) . ', solo si querés cambiar.</p>';
                }
            }
            $body .= '<form method="post" action="/r/' . e($slug) . '/reservar">' . csrf_field();
            foreach ($selected as $sid) $body .= '<input type="hidden" name="servicios[]" value="' . $sid . '">';
            $body .= '<div class="slotgrid">';
            foreach (array_slice($slots, 0, 60) as $i => $slot) {
                $value = $slot['starts_at'] . '|' . $slot['professional_id'];
                $body .= '<label class="slot' . ($i === 0 ? ' nearest' : '') . '">'
                    . '<input type="radio" name="slot" value="' . e($value) . '"' . ($i === 0 ? ' checked' : '') . '> '
                    . '<strong>' . e(fmt_dt($slot['starts_at'])) . '</strong>'
                    . '<div class="muted">con ' . e($slot['professional_name']) . '</div>'
                    . ($i === 0 ? '<span class="badge">Más cercano</span>' : '') . '</label>';
            }
            $body .= '</div>'
                . '<div class="card"><p>Total <span class="price">' . price_label($total) . '</span>'
                . ($total > 0
                    ? ' · la seña se paga al salón. En algunos casos puede pedirse el 100%.'
                    : ' · el salón confirma el precio antes del turno, sin cobro online.') . '</p>'
                . '<label>Tu nombre<input name="name" required></label>'
                . '<label>Tu teléfono (WhatsApp)<input name="phone" required></label>'
                . '<div class="policy">' . e($settings['policy_text'] ?? '') . '</div>'
                . '<label class="check"><input type="checkbox" name="policy" value="1" required> '
                . 'Acepto la política de seña y cancelación.</label>'
                . '<p class="muted">Si tenés crédito a favor, lo ves y lo aplicás desde tu '
                . 'link seguro después de reservar. Por seguridad no se aplica solo '
                . 'con tu número de teléfono.</p>'
                . '<label class="check"><input type="checkbox" name="whatsapp" value="1"> '
                . 'Quiero recibir confirmación y recordatorios de mi turno por WhatsApp. '
                . 'Puedo darme de baja respondiendo BAJA.</label>'
                . '<label class="check"><input type="checkbox" name="whatsapp_cuidado" value="1"> '
                . 'Quiero recibir seguimiento y aviso de mantenimiento de mi servicio por WhatsApp.</label>'
                . '<label class="check"><input type="checkbox" name="whatsapp_promos" value="1"> '
                . 'Quiero recibir promociones del salón por WhatsApp.</label>'
                . '<p><button class="btn gold block" type="submit">Reservar turno</button></p></div></form>';
        } else {
            $body .= '<div class="card"><p>No hay huecos en los próximos ' . $window . ' días para esa elección.</p>';
            if ((int)$settings['allow_next_week'] === 1 && $offset === 0) {
                $qs = http_build_query(['servicios' => $selected, 'profesional' => $preferred ?? 0, 'semana' => 1]);
                $body .= '<p><a class="btn secondary" href="/r/' . e($slug) . '?' . e($qs) . '">Ver semana siguiente</a></p>';
            }
            $body .= '<form method="post" action="/r/' . e($slug) . '/espera">' . csrf_field();
            foreach ($selected as $sid) {
                $body .= '<input type="hidden" name="servicios[]" value="' . (int)$sid . '">';
            }
            $body .= '<input type="hidden" name="professional_id" value="' . (int)($preferred ?? 0) . '">'
                . '<label>Tu nombre<input name="name" required></label>'
                . '<label>Tu teléfono (WhatsApp)<input name="phone" required></label>'
                . '<label>Días que podés</label><div class="row">';
            foreach ([1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb'] as $d => $label) {
                $body .= '<label class="check"><input type="checkbox" name="weekdays[]" value="' . $d . '"> ' . $label . '</label>';
            }
            $body .= '</div><div class="row">'
                . '<label>Desde hora<input type="time" name="time_from"></label>'
                . '<label>Hasta hora<input type="time" name="time_to"></label></div>'
                . '<label class="check"><input type="checkbox" name="whatsapp" value="1"> '
                . 'Avisame por WhatsApp si se libera un hueco. Puedo responder BAJA.</label>'
                . '<p class="muted">Si se libera un hueco compatible, te lo ofrecemos por 30 minutos.</p>'
                . '<p><button class="btn block" type="submit">Anotarme en lista de espera</button></p></form></div>';
        }
    }
    layout('Reservar · ' . $tenant['name'], $body, null, true);
}

function action_public_book(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) { http_response_code(404); exit('Salón no encontrado'); }
    csrf_check();
    if (empty($_POST['policy'])) {
        flash('Tenés que aceptar la política de seña y cancelación.', 'error');
        redirect('/r/' . $slug);
    }
    [$start, $pid] = array_pad(explode('|', $_POST['slot'] ?? ''), 2, '0');
    try {
        $client = find_or_create_client((int)$tenant['id'], trim($_POST['name'] ?? ''), trim($_POST['phone'] ?? ''));
        // Historial de riesgo: seña 100% sin revelar faltas/deuda. En esta rebanada
        // el turno queda pendiente de seña simulada; el % real lo aplica MercadoPago.
        [$apptId, $token] = create_appointment((int)$tenant['id'], (int)$client['id'], (int)$pid,
            array_map('intval', $_POST['servicios'] ?? []), $start, 'public', null, true);
        audit((int)$tenant['id'], null, 'public_booking', 'appointment', $apptId);
        // Rebanada 5 (fake): consentimiento WhatsApp + link de seña simulado.
        // Nada cobra ni se envía de verdad en staging.
        try {
            $waCategories = [];
            if (!empty($_POST['whatsapp'])) $waCategories[] = 'transactional';
            if (!empty($_POST['whatsapp_cuidado'])) $waCategories[] = 'care';
            if (!empty($_POST['whatsapp_promos'])) $waCategories[] = 'marketing';
            if ($waCategories) {
                wa_set_opt_ins((int)$tenant['id'], (int)$client['id'], trim($_POST['phone'] ?? ''),
                    $waCategories, 'reserva_publica');
            }
            $appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
            // Crédito: nunca se aplica por solo tipear un teléfono. La clienta
            // lo ve y lo aplica desde su link seguro /t/{token}.
            $depositRemaining = $appt
                ? max(0, (int)$appt['deposit_cents'] - (int)$appt['deposit_paid_cents']) : 0;
            if ($appt && $depositRemaining > 0 && $appt['status'] === 'pending_deposit') {
                $intent = mp_create_intent((int)$tenant['id'], 'deposit', $apptId, null,
                    $depositRemaining, null, 120);
                wa_enqueue_for_appointment($apptId, 'link_cobro', [
                    'detalle' => money($depositRemaining),
                    'extra' => $intent['init_point'],
                ], 'wa-deposit-link-appt-' . $apptId);
            } elseif ($appt && $appt['status'] === 'confirmed') {
                wa_enqueue_for_appointment($apptId, 'confirmacion_turno', [],
                    'wa-confirm-appt-' . $apptId);
            }
        } catch (Throwable $ex) { error_log('Integraciones reserva: ' . $ex->getMessage()); }
        redirect('/t/' . $token . '?nuevo=1');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/r/' . $slug);
    }
}

function action_public_waitlist(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) { http_response_code(404); exit('Salón no encontrado'); }
    csrf_check();
    try {
        $serviceIds = array_map('intval', $_POST['servicios'] ?? []);
        if (!$serviceIds && !empty($_POST['service_id'])) $serviceIds = [(int)$_POST['service_id']];
        $entry = care_waitlist_create((int)$tenant['id'], trim($_POST['name'] ?? ''),
            trim($_POST['phone'] ?? ''), $serviceIds,
            (int)($_POST['professional_id'] ?? 0) ?: null,
            ['weekdays' => $_POST['weekdays'] ?? [], 'time_from' => $_POST['time_from'] ?? '',
             'time_to' => $_POST['time_to'] ?? ''],
            'public', null);
        if (!empty($_POST['whatsapp'])) {
            try { wa_set_opt_in((int)$tenant['id'], $entry['client_id'] ? (int)$entry['client_id'] : null,
                trim($_POST['phone'] ?? ''), true, 'lista_espera_publica'); }
            catch (Throwable $ex) { error_log('WA espera: ' . $ex->getMessage()); }
        }
        flash('Quedaste en lista de espera. Si se libera un hueco compatible, te lo ofrecemos por 30 minutos.');
        redirect('/espera/' . $entry['token']);
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/r/' . $slug);
    }
}

function appointment_by_token(string $token): ?array
{
    return one('SELECT a.*, c.name AS client_name, p.name AS professional_name, t.name AS tenant_name, t.slug AS tenant_slug,
                   (SELECT GROUP_CONCAT(name_snapshot, \' + \') FROM appointment_services WHERE appointment_id = a.id) AS services_label
                FROM appointments a
                JOIN clients c ON c.id = a.client_id
                JOIN professionals p ON p.id = a.professional_id
                JOIN tenants t ON t.id = a.tenant_id
                WHERE a.public_token_hash = ?', [hash('sha256', $token)]);
}

function page_public_appointment(string $token): void
{
    $a = appointment_by_token($token);
    if (!$a) {
        http_response_code(404);
        layout('Turno no encontrado', '<div class="card"><h1>Este link no es válido</h1>'
            . '<p>Revisá el link que te mandó el salón.</p></div>', null, true);
        return;
    }
    $body = page_title(isset($_GET['nuevo']) ? '¡Turno reservado!' : 'Tu turno', $a['tenant_name']);
    $body .= '<div class="card">'
        . '<p><strong>' . e(fmt_dt($a['starts_at'])) . '</strong> con ' . e($a['professional_name']) . '</p>'
        . '<p>' . e($a['services_label'] ?? '') . ' · ' . e($a['client_name']) . '</p>'
        . '<p>Total ' . price_label((int)$a['total_cents'])
        . ((int)$a['deposit_cents'] > 0 ? ' · seña ' . money((int)$a['deposit_cents']) : ' · sin seña online') . '</p>'
        . '<p>Estado: <span class="badge">' . e(status_label($a['status'])) . '</span></p>';
    if ($a['status'] === 'pending_deposit') {
        $intent = one("SELECT * FROM mp_payment_intents WHERE appointment_id = ? AND kind = 'deposit'
                       AND status = 'pending' ORDER BY id DESC LIMIT 1", [$a['id']]);
        $body .= '<p class="muted">La seña se paga al salón por MercadoPago. '
            . 'En este staging el link es simulado y no cobra.</p>';
        if ($intent) {
            $body .= '<p><a class="btn gold block" href="' . e($intent['init_point']) . '">'
                . 'Pagar seña ' . money((int)$intent['amount_cents']) . ' (simulado)</a></p>';
        }
    }
    $body .= '</div>';
    $body .= catalog_token_section_html($a, $token);
    // Crédito propio: solo el de esta clienta, con origen y vencimiento.
    $credit = client_credit_summary((int)$a['tenant_id'], (int)$a['client_id']);
    $body .= credit_summary_html($credit, true);
    if ($credit['balance_cents'] > 0 && $a['status'] === 'pending_deposit'
        && (int)$a['deposit_paid_cents'] < (int)$a['deposit_cents']) {
        $body .= '<form class="card" method="post" action="/t/' . e($token) . '/credito">' . csrf_field()
            . '<p>Podés usar tu crédito para esta seña ahora.</p>'
            . '<button class="btn gold block" type="submit">Usar mi crédito para la seña</button></form>';
    }
    // Consentimiento de la propia clienta desde su link seguro.
    $body .= '<div class="card"><h2>Consentimiento</h2>'
        . '<p class="muted">Podés aceptar o rechazar cada texto. Queda registrado con versión, fecha y hora.</p>';
    foreach (array_keys(care_consent_defaults()) as $kind) {
        $template = care_active_template((int)$a['tenant_id'], $kind);
        $latest = care_latest_consent((int)$a['tenant_id'], (int)$a['client_id'], $kind);
        $body .= '<p><strong>' . e(care_consent_label($kind)) . ':</strong> '
            . e(care_consent_status_label($latest, $template)) . '</p>'
            . '<details><summary>Leer texto v' . (int)$template['version'] . '</summary>'
            . '<p><strong>' . e($template['title']) . '</strong></p><p>' . e($template['body']) . '</p></details>'
            . '<form method="post" action="/t/' . e($token) . '/consentimiento">' . csrf_field()
            . '<input type="hidden" name="kind" value="' . e($kind) . '">';
        if ($kind === 'patch_test') {
            $body .= '<label>Prueba de parche<select name="patch_status">'
                . '<option value="accepted">La acepto</option>'
                . '<option value="rejected">La rechazo</option></select></label>';
        }
        $body .= '<div class="row">'
            . '<button class="btn secondary" name="status" value="accepted" type="submit">Acepto</button>'
            . '<button class="btn danger" name="status" value="rejected" type="submit">No acepto</button>'
            . '</div></form>';
        if ($latest && $latest['status'] === 'accepted' && empty($latest['revoked_at'])) {
            $body .= '<form method="post" action="/t/' . e($token) . '/consentimiento/revocar">'
                . csrf_field() . '<input type="hidden" name="kind" value="' . e($kind) . '">'
                . '<p><button class="btn danger" type="submit">Revocar '
                . e(care_consent_label($kind)) . '</button></p></form>';
        }
    }
    $body .= '</div>';
    if (!in_array($a['status'], ['cancelled', 'completed', 'no_show'], true)) {
        $body .= '<form class="card" method="post" action="/t/' . e($token) . '/cancelar"
            onsubmit="return confirm(\'¿Cancelar tu turno?\')">' . csrf_field()
            . '<p>¿No podés venir? Cancelá desde acá y el hueco se libera.</p>'
            . '<button class="btn danger block" type="submit">Cancelar mi turno</button></form>';
    }
    layout('Tu turno', $body, null, true);
}

function action_public_apply_credit(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        $applied = apply_credit_to_appointment($a, null, null);
        flash($applied > 0
            ? 'Crédito aplicado a tu seña: ' . money($applied) . '.'
            : 'No había crédito disponible para aplicar.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

function action_public_cancel(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        $cancel = cancel_appointment_with_policy((int)$a['tenant_id'], (int)$a['id'], null,
            'Cancelado por la clienta', 'client');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/t/' . $token);
    }
    audit((int)$a['tenant_id'], null, 'public_cancel', 'appointment', (int)$a['id'],
        ['deposit_outcome' => $cancel['outcome']]);
    try {
        wa_enqueue_for_appointment((int)$a['id'], 'cancelacion_reprogramacion', [
            'extra' => 'Si querés, reservá otro horario desde el link del salón.',
        ], 'wa-cancel-appt-' . $a['id']);
    } catch (Throwable $ex) { error_log('WA cancel: ' . $ex->getMessage()); }
    care_release_appointment_slot($a);
    flash(match ($cancel['outcome']) {
        'refunded' => 'Turno cancelado. La seña se devuelve por MercadoPago.',
        'credit' => 'Turno cancelado. La seña quedó como crédito a tu favor.',
        'forfeited' => 'Turno cancelado. Por la política aceptada, la seña se pierde.',
        default => 'Turno cancelado.',
    });
    redirect('/t/' . $token);
}


function action_public_consent(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        care_record_consent((int)$a['tenant_id'], (int)$a['client_id'], $_POST['kind'] ?? '',
            $_POST['status'] ?? '', 'public_link', (int)$a['id'],
            ($_POST['kind'] ?? '') === 'patch_test' ? ($_POST['patch_status'] ?? 'accepted') : null,
            null);
        flash('Tu decisión quedó registrada con versión, fecha y hora.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

function action_public_consent_revoke(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        care_revoke_consent((int)$a['tenant_id'], (int)$a['client_id'], $_POST['kind'] ?? '',
            'Revocado por la clienta desde su link', null, 'public_link');
        flash('Consentimiento revocado.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}
