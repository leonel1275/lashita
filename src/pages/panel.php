<?php
declare(strict_types=1);

function appt_query(array $user, string $where, array $params): array
{
    $sql = "SELECT a.*, c.name AS client_name, c.phone AS client_phone, c.allergy, c.no_show_count, c.debt_cents,
                   p.name AS professional_name,
                   (SELECT GROUP_CONCAT(name_snapshot, ' + ') FROM appointment_services WHERE appointment_id = a.id) AS services_label
            FROM appointments a
            JOIN clients c ON c.id = a.client_id
            JOIN professionals p ON p.id = a.professional_id
            WHERE a.tenant_id = ? AND $where" . (str_contains($where, 'ORDER BY') ? '' : ' ORDER BY a.starts_at');
    return all($sql, array_merge([(int)$user['tenant_id']], $params));
}

function appt_card(array $a, bool $link = true, ?array $user = null): string
{
    $h = '<div class="card appt"><div>'
        . '<div class="when">' . e(fmt_dt($a['starts_at'])) . ' — ' . e($a['client_name']) . '</div>'
        . '<div>' . e($a['services_label'] ?? '') . ' · con ' . e($a['professional_name']) . '</div>'
        . '<div class="muted">Total ' . money((int)$a['total_cents']) . ' · seña ' . money((int)$a['deposit_cents']) . '</div>'
        . ($a['allergy'] ? '<div class="badge warn">' . (($user['role'] ?? '') === 'reception' ? 'Alergia registrada · ver ficha con profesional' : 'Alergia: ' . e($a['allergy'])) . '</div>' : '')
        . '</div><div><span class="badge">' . e(status_label($a['status'])) . '</span>';
    if ($link) {
        $h .= '<p><a class="btn secondary" href="/turno/' . (int)$a['id'] . '">Ver</a>';
        $chargeable = in_array($a['status'], ['pending_deposit','confirmed'], true)
            && strtotime($a['starts_at']) <= time() + 3600;
        if ($user && $chargeable) {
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


// ---- Escala: filtros/paginación/agrupado para salón grande (30 empleadas) ----
function agenda_filters(array $user): array
{
    $statuses = ['pending_deposit','confirmed','completed','cancelled','expired','no_show'];
    return [
        'profesional' => $user['role'] === 'employee'
            ? (int)($user['professional_id'] ?? 0) : (int)($_GET['profesional'] ?? 0),
        'estado' => in_array($_GET['estado'] ?? '', $statuses, true) ? $_GET['estado'] : '',
        'servicio' => (int)($_GET['servicio'] ?? 0),
        'q' => trim((string)($_GET['q'] ?? '')),
        'pagina' => max(1, (int)($_GET['pagina'] ?? 1)),
        'por_pagina' => 30,
    ];
}
function agenda_query(array $user, string $date, array $f, bool $onlyActive = false): array
{
    $where = ['date(a.starts_at) = ?'];
    $params = [$date];
    if ($onlyActive) $where[] = "a.status IN ('pending_deposit','confirmed')";
    elseif (!$f['estado']) $where[] = "a.status <> 'cancelled'";
    if ($f['profesional']) { $where[] = 'a.professional_id = ?'; $params[] = $f['profesional']; }
    if ($f['estado']) { $where[] = 'a.status = ?'; $params[] = $f['estado']; }
    if ($f['servicio']) {
        $where[] = 'EXISTS (SELECT 1 FROM appointment_services aps WHERE aps.appointment_id = a.id AND aps.service_id = ?)';
        $params[] = $f['servicio'];
    }
    if ($f['q'] !== '') {
        $where[] = '(c.name LIKE ? OR c.phone LIKE ? OR p.name LIKE ?)';
        $like = '%' . $f['q'] . '%';
        array_push($params, $like, $like, $like);
    }
    $whereSql = implode(' AND ', $where);
    $total = (int)one("SELECT COUNT(*) AS c FROM appointments a
                       JOIN clients c ON c.id = a.client_id JOIN professionals p ON p.id = a.professional_id
                       WHERE a.tenant_id = ? AND $whereSql",
        array_merge([(int)$user['tenant_id']], $params))['c'];
    $pages = max(1, (int)ceil($total / $f['por_pagina']));
    $page = min($f['pagina'], $pages);
    $offset = ($page - 1) * $f['por_pagina'];
    $rows = appt_query($user, $whereSql . " ORDER BY p.sort, p.name, a.starts_at LIMIT {$f['por_pagina']} OFFSET $offset", $params);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}
function agenda_filter_form(array $user, string $action, string $date, array $f, bool $withDate): string
{
    $tenantId = (int)$user['tenant_id'];
    $h = '<form class="card" method="get" action="' . e($action) . '"><div class="row">';
    if ($withDate) $h .= '<label>Fecha<input type="date" name="fecha" value="' . e($date) . '"></label>';
    $h .= '<label>Buscar<input name="q" value="' . e($f['q']) . '" placeholder="Clienta, teléfono o profesional"></label></div><div class="row">';
    if ($user['role'] !== 'employee') {
        $h .= '<label>Profesional<select name="profesional"><option value="0">Todas</option>';
        foreach (all('SELECT id, name FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]) as $pro) {
            $h .= '<option value="' . (int)$pro['id'] . '"' . ($f['profesional'] === (int)$pro['id'] ? ' selected' : '')
                . '>' . e($pro['name']) . '</option>';
        }
        $h .= '</select></label>';
    }
    $h .= '<label>Estado<select name="estado"><option value="">Activos</option>';
    foreach (['pending_deposit','confirmed','completed','cancelled','expired','no_show'] as $st) {
        $h .= '<option value="' . $st . '"' . ($f['estado'] === $st ? ' selected' : '') . '>'
            . e(status_label($st)) . '</option>';
    }
    $h .= '</select></label><label>Servicio<select name="servicio"><option value="0">Todos</option>';
    foreach (all('SELECT id, name FROM services WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]) as $sv) {
        $h .= '<option value="' . (int)$sv['id'] . '"' . ($f['servicio'] === (int)$sv['id'] ? ' selected' : '')
            . '>' . e($sv['name']) . '</option>';
    }
    return $h . '</select></label></div><p><button class="btn" type="submit">Filtrar</button> '
        . '<a class="btn secondary" href="' . e($action) . '">Limpiar</a></p></form>';
}
function agenda_grouped_html(array $user, array $result, string $action, array $query): string
{
    if (!$result['rows']) return '<div class="card">Sin turnos con esos filtros.</div>';
    $h = '<p class="muted">' . $result['total'] . ' turno(s) · página ' . $result['page']
        . ' de ' . $result['pages'] . ' (30 por página, agrupado por profesional).</p>';
    $groups = [];
    foreach ($result['rows'] as $a) $groups[$a['professional_name']][] = $a;
    $first = true;
    foreach ($groups as $name => $rows) {
        $h .= '<details' . ($first ? ' open' : '') . '><summary><strong>' . e($name) . '</strong> · '
            . count($rows) . ' turno(s)</summary>';
        foreach ($rows as $a) $h .= appt_card($a, true, $user);
        $h .= '</details>';
        $first = false;
    }
    if ($result['pages'] > 1) {
        $h .= '<p>';
        if ($result['page'] > 1) {
            $h .= '<a class="btn secondary" href="' . e($action . '?' . http_build_query(
                array_merge($query, ['pagina' => $result['page'] - 1]))) . '">← Anterior</a> ';
        }
        if ($result['page'] < $result['pages']) {
            $h .= '<a class="btn secondary" href="' . e($action . '?' . http_build_query(
                array_merge($query, ['pagina' => $result['page'] + 1]))) . '">Siguiente →</a>';
        }
        $h .= '</p>';
    }
    return $h;
}
// Reasignación en lote: vista previa sin mutar + confirmación revalidada.
function reassign_plan(int $tenantId, int $fromPro, int $toPro, string $date, ?array $onlyIds = null): array
{
    $rows = all("SELECT a.*, c.name AS client_name,
                        (SELECT GROUP_CONCAT(name_snapshot, ' + ') FROM appointment_services WHERE appointment_id = a.id) AS services_label
                 FROM appointments a JOIN clients c ON c.id = a.client_id
                 WHERE a.tenant_id = ? AND a.professional_id = ? AND date(a.starts_at) = ?
                   AND a.status IN ('pending_deposit','confirmed') AND a.starts_at > ?
                 ORDER BY a.starts_at", [$tenantId, $fromPro, $date, now_str()]);
    $plan = [];
    $planned = []; // huecos ya planificados para la destino en esta tanda
    foreach ($rows as $a) {
        if ($onlyIds !== null && !in_array((int)$a['id'], $onlyIds, true)) continue;
        $serviceIds = array_map(fn($r) => (int)$r['service_id'],
            all('SELECT service_id FROM appointment_services WHERE appointment_id = ? AND service_id IS NOT NULL', [$a['id']]));
        $capable = professionals_for_services($tenantId, $serviceIds);
        $ok = in_array($toPro, array_map(fn($p) => (int)$p['id'], $capable), true);
        $reason = $ok ? '' : 'La profesional destino no hace ese servicio.';
        $calc = total_block_minutes($tenantId, services_by_ids($tenantId, $serviceIds), $toPro);
        $blockEnd = date('Y-m-d H:i:s', strtotime($a['starts_at']) + $calc['block_min'] * 60);
        $serviceEnd = date('Y-m-d H:i:s', strtotime($a['starts_at']) + $calc['service_min'] * 60);
        if ($ok && !slot_is_free($tenantId, $toPro, $a['starts_at'], $blockEnd, (int)$a['id'])) {
            $ok = false; $reason = 'Horario ocupado, descanso, bloqueo o sin camilla para la destino.';
        }
        if ($ok) {
            foreach ($planned as [$ps, $pe]) {
                if (overlaps($a['starts_at'], $blockEnd, $ps, $pe)) {
                    $ok = false; $reason = 'Choca con otro turno de esta misma reasignación.'; break;
                }
            }
        }
        if ($ok) $planned[] = [$a['starts_at'], $blockEnd];
        $plan[] = ['appt' => $a, 'ok' => $ok, 'reason' => $reason,
                   'service_ends_at' => $serviceEnd, 'block_ends_at' => $blockEnd];
    }
    return $plan;
}
function action_reassign_batch(array $user): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $tenantId = (int)$user['tenant_id'];
    $fromPro = (int)($_POST['desde_profesional'] ?? 0);
    $toPro = (int)($_POST['hacia_profesional'] ?? 0);
    $date = (string)($_POST['fecha'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $names = [];
    foreach ($pros as $p) $names[(int)$p['id']] = $p['name'];
    if (!$fromPro || !$toPro || $fromPro === $toPro || !isset($names[$fromPro], $names[$toPro])) {
        flash('Elegí dos profesionales distintas para reasignar.', 'error');
        redirect('/agenda?fecha=' . $date);
    }
    if (($_POST['step'] ?? '') === 'confirm') {
        $ids = array_map('intval', $_POST['turnos'] ?? []);
        $moved = 0; $skipped = 0;
        // Revalidar dentro de transacción: el plan se recalcula, no se confía en la vista previa.
        tx(function () use ($user, $tenantId, $fromPro, $toPro, $date, $ids, &$moved, &$skipped) {
            if (is_mysql()) {
                q('SELECT id FROM professionals WHERE tenant_id = ? AND id IN (?, ?) FOR UPDATE',
                    [$tenantId, $fromPro, $toPro]);
            }
            foreach (reassign_plan($tenantId, $fromPro, $toPro, $date, $ids) as $item) {
                if (!$item['ok']) { $skipped++; continue; }
                q('UPDATE appointments SET professional_id = ?, service_ends_at = ?, block_ends_at = ?
                   WHERE id = ? AND tenant_id = ? AND professional_id = ?',
                    [$toPro, $item['service_ends_at'], $item['block_ends_at'],
                     $item['appt']['id'], $tenantId, $fromPro]);
                $moved++;
            }
            audit($tenantId, (int)$user['id'], 'appointments_reassigned_batch', 'professional', $toPro,
                ['from' => $fromPro, 'date' => $date, 'moved' => $moved, 'skipped' => $skipped]);
        });
        flash("Reasignación en lote: $moved turno(s) pasaron a {$names[$toPro]}"
            . ($skipped ? ", $skipped quedaron por conflicto." : '.'));
        redirect('/agenda?fecha=' . $date);
    }
    $plan = reassign_plan($tenantId, $fromPro, $toPro, $date);
    $body = page_title('Reasignar en lote · vista previa',
        e($names[$fromPro]) . ' → ' . e($names[$toPro]) . ' · ' . e($date) . '. Todavía no se movió nada.');
    if (!$plan) {
        $body .= '<div class="card">No hay turnos futuros activos ese día para reasignar.</div>';
    } else {
        $body .= '<form method="post" action="/agenda/reasignar">' . csrf_field()
            . '<input type="hidden" name="step" value="confirm">'
            . '<input type="hidden" name="desde_profesional" value="' . $fromPro . '">'
            . '<input type="hidden" name="hacia_profesional" value="' . $toPro . '">'
            . '<input type="hidden" name="fecha" value="' . e($date) . '">';
        foreach ($plan as $item) {
            $a = $item['appt'];
            $body .= '<div class="card"><label class="check">'
                . '<input type="checkbox" name="turnos[]" value="' . (int)$a['id'] . '"'
                . ($item['ok'] ? ' checked' : ' disabled') . '> '
                . '<strong>' . e(fmt_dt($a['starts_at'])) . '</strong> · ' . e($a['client_name'])
                . ' · ' . e($a['services_label'] ?? '') . '</label>'
                . ($item['ok'] ? '<span class="badge ok">Se puede reasignar</span>'
                               : '<span class="badge warn">Conflicto: ' . e($item['reason']) . '</span>')
                . '</div>';
        }
        $body .= '<p><button class="btn block" type="submit">Confirmar reasignación</button></p></form>';
    }
    $body .= '<p><a class="btn secondary" href="/agenda?fecha=' . e($date) . '">Volver sin mover</a></p>';
    layout('Reasignar en lote', $body, $user);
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
        $next = null;
        foreach ($mine as $candidate) {
            if ($candidate['status'] === 'confirmed' && strtotime($candidate['starts_at']) <= time() + 1800) { $next = $candidate; break; }
        }
        $next ??= $mine[0] ?? null;
        $body .= '<div class="card"><h2>Ahora / Sigue</h2>';
        if ($next) {
            $body .= '<p><strong>' . e(fmt_dt($next['starts_at'])) . '</strong> · ' . e($next['client_name'])
                . ' · ' . e($next['services_label'] ?? '') . '</p>'
                . ($next['status'] === 'confirmed' && strtotime($next['starts_at']) <= time() + 3600
                    ? '<p><a class="btn block" href="/turno/' . (int)$next['id'] . '/termine">Terminé · enviar cobro</a></p>'
                    : '<p class="muted">' . ($next['status'] === 'pending_deposit' ? 'Esperando seña: todavía no se puede cerrar como terminado.' : 'Todavía no empezó.') . '</p>');
        } else {
            $body .= '<p>No tenés turnos hoy.</p>';
        }
        $body .= '</div><h2>Tus turnos de hoy</h2>';
        foreach ($mine as $a) $body .= appt_card($a, true, $user);
        if (!$mine) $body .= '<div class="card">Sin turnos cargados para hoy.</div>';
        $body .= care_followups_html($user);
        $body .= '<div class="card"><a class="btn secondary block" href="/lista-espera">Ofertas de lista de espera de tu agenda</a></div>';
        layout('Mi día', $body, $user);
        return;
    }

    $f = agenda_filters($user);
    $result = agenda_query($user, $today, $f, true);
    $pending = (int)one("SELECT COUNT(*) AS c FROM appointments WHERE tenant_id = ?
                         AND date(starts_at) = ? AND status = 'pending_deposit'",
        [(int)$user['tenant_id'], $today])['c'];
    $totalToday = (int)one("SELECT COUNT(*) AS c FROM appointments WHERE tenant_id = ?
                            AND date(starts_at) = ? AND status IN ('pending_deposit','confirmed')",
        [(int)$user['tenant_id'], $today])['c'];
    $settings = salon_settings((int)$user['tenant_id']);
    $body = page_title('Hoy en ' . $user['tenant_name'], 'Todo lo que necesitás ver al abrir.');
    $body .= notifications_html($user);
    $body .= '<div class="kpis">'
        . '<div class="kpi"><b>' . $totalToday . '</b><span>turnos de hoy</span></div>'
        . '<div class="kpi"><b>' . $pending . '</b><span>esperando seña</span></div>'
        . '<div class="kpi"><b>' . (int)$settings['resources_count'] . '</b><span>' . e($settings['resource_name']) . '</span></div>'
        . '</div>';
    $body .= agenda_filter_form($user, '/', $today, $f, false);
    $body .= '<p><a class="btn secondary" href="/turno/nuevo">Nuevo turno</a> '
        . '<a class="btn secondary" href="/lista-espera">Lista de espera</a> '
        . '<a class="btn secondary" href="/stock">Insumos y stock</a></p>';
    $body .= care_followups_html($user);
    $body .= '<h2>Próximas clientas</h2>';
    $body .= agenda_grouped_html($user, $result, '/',
        array_filter(['profesional' => $f['profesional'], 'estado' => $f['estado'],
                      'servicio' => $f['servicio'], 'q' => $f['q']]));
    if ($totalToday === 0) $body .= '<div class="card">Sin turnos hoy. Compartí tu link de reserva: <strong>/r/'
        . e($user['tenant_slug']) . '</strong></div>';
    layout('Hoy', $body, $user);
}

function page_agenda(array $user): void
{
    $date = $_GET['fecha'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    $f = agenda_filters($user);
    $result = agenda_query($user, $date, $f);
    $sub = $user['role'] === 'employee'
        ? 'Solo tu agenda. Mover o cancelar lo hace dueña/recepción.'
        : 'Agenda completa del salón, agrupada por profesional.';
    $body = page_title('Agenda', $sub);
    $body .= agenda_filter_form($user, '/agenda', $date, $f, true);
    $settings = salon_settings((int)$user['tenant_id']);
    $body .= '<p class="muted">Capacidad: ' . (int)$settings['resources_count'] . ' ' . e($settings['resource_name']) . ' a la vez.</p>';
    if (in_array($user['role'], ['owner', 'reception'], true)) {
        $pros = all('SELECT id, name FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name',
            [(int)$user['tenant_id']]);
        $options = '';
        foreach ($pros as $pro) $options .= '<option value="' . (int)$pro['id'] . '">' . e($pro['name']) . '</option>';
        $body .= '<details><summary>Reasignar en lote (ausencia)</summary>'
            . '<form method="post" action="/agenda/reasignar">' . csrf_field()
            . '<input type="hidden" name="fecha" value="' . e($date) . '">'
            . '<div class="row"><label>Turnos de<select name="desde_profesional">' . $options . '</select></label>'
            . '<label>Pasan a<select name="hacia_profesional">' . $options . '</select></label></div>'
            . '<p class="muted">Primero ves la vista previa con conflictos; nada se mueve hasta confirmar.</p>'
            . '<p><button class="btn" type="submit">Ver vista previa</button></p></form></details>';
    }
    $body .= agenda_grouped_html($user, $result, '/agenda',
        array_filter(['fecha' => $date, 'profesional' => $f['profesional'], 'estado' => $f['estado'],
                      'servicio' => $f['servicio'], 'q' => $f['q']]));
    layout('Agenda', $body, $user);
}

function page_clients(array $user): void
{
    $q = trim($_GET['q'] ?? '');
    if ($user['role'] === 'employee') {
        // Solo clientas con turno con esta profesional.
        $rows = all("SELECT DISTINCT c.* FROM clients c JOIN appointments a ON a.client_id = c.id
                     WHERE c.tenant_id = ? AND a.professional_id = ? AND (c.name LIKE ? OR c.phone LIKE ?)
                       AND a.status IN ('pending_deposit','confirmed','completed')
                       AND a.starts_at BETWEEN ? AND ?
                     ORDER BY c.name LIMIT 100",
            [(int)$user['tenant_id'], (int)($user['professional_id'] ?? 0), "%$q%", "%$q%",
             date('Y-m-d H:i:s', strtotime('-30 days')), date('Y-m-d H:i:s', strtotime('+60 days'))]);
        $sub = 'Solo tus clientas con turno próximo o reciente.';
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
        $phone = $user['role'] === 'employee' ? care_mask_phone($c['phone'] ?? '') : ($c['phone'] ?? '');
        $body .= '<div class="card appt"><div><strong>' . e($c['name']) . '</strong>'
            . '<div class="muted">' . e($phone) . '</div>'
            . ($c['allergy'] ? '<span class="badge warn">' . ($user['role'] === 'reception' ? 'Alergia registrada' : 'Alergia: ' . e($c['allergy'])) . '</span>' : '');
        if (in_array($user['role'], ['owner', 'reception'], true)
            && ((int)$c['no_show_count'] > 0 || (int)$c['debt_cents'] > 0)) {
            $body .= ' <span class="badge warn">Faltas ' . (int)$c['no_show_count']
                . ' · deuda ' . money((int)$c['debt_cents']) . '</span>';
        }
        if (in_array($user['role'], ['owner', 'reception'], true)
            && (int)($c['credit_cents'] ?? 0) > 0) {
            $body .= ' <span class="badge ok">Crédito a favor ' . money((int)$c['credit_cents']) . '</span>';
        }
        $body .= '</div><a class="btn secondary" href="/clienta/' . (int)$c['id'] . '">Ficha</a></div>';
    }
    if (!$rows) $body .= '<div class="card">Sin resultados.</div>';
    layout('Clientas', $body, $user);
}

function page_client(array $user, int $id): void
{
    page_client_care($user, $id);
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
    $clientRow = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?',
        [$a['client_id'], (int)$user['tenant_id']]);
    if ($clientRow) {
        $body .= '<div class="card"><h2>Consentimiento</h2>';
        foreach (array_keys(care_consent_defaults()) as $kind) {
            $template = care_active_template((int)$user['tenant_id'], $kind);
            $latest = care_latest_consent((int)$user['tenant_id'], (int)$a['client_id'], $kind);
            $body .= '<p><strong>' . e(care_consent_label($kind)) . ':</strong> '
                . e(care_consent_status_label($latest, $template));
            if ($kind === 'patch_test' && $latest) {
                $body .= ' · parche ' . e(care_patch_label($latest['patch_status']));
            }
            $body .= '</p>';
        }
        $body .= '<p><a class="btn secondary" href="/clienta/' . (int)$a['client_id'] . '">Abrir ficha completa</a></p></div>';
    }
    $body .= catalog_upload_form_html($user, $a);
    $body .= care_followups_html($user, (int)$a['client_id']);
    if (in_array($user['role'], ['owner', 'reception'], true)
        && in_array($a['status'], ['pending_deposit', 'confirmed'], true)) {
        $body .= '<details><summary>Marcar no vino (no-show)</summary>'
            . '<form method="post" action="/turno/' . $id . '/no-show">' . csrf_field()
            . '<label>Motivo<input name="reason" required placeholder="No vino y no avisó"></label>'
            . '<label>Deuda a registrar ($)<input name="debt" inputmode="decimal" placeholder="0"></label>'
            . '<p class="muted">Queda en historial. La próxima reserva puede pedir seña reforzada.</p>'
            . '<p><button class="btn danger" type="submit">Registrar no-show</button></p></form></details>';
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
    try {
        $cancel = cancel_appointment_with_policy((int)$user['tenant_id'], $id, (int)$user['id'],
            trim($_POST['reason'] ?? '') ?: 'Cancelado por el salón', 'salon');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/turno/' . $id);
    }
    $offer = care_release_appointment_slot($rows[0]);
    $depositMsg = match ($cancel['outcome']) {
        'refunded' => ' Seña devuelta.',
        'credit' => ' Seña como crédito.',
        default => '',
    };
    flash(($offer
        ? 'Turno cancelado. El hueco se ofreció a la lista de espera por 30 minutos.'
        : 'Turno cancelado. El hueco quedó libre.') . $depositMsg);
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
            $applied = 0;
            if (!empty($_POST['use_credit'])) {
                $apptRow = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
                $applied = apply_credit_to_appointment($apptRow, null, (int)$user['id']);
            }
            flash('Turno creado.' . ($applied > 0
                ? ' Crédito aplicado a la seña: ' . money($applied) . '.' : ''));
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
        . '<label class="check"><input type="checkbox" name="use_credit" value="1"> '
        . 'La clienta confirmó su identidad y quiere usar su crédito para la seña</label>'
        . '<p class="muted">Si la clienta tiene faltas o deuda, la seña reforzada se aplica sola.</p>'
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
        ['/caja', 'Caja y gastos'],
        ['/stock', 'Insumos y stock'],
        ['/reporte', 'Reporte'],
        ['/configuracion', 'Configuración del salón'],
        ['/integraciones', 'MercadoPago y WhatsApp'],
        ['/clientas', 'Clientas'],
        ['/lista-espera', 'Lista de espera'],
        ['/consentimientos', 'Textos de consentimiento'],
        ['/catalogo', 'Catálogo y reseñas (moderación)'],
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
    $rows = all('SELECT name, phone, email, created_at FROM clients WHERE tenant_id = ? AND anonymized_at IS NULL ORDER BY name',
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
