<?php
declare(strict_types=1);

function save_upload(string $field): ?string
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 3 * 1024 * 1024) {
        throw new DomainException('La foto debe pesar menos de 3 MB.');
    }
    $mime = mime_content_type($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) throw new DomainException('La foto debe ser JPG, PNG o WebP.');
    $dir = dirname(__DIR__, 2) . '/public/uploads';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        throw new DomainException('No se pudo guardar la foto.');
    }
    return '/uploads/' . $name;
}

function page_services(array $user): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'category') {
                $img = save_upload('image');
                q('INSERT INTO categories (tenant_id,name,tagline,image_path,sort,active) VALUES (?,?,?,?,?,1)',
                    [$tenantId, trim($_POST['name']), trim($_POST['tagline'] ?? ''), $img, (int)($_POST['sort'] ?? 0)]);
                flash('Categoría creada.');
            } elseif ($action === 'service') {
                $img = save_upload('image');
                $id = (int)($_POST['id'] ?? 0);
                $data = [
                    (int)$_POST['category_id'], trim($_POST['name']), trim($_POST['description'] ?? ''),
                    (int)round(((float)str_replace(',', '.', $_POST['price'] ?? '0')) * 100),
                    isset($_POST['price_from']) ? 1 : 0,
                    ($_POST['deposit_percent'] ?? '') === '' ? null : (int)$_POST['deposit_percent'],
                    max(5, (int)$_POST['duration_min']), max(0, (int)($_POST['prep_min'] ?? 0)),
                    max(0, (int)($_POST['maintenance_cycle_days'] ?? 0)),
                    (int)($_POST['sort'] ?? 0), isset($_POST['active']) ? 1 : 0,
                ];
                if ($id > 0) {
                    $existing = one('SELECT * FROM services WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
                    if (!$existing) forbid();
                    q('UPDATE services SET category_id=?,name=?,description=?,price_cents=?,price_from=?,deposit_percent=?,
                       duration_min=?,prep_min=?,maintenance_cycle_days=?,sort=?,active=?,image_path=COALESCE(?,image_path) WHERE id=? AND tenant_id=?',
                        array_merge($data, [$img, $id, $tenantId]));
                    $serviceId = $id;
                    flash('Servicio actualizado. Los turnos ya reservados no se mueven.');
                } else {
                    q('INSERT INTO services (tenant_id,category_id,name,description,price_cents,price_from,deposit_percent,
                       duration_min,prep_min,maintenance_cycle_days,sort,active,image_path) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        array_merge([$tenantId], $data, [$img]));
                    $serviceId = last_id();
                    flash('Servicio creado.');
                }
                q('DELETE FROM service_professionals WHERE service_id = ? AND tenant_id = ?', [$serviceId, $tenantId]);
                foreach (array_map('intval', $_POST['professionals'] ?? []) as $pid) {
                    $pro = one('SELECT id FROM professionals WHERE id = ? AND tenant_id = ?', [$pid, $tenantId]);
                    if ($pro) q('INSERT INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)',
                        [$tenantId, $serviceId, $pid]);
                }
                audit($tenantId, (int)$user['id'], 'service_saved', 'service', $serviceId);
            }
            redirect('/servicios');
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        }
    }

    $categories = all('SELECT * FROM categories WHERE tenant_id = ? ORDER BY sort, name', [$tenantId]);
    $services = all('SELECT s.*, c.name AS category_name FROM services s JOIN categories c ON c.id = s.category_id
                     WHERE s.tenant_id = ? ORDER BY c.sort, s.sort, s.name', [$tenantId]);
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);

    $body = page_title('Categorías y servicios', 'La duración + preparación manda en agenda y reserva.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';

    foreach ($services as $s) {
        $assigned = array_map(fn($r) => (int)$r['professional_id'],
            all('SELECT professional_id FROM service_professionals WHERE service_id = ? AND tenant_id = ?', [$s['id'], $tenantId]));
        $body .= '<details><summary>' . e($s['category_name'] . ' · ' . $s['name']) . ' — ' . money((int)$s['price_cents'])
            . ' · ' . (int)$s['duration_min'] . ' min' . ((int)$s['active'] ? '' : ' · inactivo') . '</summary>'
            . service_form($s, $categories, $pros, $assigned) . '</details>';
    }

    $body .= '<details><summary>Agregar servicio</summary>'
        . service_form(null, $categories, $pros, []) . '</details>';
    $body .= '<details><summary>Agregar categoría</summary>'
        . '<form method="post" enctype="multipart/form-data" action="/servicios">' . csrf_field()
        . '<input type="hidden" name="action" value="category">'
        . '<label>Nombre<input name="name" required placeholder="Pestañas"></label>'
        . '<label>Frase corta<input name="tagline" placeholder="Resultados que se ven"></label>'
        . '<label>Foto de portada<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>'
        . '<label>Orden<input type="number" name="sort" value="0"></label>'
        . '<p><button class="btn" type="submit">Crear categoría</button></p></form></details>';
    layout('Servicios', $body, $user);
}

