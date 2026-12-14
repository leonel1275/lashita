<?php
declare(strict_types=1);

function appt_query(array $user, string $where, array $params): array
{
    $sql = "SELECT a.*, c.name AS client_name, c.phone AS client_phone, c.allergy,
                   p.name AS professional_name,
                   (SELECT GROUP_CONCAT(name_snapshot, ' + ') FROM appointment_services WHERE appointment_id = a.id) AS services_label
            FROM appointments a
            JOIN clients c ON c.id = a.client_id
            JOIN professionals p ON p.id = a.professional_id
            WHERE a.tenant_id = ? AND $where ORDER BY a.starts_at";
    return all($sql, array_merge([(int)$user['tenant_id']], $params));
}

function appt_card(array $a, bool $link = true, ?array $user = null): string
{
    $h = '<div class="card appt"><div>'
        . '<div class="when">' . e(fmt_dt($a['starts_at'])) . ' — ' . e($a['client_name']) . '</div>'
        . '<div>' . e($a['services_label'] ?? '') . ' · con ' . e($a['professional_name']) . '</div>'
        . '<div class="muted">Total ' . money((int)$a['total_cents']) . ' · seña ' . money((int)$a['deposit_cents']) . '</div>'
        . ($a['allergy'] ? '<div class="badge warn">Alergia: ' . e($a['allergy']) . '</div>' : '')
        . '</div><div><span class="badge">' . e(status_label($a['status'])) . '</span>';
    if ($link) {
        $h .= '<p><a class="btn secondary" href="/turno/' . (int)$a['id'] . '">Ver</a>';
        if ($user && in_array($a['status'], ['pending_deposit','confirmed'], true)) {
            if (in_array($user['role'], ['owner','reception'], true)) {
                $h .= ' <a class="btn" href="/cobrar/' . (int)$a['id'] . '">Cobrar</a>';
            } elseif ($user['role'] === 'employee') {
                $h .= ' <a class="btn" href="/turno/' . (int)$a['id'] . '/termine">Terminé</a>';
            }
        }
        $h .= '</p>';
    }
    return $h . '</div></div>';
}

function page_home(array $user): void
{
    $today = date('Y-m-d');
    if ($user['role'] === 'employee') {
        $pid = (int)($user['professional_id'] ?? 0);
        $mine = appt_query($user, "a.professional_id = ? AND date(a.starts_at) = ? AND a.status IN ('pending_deposit','confirmed')",
            [$pid, $today]);
        $body = page_title('Mi día · ' . $user['name'], $user['tenant_name'] . ' · Solo tu agenda.');
        $body .= notifications_html($user);
        $next = $mine[0] ?? null;
        $body .= '<div class="card"><h2>Ahora / Sigue</h2>';
        if ($next) {
            $body .= '<p><strong>' . e(fmt_dt($next['starts_at'])) . '</strong> · ' . e($next['client_name'])
                . ' · ' . e($next['services_label'] ?? '') . '</p>'
                . '<p><a class="btn block" href="/turno/' . (int)$next['id'] . '/termine">Terminé · enviar cobro</a></p>';
        } else {
            $body .= '<p>No tenés turnos hoy.</p>';
        }
        $body .= '</div><h2>Tus turnos de hoy</h2>';
        foreach ($mine as $a) $body .= appt_card($a, true, $user);
        if (!$mine) $body .= '<div class="card">Sin turnos cargados para hoy.</div>';
        layout('Mi día', $body, $user);
        return;
    }

    $appts = appt_query($user, "date(a.starts_at) = ? AND a.status IN ('pending_deposit','confirmed')", [$today]);
    $pending = count(array_filter($appts, fn($a) => $a['status'] === 'pending_deposit'));
    $settings = salon_settings((int)$user['tenant_id']);
    $body = page_title('Hoy en ' . $user['tenant_name'], 'Todo lo que necesitás ver al abrir.');
    $body .= notifications_html($user);
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . count($appts) . '</b><span>turnos de hoy</span></div>'
        . '<div class="kpi"><b>' . $pending . '</b><span>esperando seña</span></div>'
        . '<div class="kpi"><b>' . (int)$settings['resources_count'] . '</b><span>' . e($settings['resource_name']) . '</span></div>'
        . '</div>';
    $body .= '<form class="card" method="get" action="/clientas"><label>Buscador rápido'
        . '<input name="q" placeholder="Clienta o teléfono"></label>'
        . '<p><button class="btn" type="submit">Buscar</button> '
        . '<a class="btn secondary" href="/turno/nuevo">Nuevo turno</a></p></form>';
    $body .= '<h2>Próximas clientas</h2>';
    foreach ($appts as $a) $body .= appt_card($a, true, $user);
    if (!$appts) $body .= '<div class="card">Sin turnos hoy. Compartí tu link de reserva: <strong>/r/'
        . e($user['tenant_slug']) . '</strong></div>';
    layout('Hoy', $body, $user);
}

