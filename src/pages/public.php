<?php
declare(strict_types=1);

function tenant_by_slug(string $slug): ?array
{
    return one("SELECT * FROM tenants WHERE slug = ? AND status = 'active'", [$slug]);
}

function page_public_booking(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) { http_response_code(404); layout('No encontrado', '<div class="card"><h1>Salón no encontrado</h1></div>'); return; }
    $tenantId = (int)$tenant['id'];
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
                . '<div><span class="price">' . ($s['price_from'] ? 'desde ' : '') . money((int)$s['price_cents']) . '</span>'
                . ' · ' . (int)$s['duration_min'] . ' min · seña ' . $pct . '%'
                . ' · cancelás hasta ' . (int)$settings['cancel_hours'] . ' h antes</div>'
                . '<label class="check"><input type="checkbox" name="servicios[]" value="' . (int)$s['id'] . '"'
                . (in_array((int)$s['id'], $selected, true) ? ' checked' : '') . '> Quiero este servicio</label>'
                . '</div></div>';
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
                . '<div class="card"><p>Total <span class="price">' . money($total) . '</span>'
                . ' · la seña se paga al salón (link de pago en la próxima rebanada).</p>'
                . '<label>Tu nombre<input name="name" required></label>'
                . '<label>Tu teléfono (WhatsApp)<input name="phone" required></label>'
                . '<div class="policy">' . e($settings['policy_text'] ?? '') . '</div>'
                . '<label class="check"><input type="checkbox" name="policy" value="1" required> '
                . 'Acepto la política de seña y cancelación.</label>'
                . '<p><button class="btn gold block" type="submit">Reservar turno</button></p></div></form>';
        } else {
            $body .= '<div class="card"><p>No hay huecos en los próximos ' . $window . ' días para esa elección.</p>';
            if ((int)$settings['allow_next_week'] === 1 && $offset === 0) {
                $qs = http_build_query(['servicios' => $selected, 'profesional' => $preferred ?? 0, 'semana' => 1]);
                $body .= '<p><a class="btn secondary" href="/r/' . e($slug) . '?' . e($qs) . '">Ver semana siguiente</a></p>';
            }
            $body .= '<form method="post" action="/r/' . e($slug) . '/espera">' . csrf_field()
                . '<input type="hidden" name="service_id" value="' . (int)$selected[0] . '">'
                . '<input type="hidden" name="professional_id" value="' . (int)($preferred ?? 0) . '">'
                . '<label>Tu nombre<input name="name" required></label>'
                . '<label>Tu teléfono (WhatsApp)<input name="phone" required></label>'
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
    q('INSERT INTO waitlist (tenant_id,name,phone,service_id,professional_id,status,created_at) VALUES (?,?,?,?,?,?,?)',
        [(int)$tenant['id'], trim($_POST['name'] ?? ''), trim($_POST['phone'] ?? ''),
         (int)($_POST['service_id'] ?? 0) ?: null, (int)($_POST['professional_id'] ?? 0) ?: null,
         'waiting', now_str()]);
    flash('Quedaste en lista de espera. Si se libera un hueco, el salón te avisa.');
    redirect('/r/' . $slug);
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
        . '<p>Total ' . money((int)$a['total_cents']) . ' · seña ' . money((int)$a['deposit_cents']) . '</p>'
        . '<p>Estado: <span class="badge">' . e(status_label($a['status'])) . '</span></p>';
    if ($a['status'] === 'pending_deposit') {
        $body .= '<p class="muted">La seña se paga al salón. El link de pago de MercadoPago llega en la próxima rebanada; '
            . 'en este staging el turno queda pendiente de seña simulada.</p>';
    }
    $body .= '</div>';
    if (!in_array($a['status'], ['cancelled', 'completed'], true)) {
        $body .= '<form class="card" method="post" action="/t/' . e($token) . '/cancelar"
            onsubmit="return confirm(\'¿Cancelar tu turno?\')">' . csrf_field()
            . '<p>¿No podés venir? Cancelá desde acá y el hueco se libera.</p>'
            . '<button class="btn danger block" type="submit">Cancelar mi turno</button></form>';
    }
    layout('Tu turno', $body, null, true);
}

function action_public_cancel(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    q("UPDATE appointments SET status = 'cancelled', cancelled_at = ?, cancel_reason = 'Cancelado por la clienta'
       WHERE id = ? AND tenant_id = ?", [now_str(), $a['id'], $a['tenant_id']]);
    audit((int)$a['tenant_id'], null, 'public_cancel', 'appointment', (int)$a['id']);
    flash('Turno cancelado.');
    redirect('/t/' . $token);
}