function service_form(?array $s, array $categories, array $pros, array $assigned): string
{
    $h = '<form method="post" enctype="multipart/form-data" action="/servicios">' . csrf_field()
        . '<input type="hidden" name="action" value="service">'
        . '<input type="hidden" name="id" value="' . (int)($s['id'] ?? 0) . '">'
        . '<label>Nombre<input name="name" required value="' . e($s['name'] ?? '') . '"></label>'
        . '<label>Categoría<select name="category_id" required>';
    foreach ($categories as $c) {
        $sel = $s && (int)$s['category_id'] === (int)$c['id'] ? ' selected' : '';
        $h .= '<option value="' . (int)$c['id'] . '"' . $sel . '>' . e($c['name']) . '</option>';
    }
    $h .= '</select></label>'
        . '<label>Descripción<textarea name="description">' . e($s['description'] ?? '') . '</textarea></label>'
        . '<div class="row"><label>Precio $<input name="price" inputmode="decimal" value="'
        . e($s ? (string)($s['price_cents'] / 100) : '') . '"></label>'
        . '<label>Duración min<input type="number" name="duration_min" min="5" step="5" value="'
        . (int)($s['duration_min'] ?? 60) . '"></label></div>'
        . '<div class="row"><label>Preparación min<input type="number" name="prep_min" min="0" step="5" value="'
        . (int)($s['prep_min'] ?? 0) . '"></label>'
        . '<label>Seña % (vacío = general)<input type="number" name="deposit_percent" min="0" max="100" value="'
        . e($s['deposit_percent'] ?? '') . '"></label></div>'
        . '<label>Ciclo mantenimiento / próximo turno (días)<input type="number" min="0" name="maintenance_cycle_days" value="'
        . (int)($s['maintenance_cycle_days'] ?? 0) . '"><span class="muted">0 = automático: pestañas 21, color 35, corte 30, tratamiento 15. El aviso WhatsApp no se manda si ya reservó.</span></label>'
        . '<label>Foto principal<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>'
        . '<label>Quiénes lo hacen</label>';
    foreach ($pros as $p) {
        $checked = in_array((int)$p['id'], $assigned, true) ? ' checked' : '';
        $h .= '<label class="check"><input type="checkbox" name="professionals[]" value="' . (int)$p['id'] . '"' . $checked . '> '
            . e($p['name']) . '</label>';
    }
    $h .= '<label class="check"><input type="checkbox" name="price_from"' . ($s && $s['price_from'] ? ' checked' : '') . '> Precio “desde”</label>'
        . '<label class="check"><input type="checkbox" name="active"' . (!$s || $s['active'] ? ' checked' : '') . '> Activo</label>'
        . '<label>Orden<input type="number" name="sort" value="' . (int)($s['sort'] ?? 0) . '"></label>'
        . '<p><button class="btn" type="submit">Guardar servicio</button></p></form>';
    return $h;
}