function page_agenda(array $user): void
{
    $date = $_GET['fecha'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    if ($user['role'] === 'employee') {
        $appts = appt_query($user, "a.professional_id = ? AND date(a.starts_at) = ? AND a.status <> 'cancelled'",
            [(int)($user['professional_id'] ?? 0), $date]);
        $sub = 'Solo tu agenda. Mover o cancelar lo hace dueña/recepción.';
    } else {
        $appts = appt_query($user, "date(a.starts_at) = ? AND a.status <> 'cancelled'", [$date]);
        $sub = 'Agenda completa del salón.';
    }
    $body = page_title('Agenda', $sub);
    $body .= '<form class="card row" method="get" action="/agenda">'
        . '<input type="date" name="fecha" value="' . e($date) . '">'
        . '<button class="btn" type="submit">Ver día</button></form>';
    $settings = salon_settings((int)$user['tenant_id']);
    $body .= '<p class="muted">Capacidad: ' . (int)$settings['resources_count'] . ' ' . e($settings['resource_name']) . ' a la vez.</p>';
    foreach ($appts as $a) $body .= appt_card($a, true, $user);
    if (!$appts) $body .= '<div class="card">Sin turnos ese día.</div>';
    layout('Agenda', $body, $user);
}

function page_clients(array $user): void
{
    $q = trim($_GET['q'] ?? '');
    if ($user['role'] === 'employee') {
        // Solo clientas con turno con esta profesional.
        $rows = all('SELECT DISTINCT c.* FROM clients c JOIN appointments a ON a.client_id = c.id
                     WHERE c.tenant_id = ? AND a.professional_id = ? AND (c.name LIKE ? OR c.phone LIKE ?)
                     ORDER BY c.name LIMIT 100',
            [(int)$user['tenant_id'], (int)($user['professional_id'] ?? 0), "%$q%", "%$q%"]);
        $sub = 'Solo tus clientas de turno.';
    } else {
        $rows = all('SELECT * FROM clients WHERE tenant_id = ? AND (name LIKE ? OR phone LIKE ?) ORDER BY name LIMIT 100',
            [(int)$user['tenant_id'], "%$q%", "%$q%"]);
        $sub = 'Clientas del salón.';
    }
    $body = page_title('Clientas', $sub);
    $body .= '<form class="card row" method="get" action="/clientas">'
        . '<input name="q" value="' . e($q) . '" placeholder="Nombre o teléfono">'
        . '<button class="btn" type="submit">Buscar</button></form>';
    foreach ($rows as $c) {
        $body .= '<div class="card appt"><div><strong>' . e($c['name']) . '</strong>'
            . '<div class="muted">' . e($c['phone'] ?? '') . '</div>'
            . ($c['allergy'] ? '<span class="badge warn">Alergia: ' . e($c['allergy']) . '</span>' : '')
            . '</div><a class="btn secondary" href="/clienta/' . (int)$c['id'] . '">Ficha</a></div>';
    }
    if (!$rows) $body .= '<div class="card">Sin resultados.</div>';
    layout('Clientas', $body, $user);
}

function page_client(array $user, int $id): void
{
    $client = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$id, (int)$user['tenant_id']]);
    if (!$client) forbid('Esa clienta no existe en tu salón.');
    if ($user['role'] === 'employee') {
        $mine = one('SELECT COUNT(*) AS c FROM appointments WHERE tenant_id = ? AND client_id = ? AND professional_id = ?',
            [(int)$user['tenant_id'], $id, (int)($user['professional_id'] ?? 0)]);
        if ((int)$mine['c'] === 0) forbid('Solo ves fichas de tus clientas de turno.');
    }
    audit((int)$user['tenant_id'], (int)$user['id'], 'client_viewed', 'client', $id);
    $history = appt_query($user, 'a.client_id = ?', [$id]);
    $body = page_title($client['name'], ($client['phone'] ?? '') . ($client['email'] ? ' · ' . $client['email'] : ''));
    $body .= '<div class="card">';
    if ($client['allergy']) $body .= '<p><span class="badge warn">Alergia: ' . e($client['allergy']) . '</span></p>';
    if ($user['role'] !== 'employee') {
        $body .= '<p>Faltas sin aviso: <strong>' . (int)$client['no_show_count'] . '</strong>'
            . ' · Deuda: <strong>' . money((int)$client['debt_cents']) . '</strong></p>';
        if ($client['notes_internal']) $body .= '<p class="muted">Nota interna: ' . e($client['notes_internal']) . '</p>';
    }
    $body .= '<p class="muted">Ficha técnica completa (mapping/fórmula/consentimiento) llega en la próxima rebanada.</p></div>';
    $body .= '<h2>Historial</h2>';
    foreach ($history as $a) $body .= appt_card($a);
    if (!$history) $body .= '<div class="card">Sin turnos todavía.</div>';
    layout('Ficha', $body, $user);
}

function page_appointment(array $user, int $id): void
{
    $rows = appt_query($user, 'a.id = ?', [$id]);
    if (!$rows) forbid('Ese turno no existe en tu salón.');
    $a = $rows[0];
    if ($user['role'] === 'employee' && (int)$a['professional_id'] !== (int)($user['professional_id'] ?? 0)) {
        forbid('Solo ves tus turnos.');
    }
    $body = page_title('Turno', fmt_dt($a['starts_at']));
    $body .= appt_card($a, false);
    $body .= '<div class="card"><p>Clienta: <a href="/clienta/' . (int)$a['client_id'] . '">' . e($a['client_name']) . '</a>'
        . ' · ' . e($a['client_phone'] ?? '') . '</p>'
        . '<p>Estado: <span class="badge">' . e(status_label($a['status'])) . '</span></p>'
        . '<p class="muted">Origen: ' . e($a['source'] === 'public' ? 'reserva pública' : 'interno') . '</p></div>';

    if (in_array($a['status'], ['pending_deposit','confirmed'], true)) {
        if (in_array($user['role'], ['owner','reception'], true)) {
            $body .= '<div class="card"><a class="btn block" href="/cobrar/' . $id . '">Cobrar este turno</a></div>';
        } elseif ($user['role'] === 'employee') {
            $body .= '<div class="card"><a class="btn block" href="/turno/' . $id . '/termine">Terminé · enviar cobro</a></div>';
        }
    }
    if (in_array($user['role'], ['owner', 'reception'], true) && $a['status'] !== 'cancelled') {
        $body .= '<div class="card"><h2>Mover turno</h2>'
            . '<form method="post" action="/turno/' . $id . '/mover">' . csrf_field()
            . '<label>Nueva fecha y hora<input type="datetime-local" name="starts_at" required value="'
            . e(date('Y-m-d\TH:i', strtotime($a['starts_at']))) . '"></label>'
            . '<p><button class="btn" type="submit">Mover</button></p></form>'
            . '<h2>Cancelar</h2><form method="post" action="/turno/' . $id . '/cancelar">' . csrf_field()
            . '<label>Motivo<input name="reason" placeholder="Motivo de cancelación"></label>'
            . '<p><button class="btn danger" type="submit">Cancelar turno</button></p></form></div>';
    }
    layout('Turno', $body, $user);
}

function action_move_appointment(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $rows = appt_query($user, 'a.id = ?', [$id]);
    if (!$rows) forbid();
    $a = $rows[0];
    $start = str_replace('T', ' ', $_POST['starts_at'] ?? '') . ':00';
    $serviceIds = array_map(fn($r) => (int)$r['service_id'],
        all('SELECT service_id FROM appointment_services WHERE appointment_id = ? AND service_id IS NOT NULL', [$id]));
    $calc = total_block_minutes((int)$user['tenant_id'], services_by_ids((int)$user['tenant_id'], $serviceIds), (int)$a['professional_id']);
    $blockEnd = date('Y-m-d H:i:s', strtotime($start) + $calc['block_min'] * 60);
    $serviceEnd = date('Y-m-d H:i:s', strtotime($start) + $calc['service_min'] * 60);
    if (!slot_is_free((int)$user['tenant_id'], (int)$a['professional_id'], $start, $blockEnd, $id)) {
        flash('Ese horario no está libre para esa profesional o no hay camilla.', 'error');
        redirect('/turno/' . $id);
    }
    q('UPDATE appointments SET starts_at = ?, service_ends_at = ?, block_ends_at = ? WHERE id = ? AND tenant_id = ?',
        [$start, $serviceEnd, $blockEnd, $id, (int)$user['tenant_id']]);
    audit((int)$user['tenant_id'], (int)$user['id'], 'appointment_moved', 'appointment', $id, ['to' => $start]);
    flash('Turno movido.');
    redirect('/turno/' . $id);
}