function page_team(array $user): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'professional') {
                $branch = one('SELECT id FROM branches WHERE tenant_id = ? ORDER BY id LIMIT 1', [$tenantId]);
                q('INSERT INTO professionals (tenant_id,branch_id,name,specialty_public,active,sort) VALUES (?,?,?,?,1,?)',
                    [$tenantId, $branch['id'] ?? null, trim($_POST['name']), trim($_POST['specialty'] ?? ''), (int)($_POST['sort'] ?? 0)]);
                $pid = last_id();
                // Horario inicial lun-sáb 10-18, descanso 14-15; se ajusta abajo.
                for ($d = 1; $d <= 6; $d++) {
                    q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end)
                       VALUES (?,?,?,? ,?,?,?)', [$tenantId, $pid, $d, '10:00', '18:00', '14:00', '15:00']);
                }
                flash('Profesional creada con horario inicial lunes a sábado 10 a 18.');
            } elseif ($action === 'hours') {
                $pid = (int)$_POST['professional_id'];
                $pro = one('SELECT id FROM professionals WHERE id = ? AND tenant_id = ?', [$pid, $tenantId]);
                if (!$pro) forbid();
                q('DELETE FROM professional_hours WHERE professional_id = ? AND tenant_id = ?', [$pid, $tenantId]);
                for ($d = 0; $d <= 6; $d++) {
                    if (empty($_POST['works'][$d])) continue;
                    q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end)
                       VALUES (?,?,?,?,?,?,?)',
                        [$tenantId, $pid, $d, $_POST['starts'][$d], $_POST['ends'][$d],
                         ($_POST['break_start'][$d] ?? '') ?: null, ($_POST['break_end'][$d] ?? '') ?: null]);
                }
                flash('Horarios guardados. La reserva se recalcula sola.');
            } elseif ($action === 'block') {
                $pid = (int)($_POST['professional_id'] ?? 0) ?: null;
                if ($pid && !one('SELECT id FROM professionals WHERE id = ? AND tenant_id = ?', [$pid, $tenantId])) forbid();
                q('INSERT INTO blocks (tenant_id,professional_id,starts_at,ends_at,reason) VALUES (?,?,?,?,?)',
                    [$tenantId, $pid,
                     str_replace('T', ' ', $_POST['starts_at']) . ':00',
                     str_replace('T', ' ', $_POST['ends_at']) . ':00',
                     trim($_POST['reason'] ?? '')]);
                flash('Bloqueo cargado.');
            } elseif ($action === 'user') {
                $role = $_POST['role'] ?? 'employee';
                if (!in_array($role, ['owner', 'reception', 'employee'], true)) throw new DomainException('Rol inválido.');
                $pid = (int)($_POST['professional_id'] ?? 0) ?: null;
                if ($role === 'employee' && !$pid) throw new DomainException('La empleada necesita su agenda profesional.');
                if ($pid && !one('SELECT id FROM professionals WHERE id = ? AND tenant_id = ?', [$pid, $tenantId])) forbid();
                $temp = bin2hex(random_bytes(6));
                q('INSERT INTO users (tenant_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at)
                   VALUES (?,?,?,?,?,?,1,1,?)',
                    [$tenantId, $pid, trim($_POST['name']), mb_strtolower(trim($_POST['email'])),
                     password_hash($temp, PASSWORD_DEFAULT), $role, now_str()]);
                audit($tenantId, (int)$user['id'], 'user_created', 'user', last_id(), ['role' => $role]);
                // La clave temporal se muestra una sola vez a la dueña logueada.
                flash('Usuaria creada. Clave temporal (se muestra una vez): ' . $temp);
            } elseif ($action === 'deactivate_user') {
                $uid = (int)$_POST['user_id'];
                $target = one('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$uid, $tenantId]);
                if (!$target) forbid();
                if ($uid === (int)$user['id']) throw new DomainException('No podés darte de baja a vos misma.');
                q('UPDATE users SET active = 0 WHERE id = ? AND tenant_id = ?', [$uid, $tenantId]);
                revoke_user_sessions($uid);
                if ($target['professional_id']) {
                    q('UPDATE professionals SET active = 0 WHERE id = ? AND tenant_id = ?', [$target['professional_id'], $tenantId]);
                }
                audit($tenantId, (int)$user['id'], 'user_deactivated', 'user', $uid);
                flash('Baja inmediata: sesión cortada y fuera de la reserva. Reasigná sus turnos futuros desde Agenda.');
            }
            redirect('/equipo/profesionales');
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        } catch (PDOException $ex) {
            $error = 'No se pudo guardar. ¿El correo ya existe?';
        }
    }

    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? ORDER BY sort, name', [$tenantId]);
    $users = all('SELECT u.*, p.name AS professional_name FROM users u
                  LEFT JOIN professionals p ON p.id = u.professional_id
                  WHERE u.tenant_id = ? ORDER BY u.role, u.name', [$tenantId]);
    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

    $body = page_title('Profesionales y accesos', 'Horarios, bloqueos y accesos. Acuerdos y liquidaciones están en Equipo.');
    if ($error) $body .= '<div class="flash error">' . e($error) . '</div>';

    foreach ($pros as $p) {
        $hours = [];
        foreach (all('SELECT * FROM professional_hours WHERE professional_id = ? AND tenant_id = ?', [$p['id'], $tenantId]) as $h) {
            $hours[(int)$h['weekday']] = $h;
        }
        $body .= '<details><summary>' . e($p['name']) . ' · ' . e($p['specialty_public'] ?? '')
            . ((int)$p['active'] ? '' : ' · inactiva') . '</summary>'
            . '<form method="post" action="/equipo/profesionales">' . csrf_field()
            . '<input type="hidden" name="action" value="hours"><input type="hidden" name="professional_id" value="' . (int)$p['id'] . '">';
        for ($d = 0; $d <= 6; $d++) {
            $h = $hours[$d] ?? null;
            $body .= '<div class="row"><label class="check"><input type="checkbox" name="works[' . $d . ']" value="1"'
                . ($h ? ' checked' : '') . '> ' . $days[$d] . '</label>'
                . '<input type="time" name="starts[' . $d . ']" value="' . e($h['starts'] ?? '10:00') . '">'
                . '<input type="time" name="ends[' . $d . ']" value="' . e($h['ends'] ?? '18:00') . '">'
                . '<input type="time" name="break_start[' . $d . ']" value="' . e($h['break_start'] ?? '') . '" title="Descanso desde">'
                . '<input type="time" name="break_end[' . $d . ']" value="' . e($h['break_end'] ?? '') . '" title="Descanso hasta"></div>';
        }
        $body .= '<p><button class="btn" type="submit">Guardar horarios</button></p></form></details>';
    }

    $body .= '<details><summary>Agregar profesional</summary>'
        . '<form method="post" action="/equipo/profesionales">' . csrf_field() . '<input type="hidden" name="action" value="professional">'
        . '<label>Nombre<input name="name" required></label>'
        . '<label>Especialidad pública<input name="specialty" placeholder="Lashista"></label>'
        . '<p><button class="btn" type="submit">Crear profesional</button></p></form></details>';

    $body .= '<details><summary>Bloqueo / vacaciones / feriado</summary>'
        . '<form method="post" action="/equipo/profesionales">' . csrf_field() . '<input type="hidden" name="action" value="block">'
        . '<label>Profesional<select name="professional_id"><option value="">Todo el salón</option>';
    foreach ($pros as $p) $body .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
    $body .= '</select></label>'
        . '<label>Desde<input type="datetime-local" name="starts_at" required></label>'
        . '<label>Hasta<input type="datetime-local" name="ends_at" required></label>'
        . '<label>Motivo<input name="reason"></label>'
        . '<p><button class="btn" type="submit">Cargar bloqueo</button></p></form></details>';

    $body .= '<h2>Accesos</h2>';
    foreach ($users as $u) {
        $body .= '<div class="card appt"><div><strong>' . e($u['name']) . '</strong> · ' . e($u['email'])
            . '<div class="muted">' . e(role_label($u['role']))
            . ($u['professional_name'] ? ' · agenda de ' . e($u['professional_name']) : '')
            . ((int)$u['active'] ? '' : ' · dada de baja') . '</div></div>';
        if ((int)$u['active'] && (int)$u['id'] !== (int)$user['id']) {
            $body .= '<form method="post" action="/equipo/profesionales" onsubmit="return confirm(\'¿Baja inmediata? Se corta su sesión.\')">'
                . csrf_field() . '<input type="hidden" name="action" value="deactivate_user">'
                . '<input type="hidden" name="user_id" value="' . (int)$u['id'] . '">'
                . '<button class="btn danger" type="submit">Dar de baja</button></form>';
        }
        $body .= '</div>';
    }
    $body .= '<details><summary>Crear acceso</summary>'
        . '<form method="post" action="/equipo/profesionales">' . csrf_field() . '<input type="hidden" name="action" value="user">'
        . '<label>Nombre<input name="name" required></label>'
        . '<label>Correo<input type="email" name="email" required></label>'
        . '<label>Rol<select name="role"><option value="employee">Empleada</option>'
        . '<option value="reception">Recepción / caja</option><option value="owner">Dueña</option></select></label>'
        . '<label>Agenda profesional (empleada)<select name="professional_id"><option value="">—</option>';
    foreach ($pros as $p) $body .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
    $body .= '</select></label><p><button class="btn" type="submit">Crear acceso</button></p>'
        . '<p class="muted">Se genera una clave temporal que se muestra una vez y debe cambiar al ingresar.</p></form></details>';

    layout('Profesionales', $body, $user);
}