function action_cancel_appointment(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $rows = appt_query($user, 'a.id = ?', [$id]);
    if (!$rows) forbid();
    q("UPDATE appointments SET status = 'cancelled', cancelled_at = ?, cancel_reason = ? WHERE id = ? AND tenant_id = ?",
        [now_str(), trim($_POST['reason'] ?? ''), $id, (int)$user['tenant_id']]);
    audit((int)$user['tenant_id'], (int)$user['id'], 'appointment_cancelled', 'appointment', $id);
    flash('Turno cancelado. El hueco quedó libre.');
    redirect('/agenda');
}

function page_new_appointment(array $user): void
{
    require_role($user, ['owner', 'reception']);
    $tenantId = (int)$user['tenant_id'];
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        try {
            $serviceIds = array_map('intval', $_POST['services'] ?? []);
            $professionalId = (int)($_POST['professional_id'] ?? 0);
            $start = str_replace('T', ' ', $_POST['starts_at'] ?? '') . ':00';
            $client = find_or_create_client($tenantId, trim($_POST['client_name'] ?? ''), trim($_POST['client_phone'] ?? ''));
            [$apptId] = create_appointment($tenantId, (int)$client['id'], $professionalId, $serviceIds, $start,
                'internal', (int)$user['id'], false);
            flash('Turno creado.');
            redirect('/turno/' . $apptId);
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        }
    }
    $services = all('SELECT s.*, c.name AS category_name FROM services s JOIN categories c ON c.id = s.category_id
                     WHERE s.tenant_id = ? AND s.active = 1 ORDER BY c.sort, s.sort, s.name', [$tenantId]);
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $body = page_title('Nuevo turno', 'La duración + preparación bloquea la agenda y la camilla.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';
    $body .= '<form class="card" method="post" action="/turno/nuevo">' . csrf_field()
        . '<label>Clienta<input name="client_name" required></label>'
        . '<label>Teléfono<input name="client_phone" required></label>'
        . '<label>Profesional<select name="professional_id" required>';
    foreach ($pros as $p) $body .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
    $body .= '</select></label><label>Servicios</label>';
    foreach ($services as $s) {
        $body .= '<label class="check"><input type="checkbox" name="services[]" value="' . (int)$s['id'] . '"> '
            . e($s['category_name'] . ' · ' . $s['name']) . ' — ' . money((int)$s['price_cents'])
            . ' · ' . (int)$s['duration_min'] . ' min</label>';
    }
    $body .= '<label>Fecha y hora<input type="datetime-local" name="starts_at" required></label>'
        . '<p><button class="btn block" type="submit">Crear turno</button></p></form>';
    layout('Nuevo turno', $body, $user);
}

function page_next_slice(array $user, string $title, string $detail): void
{
    $body = page_title($title, 'Próxima rebanada.')
        . '<div class="card"><p>' . e($detail) . '</p>'
        . '<p class="muted">No está simulado: todavía no funciona en este staging.</p></div>';
    layout($title, $body, $user);
}

function page_more(array $user): void
{
    require_role($user, ['owner']);
    $body = page_title('Más', $user['tenant_name']);
    $links = [
        ['/servicios', 'Categorías y servicios'],
        ['/equipo', 'Equipo y pagos'],
        ['/equipo/profesionales', 'Profesionales, horarios y accesos'],
        ['/caja', 'Caja del día'],
        ['/reporte', 'Reporte'],
        ['/configuracion', 'Configuración del salón'],
        ['/clientas', 'Clientas'],
        ['/turno/nuevo', 'Nuevo turno'],
        ['/r/' . $user['tenant_slug'], 'Ver reserva pública'],
        ['/exportar-clientas', 'Exportar clientas (queda registrado)'],
    ];
    foreach ($links as [$href, $label]) {
        $body .= '<div class="card"><a class="btn secondary block" href="' . e($href) . '">' . e($label) . '</a></div>';
    }
    $body .= '<form class="card" method="post" action="/logout">' . csrf_field()
        . '<button class="btn danger block" type="submit">Salir</button></form>';
    layout('Más', $body, $user);
}

function action_export_clients(array $user): void
{
    require_role($user, ['owner']);
    $rows = all('SELECT name, phone, email, created_at FROM clients WHERE tenant_id = ? ORDER BY name',
        [(int)$user['tenant_id']]);
    audit((int)$user['tenant_id'], (int)$user['id'], 'clients_exported', 'clients', null, ['count' => count($rows)]);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="clientas-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['nombre', 'telefono', 'email', 'alta', 'exportado', date('Y-m-d H:i')]);
    foreach ($rows as $r) fputcsv($out, [$r['name'], $r['phone'], $r['email'], $r['created_at']]);
    fclose($out);
    exit;
}