function role_label(string $role): string
{
    return match ($role) {
        'owner' => 'Dueña', 'reception' => 'Recepción / caja', 'employee' => 'Empleada', default => $role,
    };
}

function page_config(array $user): void
{
    require_role($user, ['owner']);
    $tenantId = (int)$user['tenant_id'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $window = (int)($_POST['booking_window_days'] ?? 7);
        if (!in_array($window, [3, 7, 14, 30], true)) $window = 7;
        q('UPDATE salon_settings SET booking_window_days = ?, allow_next_week = ?, deposit_percent = ?,
           cancel_hours = ?, policy_text = ?, resources_count = ?, resource_name = ?,
           no_show_threshold = ?, no_show_deposit_percent = ?, followup_hours = ?, guarantee_days = ?
           WHERE tenant_id = ?',
            [$window, isset($_POST['allow_next_week']) ? 1 : 0,
             max(0, min(100, (int)$_POST['deposit_percent'])), max(0, (int)$_POST['cancel_hours']),
             trim($_POST['policy_text'] ?? ''), max(1, (int)$_POST['resources_count']),
             trim($_POST['resource_name'] ?? 'camillas'),
             max(1, (int)($_POST['no_show_threshold'] ?? 1)),
             max(0, min(100, (int)($_POST['no_show_deposit_percent'] ?? 100))),
             max(1, (int)($_POST['followup_hours'] ?? 48)),
             max(1, (int)($_POST['guarantee_days'] ?? 7)), $tenantId]);
        for ($d = 0; $d <= 6; $d++) {
            $closed = isset($_POST['closed'][$d]) ? 1 : 0;
            $exists = opening_for($tenantId, $d);
            if ($exists) {
                q('UPDATE opening_hours SET opens = ?, closes = ?, closed = ? WHERE tenant_id = ? AND weekday = ?',
                    [$_POST['opens'][$d] ?? null, $_POST['closes'][$d] ?? null, $closed, $tenantId, $d]);
            } else {
                q('INSERT INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,?)',
                    [$tenantId, $d, $_POST['opens'][$d] ?? null, $_POST['closes'][$d] ?? null, $closed]);
            }
        }
        audit($tenantId, (int)$user['id'], 'config_saved');
        flash('Configuración guardada. Agenda y reserva se recalculan solas.');
        redirect('/configuracion');
    }
    $s = salon_settings($tenantId);
    $days = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
    $body = page_title('Configuración del salón', 'Apertura, ventana de reserva, seña y camillas.');
    $body .= '<form class="card" method="post" action="/configuracion">' . csrf_field()
        . '<h2>Apertura del estudio</h2>';
    for ($d = 0; $d <= 6; $d++) {
        $o = opening_for($tenantId, $d);
        $body .= '<div class="row"><span>' . $days[$d] . '</span>'
            . '<input type="time" name="opens[' . $d . ']" value="' . e($o['opens'] ?? '10:00') . '">'
            . '<input type="time" name="closes[' . $d . ']" value="' . e($o['closes'] ?? '18:00') . '">'
            . '<label class="check"><input type="checkbox" name="closed[' . $d . ']" value="1"'
            . ($o && (int)$o['closed'] ? ' checked' : '') . '> Cerrado</label></div>';
    }
    $body .= '<h2>Reserva pública</h2>'
        . '<label>Ventana visible<select name="booking_window_days">';
    foreach ([3 => '3 días', 7 => '7 días · 1 semana', 14 => '14 días', 30 => '30 días'] as $v => $label) {
        $body .= '<option value="' . $v . '"' . ((int)$s['booking_window_days'] === $v ? ' selected' : '') . '>' . $label . '</option>';
    }
    $body .= '</select></label>'
        . '<label class="check"><input type="checkbox" name="allow_next_week"' . ((int)$s['allow_next_week'] ? ' checked' : '')
        . '> Permitir ver la semana siguiente si no hay huecos</label>'
        . '<div class="row"><label>Seña general %<input type="number" name="deposit_percent" min="0" max="100" value="'
        . (int)$s['deposit_percent'] . '"></label>'
        . '<label>Cancelación con horas<input type="number" name="cancel_hours" min="0" value="'
        . (int)$s['cancel_hours'] . '"></label></div>'
        . '<div class="row"><label>Camillas/sillones<input type="number" name="resources_count" min="1" value="'
        . (int)$s['resources_count'] . '"></label>'
        . '<label>Nombre del recurso<input name="resource_name" value="' . e($s['resource_name']) . '"></label></div>'
        . '<h2>No-show, seguimiento y garantía</h2><div class="row">'
        . '<label>Faltas para seña reforzada<input type="number" min="1" name="no_show_threshold" value="'
        . (int)($s['no_show_threshold'] ?? 1) . '"></label>'
        . '<label>Seña reforzada %<input type="number" min="0" max="100" name="no_show_deposit_percent" value="'
        . (int)($s['no_show_deposit_percent'] ?? 100) . '"></label></div>'
        . '<div class="row"><label>Seguimiento (horas)<input type="number" min="1" name="followup_hours" value="'
        . (int)($s['followup_hours'] ?? 48) . '"></label>'
        . '<label>Garantía/retoque (días)<input type="number" min="1" name="guarantee_days" value="'
        . (int)($s['guarantee_days'] ?? 7) . '"></label></div>'
        . '<label>Política de seña/cancelación<textarea name="policy_text">' . e($s['policy_text'] ?? '') . '</textarea></label>'
        . '<p><button class="btn block" type="submit">Guardar configuración</button></p></form>';
    layout('Configuración', $body, $user);
}
