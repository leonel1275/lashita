<?php
declare(strict_types=1);

// Pantallas rebanada 3: ficha, consentimiento, espera, stock y seguimiento.

function care_consent_label(string $kind): string
{
    return match ($kind) {
        'treatment' => 'Consentimiento de servicio',
        'patch_test' => 'Prueba de parche',
        'photo' => 'Permiso de foto',
        default => $kind,
    };
}

function care_consent_status_label(?array $consent, ?array $template = null): string
{
    if (!$consent) return 'Sin registrar';
    if (!empty($consent['revoked_at']) || $consent['status'] === 'revoked') return 'Revocado';
    if ($consent['status'] === 'rejected') return 'Rechazado';
    if ($template && (int)$consent['version'] !== (int)$template['version']) {
        return 'Aceptado v' . (int)$consent['version'] . ' · hay texto nuevo v' . (int)$template['version'];
    }
    return 'Aceptado v' . (int)$consent['version'];
}

function care_patch_label(?string $status): string
{
    return match ($status) {
        'offered' => 'ofrecida', 'accepted' => 'aceptada', 'rejected' => 'rechazada',
        'not_offered' => 'no ofrecida', default => 'sin registrar',
    };
}

function care_field(string $label, string $name, $value, string $placeholder = ''): string
{
    return '<label>' . e($label) . '<input name="' . e($name) . '" value="'
        . e((string)($value ?? '')) . '" placeholder="' . e($placeholder) . '"></label>';
}

function care_textarea(string $label, string $name, $value): string
{
    return '<label>' . e($label) . '<textarea name="' . e($name) . '">'
        . e((string)($value ?? '')) . '</textarea></label>';
}

function care_profile_summary_html(?array $profile, array $client, string $role): string
{
    if (!$profile) return '<p class="muted">Todavía no hay ficha técnica cargada.</p>';
    if ($role === 'reception') {
        $h = '<p><strong>Operativo:</strong> ';
        $h .= $client['allergy'] ? 'alergia registrada' : 'sin alergia registrada';
        if (!empty($profile['maintenance_days'])) {
            $h .= ' · mantenimiento sugerido cada ' . (int)$profile['maintenance_days'] . ' días';
        }
        return $h . '.</p><p class="muted">Fórmula, mapping, fotos y notas sensibles no se muestran en recepción.</p>';
    }
    $rows = [
        'Set' => $profile['lash_set'], 'Curvatura' => $profile['lash_curl'],
        'Largo' => $profile['lash_length'], 'Grosor' => $profile['lash_thickness'],
        'Mapping' => $profile['lash_mapping'], 'Adhesivo' => $profile['lash_adhesive'],
        'Mantenimiento' => $profile['maintenance_days'] ? $profile['maintenance_days'] . ' días' : null,
        'Fórmula color' => $profile['hair_formula'], 'Tonos' => $profile['hair_tones'],
        'Proporciones' => $profile['hair_proportions'], 'Revelador' => $profile['hair_developer'],
        'Procesado' => $profile['hair_processing_min'] ? $profile['hair_processing_min'] . ' min' : null,
    ];
    $h = '<table>';
    foreach ($rows as $label => $value) {
        if ($value === null || $value === '') continue;
        $h .= '<tr><td><strong>' . e($label) . '</strong></td><td>' . e((string)$value) . '</td></tr>';
    }
    $h .= '</table>';
    if (!empty($profile['notes_visible'])) {
        $h .= '<p><strong>Nota visible:</strong> ' . e($profile['notes_visible']) . '</p>';
    }
    if ($role === 'owner' && !empty($profile['notes_internal'])) {
        $h .= '<p class="muted"><strong>Nota interna (solo dueña):</strong> '
            . e($profile['notes_internal']) . '</p>';
    }
    return $h;
}

function care_profile_form_html(array $user, array $client, ?array $profile): string
{
    $p = $profile ?? [];
    $h = '<details><summary>Editar ficha técnica</summary>'
        . '<form method="post" action="/clienta/' . (int)$client['id'] . '/ficha">' . csrf_field()
        . '<h3>Pestañas</h3><div class="row">'
        . care_field('Set', 'lash_set', $p['lash_set'] ?? '')
        . care_field('Curvatura', 'lash_curl', $p['lash_curl'] ?? '')
        . '</div><div class="row">'
        . care_field('Largo', 'lash_length', $p['lash_length'] ?? '')
        . care_field('Grosor', 'lash_thickness', $p['lash_thickness'] ?? '')
        . '</div>'
        . care_field('Mapping', 'lash_mapping', $p['lash_mapping'] ?? '')
        . care_field('Adhesivo', 'lash_adhesive', $p['lash_adhesive'] ?? '')
        . care_field('Alergias', 'allergy', $client['allergy'] ?? '', 'Ej. látex, cianoacrilato')
        . '<label>Mantenimiento sugerido (días)<input type="number" min="0" name="maintenance_days" value="'
        . e((string)($p['maintenance_days'] ?? '')) . '"></label>'
        . '<h3>Peluquería</h3>'
        . care_textarea('Fórmula de color', 'hair_formula', $p['hair_formula'] ?? '')
        . '<div class="row">'
        . care_field('Tonos', 'hair_tones', $p['hair_tones'] ?? '')
        . care_field('Proporciones', 'hair_proportions', $p['hair_proportions'] ?? '')
        . '</div><div class="row">'
        . care_field('Revelador', 'hair_developer', $p['hair_developer'] ?? '')
        . '<label>Procesado (min)<input type="number" min="0" name="hair_processing_min" value="'
        . e((string)($p['hair_processing_min'] ?? '')) . '"></label></div>'
        . care_textarea('Nota visible para equipo/clienta', 'notes_visible',
            $p['notes_visible'] ?? $client['notes_visible'] ?? '');
    if ($user['role'] === 'owner') {
        $h .= care_textarea('Nota interna (solo dueña)', 'notes_internal',
            $p['notes_internal'] ?? $client['notes_internal'] ?? '');
    }
    return $h . '<p><button class="btn block" type="submit">Guardar ficha</button></p></form></details>';
}

function care_visit_form_html(array $user, array $client, ?array $profile, array $history): string
{
    $p = $profile ?? [];
    $h = '<details><summary>Registrar visita / reutilizar última fórmula</summary>'
        . '<form method="post" action="/clienta/' . (int)$client['id'] . '/visita">' . csrf_field()
        . '<label>Turno vinculado<select name="appointment_id"><option value="">Sin turno / visita manual</option>';
    foreach ($history as $a) {
        if ($user['role'] === 'employee'
            && (int)$a['professional_id'] !== (int)($user['professional_id'] ?? 0)) continue;
        $h .= '<option value="' . (int)$a['id'] . '">' . e(fmt_dt($a['starts_at']) . ' · '
            . ($a['services_label'] ?? '') . ' · ' . $a['professional_name']) . '</option>';
    }
    $h .= '</select></label>'
        . care_field('Servicio', 'service_label', '')
        . '<div class="row">'
        . care_field('Set', 'lash_set', $p['lash_set'] ?? '')
        . care_field('Curvatura', 'lash_curl', $p['lash_curl'] ?? '')
        . '</div><div class="row">'
        . care_field('Largo', 'lash_length', $p['lash_length'] ?? '')
        . care_field('Grosor', 'lash_thickness', $p['lash_thickness'] ?? '')
        . '</div>'
        . care_field('Mapping', 'lash_mapping', $p['lash_mapping'] ?? '')
        . care_field('Adhesivo', 'lash_adhesive', $p['lash_adhesive'] ?? '')
        . care_textarea('Fórmula de color (viene precargada la última)', 'hair_formula', $p['hair_formula'] ?? '')
        . '<div class="row">'
        . care_field('Tonos', 'hair_tones', $p['hair_tones'] ?? '')
        . care_field('Proporciones', 'hair_proportions', $p['hair_proportions'] ?? '')
        . '</div><div class="row">'
        . care_field('Revelador', 'hair_developer', $p['hair_developer'] ?? '')
        . '<label>Procesado (min)<input type="number" min="0" name="hair_processing_min" value="'
        . e((string)($p['hair_processing_min'] ?? '')) . '"></label></div>'
        . care_textarea('Productos usados', 'products_used', '')
        . care_textarea('Nota visible', 'notes_visible', $p['notes_visible'] ?? '');
    if ($user['role'] === 'owner') {
        $h .= care_textarea('Nota interna (solo dueña)', 'notes_internal', '');
    }
    return $h . '<p><button class="btn block" type="submit">Guardar visita</button></p></form></details>';
}

function care_consent_html(array $user, array $client): string
{
    $tenantId = (int)$user['tenant_id'];
    care_ensure_consent_templates($tenantId, (int)$user['id']);
    $h = '<div class="card"><h2>Consentimiento y prueba de parche</h2>';
    foreach (array_keys(care_consent_defaults()) as $kind) {
        $template = care_active_template($tenantId, $kind);
        $latest = care_latest_consent($tenantId, (int)$client['id'], $kind);
        $h .= '<p><strong>' . e(care_consent_label($kind)) . ':</strong> '
            . '<span class="badge' . ($latest && $latest['status'] === 'accepted' && empty($latest['revoked_at']) ? ' ok' : ' warn') . '">'
            . e(care_consent_status_label($latest, $template)) . '</span>';
        if ($latest) {
            $h .= '<br><span class="muted">' . e(fmt_dt($latest['recorded_at']))
                . ' · canal ' . e($latest['channel']) . '</span>';
            if ($kind === 'patch_test') {
                $h .= '<br><span class="muted">Parche: ' . e(care_patch_label($latest['patch_status'])) . '</span>';
            }
        }
        $h .= '</p><details><summary>Ver texto v' . (int)$template['version'] . '</summary>'
            . '<p><strong>' . e($template['title']) . '</strong></p><p>' . e($template['body']) . '</p></details>';

        $canRecord = in_array($user['role'], ['owner', 'reception'], true)
            || ($user['role'] === 'employee' && $kind === 'patch_test');
        if ($canRecord && empty($client['anonymized_at'])) {
            $h .= '<form method="post" action="/clienta/' . (int)$client['id'] . '/consentimiento">'
                . csrf_field()
                . '<input type="hidden" name="kind" value="' . e($kind) . '">';
            if ($kind === 'patch_test') {
                $h .= '<label>Prueba de parche<select name="patch_status">'
                    . '<option value="offered">Ofrecida, esperando decisión</option>'
                    . '<option value="accepted">Aceptada</option>'
                    . '<option value="rejected">Rechazada</option>'
                    . '<option value="not_offered">No ofrecida</option></select></label>';
            }
            $h .= '<div class="row">'
                . '<button class="btn secondary" name="status" value="accepted" type="submit">Registrar aceptación</button>'
                . '<button class="btn danger" name="status" value="rejected" type="submit">Registrar rechazo</button>'
                . '</div></form>';
        }
        if ($user['role'] === 'owner' && $latest && $latest['status'] === 'accepted'
            && empty($latest['revoked_at'])) {
            $h .= '<form method="post" action="/clienta/' . (int)$client['id'] . '/consentimiento/revocar">'
                . csrf_field() . '<input type="hidden" name="kind" value="' . e($kind) . '">'
                . '<label>Motivo de revocación<input name="reason" required placeholder="Pedido de la clienta"></label>'
                . '<p><button class="btn danger" type="submit">Revocar ' . e(care_consent_label($kind)) . '</button></p></form>';
        }
    }
    if ($user['role'] === 'employee') {
        $h .= '<p class="muted">Consentimientos en solo lectura. Solo podés registrar la prueba de parche de tu clienta.</p>';
    }
    return $h . '</div>';
}

function care_followups_html(array $user, ?int $clientId = null): string
{
    $tenantId = (int)$user['tenant_id'];
    $sql = "SELECT f.*, c.name AS client_name, p.name AS professional_name
            FROM followup_tasks f
            JOIN clients c ON c.id = f.client_id
            LEFT JOIN professionals p ON p.id = f.professional_id
            WHERE f.tenant_id = ? AND f.status = 'pending'";
    $params = [$tenantId];
    if ($clientId) { $sql .= ' AND f.client_id = ?'; $params[] = $clientId; }
    if ($user['role'] === 'employee') {
        $sql .= ' AND f.professional_id = ?';
        $params[] = (int)($user['professional_id'] ?? 0);
    }
    $rows = all($sql . ' ORDER BY f.due_at, f.id LIMIT 20', $params);
    if (!$rows) return '';
    $labels = ['followup_48h' => 'Seguimiento 48 h', 'guarantee' => 'Garantía/retoque',
        'next_appointment' => 'Próximo turno sugerido'];
    $h = '<div class="card"><h2>Seguimiento y próximo turno</h2>';
    foreach ($rows as $r) {
        $h .= '<p><strong>' . e($labels[$r['type']] ?? $r['type']) . '</strong> · '
            . e($r['client_name']) . ' · vence ' . e(fmt_dt($r['due_at']));
        if ($r['suggested_date']) $h .= ' · fecha sugerida ' . e($r['suggested_date']);
        $h .= '<br><span class="muted">' . e($r['note'] ?? '')
            . ' Aviso simulado, sin WhatsApp real.</span></p>'
            . '<form method="post" action="/seguimiento/' . (int)$r['id'] . '/listo">' . csrf_field()
            . '<button class="btn secondary" type="submit">Marcar listo</button></form>';
    }
    return $h . '</div>';
}

function care_client_or_forbid(array $user, int $id): array
{
    try {
        return care_client_for_user($user, $id, true);
    } catch (DomainException $ex) {
        forbid($ex->getMessage());
    }
}

function page_client_care(array $user, int $id): void
{
    $client = care_client_or_forbid($user, $id);
    $tenantId = (int)$user['tenant_id'];
    $profile = care_profile($tenantId, $id);
    $history = appt_query($user, 'a.client_id = ?', [$id]);
    $visits = all('SELECT v.*, p.name AS professional_name
                   FROM client_visits v
                   LEFT JOIN professionals p ON p.id = v.professional_id
                   WHERE v.tenant_id = ? AND v.client_id = ?
                   ORDER BY v.visit_at DESC, v.id DESC LIMIT 30', [$tenantId, $id]);
    $phone = $user['role'] === 'employee' ? care_mask_phone($client['phone'] ?? '') : ($client['phone'] ?? '');
    $sub = trim($phone . ($user['role'] !== 'employee' && $client['email'] ? ' · ' . $client['email'] : ''));
    $body = page_title($client['name'], $sub);
    if (!empty($client['anonymized_at'])) {
        $body .= '<div class="flash error">Clienta anonimizada. Quedan solo ventas/turnos sin datos personales.</div>';
    }
    $body .= '<div class="card"><h2>Ficha técnica</h2>';
    if ($client['allergy']) {
        $body .= $user['role'] === 'reception'
            ? '<p><span class="badge warn">⚠ Alergia registrada · detalle solo para profesional/dueña</span></p>'
            : '<p><span class="badge warn">⚠ Alergia: ' . e($client['allergy']) . '</span></p>';
    }
    if (in_array($user['role'], ['owner', 'reception'], true)) {
        $settings = salon_settings($tenantId);
        $body .= '<p>Faltas sin aviso: <strong>' . (int)$client['no_show_count'] . '</strong>'
            . ' · Deuda: <strong>' . money((int)$client['debt_cents']) . '</strong>';
        if (care_client_requires_deposit($client, $settings)) {
            $body .= ' · <span class="badge warn">Próxima reserva con seña '
                . (int)$settings['no_show_deposit_percent'] . '%</span>';
        }
        $body .= '</p>';
        if ($user['role'] === 'owner' && !empty($client['notes_internal'])) {
            $body .= '<p class="muted">Nota interna: ' . e($client['notes_internal']) . '</p>';
        }
    } elseif ($user['role'] === 'employee') {
        $settings = salon_settings($tenantId);
        if (care_client_requires_deposit($client, $settings)) {
            $body .= '<p><span class="badge warn">Reserva con seña reforzada</span></p>';
        }
    }
    $body .= care_profile_summary_html($profile, $client, $user['role']);
    if (in_array($user['role'], ['owner', 'employee'], true) && empty($client['anonymized_at'])) {
        $body .= care_profile_form_html($user, $client, $profile);
        $body .= care_visit_form_html($user, $client, $profile, $history);
    }
    $body .= '</div>';

    if (in_array($user['role'], ['owner', 'reception'], true)) {
        $body .= credit_summary_html(client_credit_summary($tenantId, $id));
    }
    $body .= care_consent_html($user, $client);

    // Fotos privadas: recepción solo ve estado del permiso, no la galería.
    $photoTemplate = care_active_template($tenantId, 'photo');
    $photoConsent = care_latest_consent($tenantId, $id, 'photo');
    $photoOk = care_consent_is_current($photoConsent, $photoTemplate);
    $body .= '<div class="card"><h2>Fotos de resultado</h2>';
    if (!$photoOk) {
        $body .= '<p class="muted">Sin permiso de foto vigente: la subida está bloqueada.</p>';
    } elseif ($user['role'] === 'reception') {
        $body .= '<p>Permiso de foto vigente. La galería no se muestra en recepción.</p>';
    } else {
        $photos = all('SELECT * FROM client_photos
                       WHERE tenant_id = ? AND client_id = ? AND revoked_at IS NULL
                       ORDER BY id DESC LIMIT 12', [$tenantId, $id]);
        foreach ($photos as $photo) {
            $body .= '<p><img src="/clienta/' . $id . '/foto/' . (int)$photo['id']
                . '" alt="Foto de resultado con permiso" style="max-width:100%;border-radius:14px">'
                . '<br><span class="muted">' . e(fmt_dt($photo['created_at']))
                . ($photo['public_allowed'] ? ' · publicación permitida' : ' · solo ficha privada')
                . '</span></p>';
        }
        if (!$photos) $body .= '<p class="muted">Todavía no hay fotos guardadas.</p>';
        if (empty($client['anonymized_at'])) {
            $body .= '<form method="post" enctype="multipart/form-data" action="/clienta/' . $id . '/foto">'
                . csrf_field()
                . '<label>Subir foto con permiso<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>'
                . '<label class="check"><input type="checkbox" name="public_allowed" value="1"> '
                . 'La clienta también permite publicarla</label>'
                . '<p><button class="btn" type="submit">Guardar foto privada</button></p></form>';
        }
    }
    $body .= '</div>';

    $body .= care_followups_html($user, $id);

    $body .= '<h2>Visitas registradas</h2>';
    foreach ($visits as $v) {
        $body .= '<div class="card"><p><strong>' . e(fmt_dt($v['visit_at'])) . '</strong> · '
            . e($v['service_label'] ?? 'Visita')
            . ($v['professional_name'] ? ' · con ' . e($v['professional_name']) : '') . '</p>';
        if ($user['role'] !== 'reception') {
            $details = array_filter([
                $v['lash_set'], $v['lash_curl'] ? 'curvatura ' . $v['lash_curl'] : null,
                $v['lash_length'], $v['lash_thickness'], $v['lash_mapping'], $v['lash_adhesive'],
                $v['hair_formula'], $v['hair_tones'], $v['hair_proportions'],
                $v['hair_developer'], $v['hair_processing_min'] ? $v['hair_processing_min'] . ' min' : null,
                $v['products_used'] ? 'Productos: ' . $v['products_used'] : null,
            ]);
            if ($details) $body .= '<p>' . e(implode(' · ', $details)) . '</p>';
            if (!empty($v['notes_visible'])) $body .= '<p>' . e($v['notes_visible']) . '</p>';
            if ($user['role'] === 'owner' && !empty($v['notes_internal'])) {
                $body .= '<p class="muted">Nota interna: ' . e($v['notes_internal']) . '</p>';
            }
        }
        $body .= '</div>';
    }
    if (!$visits) $body .= '<div class="card">Sin visitas técnicas registradas.</div>';

    $body .= '<h2>Historial de turnos</h2>';
    foreach ($history as $a) $body .= appt_card($a, true, $user);
    if (!$history) $body .= '<div class="card">Sin turnos todavía.</div>';

    if ($user['role'] === 'owner' && empty($client['anonymized_at'])) {
        $body .= '<details><summary>Privacidad: anonimizar clienta</summary>'
            . '<form method="post" action="/clienta/' . $id . '/anonimizar" '
            . 'onsubmit="return confirm(\'¿Anonimizar datos personales? Las ventas quedan sin identidad.\')">'
            . csrf_field()
            . '<label>Motivo / pedido registrado<input name="reason" required placeholder="Pedido de la clienta"></label>'
            . '<p class="muted">Borra nombre, contacto, alergias, ficha, notas y fotos. '
            . 'Conserva ventas y turnos anonimizados para caja/auditoría.</p>'
            . '<p><button class="btn danger" type="submit">Anonimizar datos personales</button></p></form></details>';
    }
    layout('Ficha', $body, $user);
}

function action_client_profile(array $user, int $id): void
{
    csrf_check();
    try {
        care_save_profile($user, $id, $_POST);
        flash('Ficha técnica guardada.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_client_visit(array $user, int $id): void
{
    csrf_check();
    try {
        care_add_visit($user, $id, $_POST);
        flash('Visita registrada y ficha actualizada.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_client_consent(array $user, int $id): void
{
    csrf_check();
    $kind = $_POST['kind'] ?? '';
    if (!in_array($user['role'], ['owner', 'reception'], true)
        && !($user['role'] === 'employee' && $kind === 'patch_test')) {
        forbid('Solo registrás la prueba de parche de tu clienta.');
    }
    care_client_or_forbid($user, $id);
    try {
        care_record_consent((int)$user['tenant_id'], $id, $kind, $_POST['status'] ?? '',
            'panel_' . $user['role'], null,
            $kind === 'patch_test' ? ($_POST['patch_status'] ?? 'offered') : null,
            (int)$user['id']);
        flash('Consentimiento registrado con versión, fecha y canal.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_client_consent_revoke(array $user, int $id): void
{
    require_role($user, ['owner']);
    csrf_check();
    care_client_or_forbid($user, $id);
    try {
        care_revoke_consent((int)$user['tenant_id'], $id, $_POST['kind'] ?? '',
            trim($_POST['reason'] ?? ''), (int)$user['id'], 'panel_owner');
        flash('Consentimiento revocado. Si era foto, la galería quedó bloqueada.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_client_photo_upload(array $user, int $id): void
{
    csrf_check();
    try {
        care_store_client_photo($user, $id, $_FILES['photo'] ?? [],
            (int)($_POST['visit_id'] ?? 0) ?: null,
            (int)($_POST['appointment_id'] ?? 0) ?: null,
            !empty($_POST['public_allowed']));
        flash('Foto guardada en ficha privada con permiso vigente.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_client_photo_view(array $user, int $clientId, int $photoId): void
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) forbid();
    care_client_or_forbid($user, $clientId);
    $photo = one('SELECT * FROM client_photos
                  WHERE id = ? AND tenant_id = ? AND client_id = ? AND revoked_at IS NULL',
        [$photoId, (int)$user['tenant_id'], $clientId]);
    if (!$photo) { http_response_code(404); exit('Foto no encontrada'); }
    $template = care_active_template((int)$user['tenant_id'], 'photo');
    $consent = care_latest_consent((int)$user['tenant_id'], $clientId, 'photo');
    if (!care_consent_is_current($consent, $template)) {
        http_response_code(403);
        exit('Permiso de foto revocado o vencido.');
    }
    $path = care_photo_dir() . '/' . basename($photo['storage_name']);
    if (!is_file($path)) { http_response_code(404); exit('Foto no encontrada'); }
    audit((int)$user['tenant_id'], (int)$user['id'], 'client_photo_viewed', 'client', $clientId,
        ['photo_id' => $photoId]);
    header('Content-Type: ' . $photo['mime']);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($path);
    exit;
}

function action_client_anonymize(array $user, int $id): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        care_anonymize_client($user, $id, trim($_POST['reason'] ?? ''));
        flash('Clienta anonimizada. Ventas conservadas sin identidad.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/clienta/' . $id);
}

function action_appointment_no_show(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    try {
        care_mark_no_show($user, $id, trim($_POST['reason'] ?? ''),
            parse_money_cents($_POST['debt'] ?? ''));
        flash('No-show registrado. Próxima reserva con seña reforzada según configuración.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/turno/' . $id);
}

function action_followup_done(array $user, int $id): void
{
    csrf_check();
    $sql = "UPDATE followup_tasks SET status = 'done', resolved_at = ?, resolved_by = ?
            WHERE id = ? AND tenant_id = ? AND status = 'pending'";
    $params = [now_str(), (int)$user['id'], $id, (int)$user['tenant_id']];
    if ($user['role'] === 'employee') {
        $sql .= ' AND professional_id = ?';
        $params[] = (int)($user['professional_id'] ?? 0);
    }
    $st = q($sql, $params);
    if ($st->rowCount() === 0) forbid('Ese seguimiento no es tuyo o ya está listo.');
    audit((int)$user['tenant_id'], (int)$user['id'], 'followup_done', 'followup_task', $id);
    flash('Seguimiento marcado listo.');
    redirect($_SERVER['HTTP_REFERER'] ?? '/');
}

function care_waitlist_status_label(string $status): string
{
    return match ($status) {
        'waiting' => 'Esperando', 'offered' => 'Hueco ofrecido',
        'accepted' => 'Aceptó', 'cancelled' => 'Cancelada', default => $status,
    };
}

function page_waitlist(array $user): void
{
    $tenantId = (int)$user['tenant_id'];
    care_expire_pending_deposits($tenantId);
    $body = page_title('Lista de espera',
        $user['role'] === 'employee'
            ? 'Solo ofertas de tu agenda, sin teléfonos completos.'
            : 'Orden justo por llegada. La oferta vence en 30 minutos.');
    $body .= notifications_html($user);

    if ($user['role'] === 'employee') {
        $offers = all("SELECT o.*, w.name AS client_name, w.phone AS client_phone
                       FROM waitlist_offers o JOIN waitlist w ON w.id = o.waitlist_id
                       WHERE o.tenant_id = ? AND o.professional_id = ?
                         AND o.status = 'offered' AND o.expires_at > ?
                       ORDER BY o.expires_at, o.id",
            [$tenantId, (int)($user['professional_id'] ?? 0), now_str()]);
        foreach ($offers as $o) {
            $body .= '<div class="card"><p><strong>' . e(fmt_dt($o['starts_at'])) . '</strong> · '
                . e($o['client_name']) . ' · ' . e(care_mask_phone($o['client_phone'])) . '</p>'
                . '<p class="muted">Oferta vence ' . e(fmt_dt($o['expires_at']))
                . '. Aviso simulado por WhatsApp.</p></div>';
        }
        if (!$offers) $body .= '<div class="card">No tenés ofertas vigentes de tu agenda.</div>';
        layout('Lista de espera', $body, $user);
        return;
    }

    require_role($user, ['owner', 'reception']);
    $entries = all("SELECT w.*, p.name AS professional_name
                    FROM waitlist w
                    LEFT JOIN professionals p ON p.id = w.professional_id
                    WHERE w.tenant_id = ? AND w.status IN ('waiting','offered')
                    ORDER BY w.created_at ASC, w.id ASC", [$tenantId]);
    foreach ($entries as &$entryRow) {
        $svc = services_by_ids($tenantId, array_map('intval', explode(',', $entryRow['service_ids'] ?: '0')));
        $entryRow['services_label'] = implode(' + ', array_map(fn($x) => $x['name'], $svc));
    }
    unset($entryRow);
    $offers = all("SELECT o.*, w.name AS client_name, w.phone AS client_phone,
                      p.name AS professional_name
                   FROM waitlist_offers o
                   JOIN waitlist w ON w.id = o.waitlist_id
                   JOIN professionals p ON p.id = o.professional_id
                   WHERE o.tenant_id = ? AND o.status = 'offered' AND o.expires_at > ?
                   ORDER BY o.expires_at, o.id", [$tenantId, now_str()]);

    if ($offers) {
        $body .= '<h2>Ofertas vigentes</h2>';
        foreach ($offers as $o) {
            $body .= '<div class="card"><p><strong>' . e(fmt_dt($o['starts_at'])) . '</strong> con '
                . e($o['professional_name']) . ' · ' . e($o['client_name']) . ' · '
                . e($o['client_phone']) . '</p><p class="muted">Vence '
                . e(fmt_dt($o['expires_at'])) . ' · aviso simulado por WhatsApp.</p>';
            if (is_staging()) {
                $body .= '<form method="post" action="/lista-espera/oferta/' . (int)$o['id'] . '/vencer">'
                    . csrf_field()
                    . '<button class="btn secondary" type="submit">Vencer ahora y pasar a la siguiente (staging)</button></form>';
            }
            $body .= '</div>';
        }
    }

    $body .= '<h2>Esperando</h2>';
    foreach ($entries as $w) {
        $body .= '<div class="card appt"><div><strong>' . e($w['name']) . '</strong> · '
            . e($w['phone']) . '<div>' . e($w['services_label'] ?? 'Servicio')
            . ($w['professional_name'] ? ' · prefiere ' . e($w['professional_name']) : ' · sin preferencia')
            . '</div><div class="muted">Desde ' . e(fmt_dt($w['created_at']));
        if ($w['preferred_weekdays']) {
            $dayNames = [0 => 'Dom', 1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb'];
            $days = array_map(fn($d) => $dayNames[(int)$d] ?? $d,
                explode(',', $w['preferred_weekdays']));
            $body .= ' · días ' . e(implode(', ', $days));
        }
        if ($w['time_from'] || $w['time_to']) {
            $body .= ' · ' . e(($w['time_from'] ?? '—') . ' a ' . ($w['time_to'] ?? '—'));
        }
        $body .= '</div><span class="badge">' . e(care_waitlist_status_label($w['status'])) . '</span></div>'
            . '<form method="post" action="/lista-espera/' . (int)$w['id'] . '/cancelar">'
            . csrf_field() . '<button class="btn danger" type="submit">Cancelar</button></form></div>';
    }
    if (!$entries) $body .= '<div class="card">Nadie esperando.</div>';

    $services = all('SELECT * FROM services WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $pros = all('SELECT * FROM professionals WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $body .= '<details><summary>Anotar clienta desde el panel</summary>'
        . '<form method="post" action="/lista-espera">' . csrf_field()
        . '<label>Nombre<input name="name" required></label>'
        . '<label>Teléfono<input name="phone" required></label>'
        . '<label>Servicios</label>';
    foreach ($services as $s) {
        $body .= '<label class="check"><input type="checkbox" name="services[]" value="' . (int)$s['id'] . '"> '
            . e($s['name']) . '</label>';
    }
    $body .= '<label>Profesional preferida<select name="professional_id">'
        . '<option value="0">Sin preferencia</option>';
    foreach ($pros as $p) $body .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
    $body .= '</select></label><label>Días preferidos</label><div class="row">';
    foreach ([1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 0 => 'Dom'] as $d => $label) {
        $body .= '<label class="check"><input type="checkbox" name="weekdays[]" value="' . $d . '"> ' . $label . '</label>';
    }
    $body .= '</div><div class="row">'
        . '<label>Desde hora<input type="time" name="time_from"></label>'
        . '<label>Hasta hora<input type="time" name="time_to"></label></div>'
        . '<div class="row"><label>Fecha desde<input type="date" name="earliest_date"></label>'
        . '<label>Fecha hasta<input type="date" name="latest_date"></label></div>'
        . '<p><button class="btn block" type="submit">Anotar en lista de espera</button></p></form></details>';

    $body .= '<details><summary>Ofrecer un hueco liberado</summary>'
        . '<form method="post" action="/lista-espera/ofrecer">' . csrf_field()
        . '<label>Profesional<select name="professional_id" required>';
    foreach ($pros as $p) $body .= '<option value="' . (int)$p['id'] . '">' . e($p['name']) . '</option>';
    $body .= '</select></label><label>Servicios del hueco</label>';
    foreach ($services as $s) {
        $body .= '<label class="check"><input type="checkbox" name="services[]" value="' . (int)$s['id'] . '"> '
            . e($s['name']) . '</label>';
    }
    $body .= '<label>Fecha y hora del hueco<input type="datetime-local" name="starts_at" required></label>'
        . '<p class="muted">Se ofrece a la primera persona compatible. Vence en 30 minutos.</p>'
        . '<p><button class="btn block" type="submit">Ofrecer hueco</button></p></form></details>';

    layout('Lista de espera', $body, $user);
}

function action_waitlist_create_panel(array $user): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    try {
        care_waitlist_create((int)$user['tenant_id'], trim($_POST['name'] ?? ''),
            trim($_POST['phone'] ?? ''), array_map('intval', $_POST['services'] ?? []),
            (int)($_POST['professional_id'] ?? 0) ?: null,
            ['weekdays' => $_POST['weekdays'] ?? [], 'time_from' => $_POST['time_from'] ?? '',
             'time_to' => $_POST['time_to'] ?? '', 'earliest_date' => $_POST['earliest_date'] ?? '',
             'latest_date' => $_POST['latest_date'] ?? ''],
            'panel', (int)$user['id']);
        flash('Clienta anotada en lista de espera.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/lista-espera');
}

function action_waitlist_offer_panel(array $user): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $start = str_replace('T', ' ', $_POST['starts_at'] ?? '') . ':00';
    $offer = care_offer_next_for_slot((int)$user['tenant_id'],
        (int)($_POST['professional_id'] ?? 0),
        array_map('intval', $_POST['services'] ?? []), $start);
    flash($offer
        ? 'Hueco ofrecido a la primera persona compatible. Vence en 30 minutos.'
        : 'No hay persona compatible o ese hueco ya no está libre.',
        $offer ? 'ok' : 'error');
    redirect('/lista-espera');
}

function action_waitlist_cancel_panel(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    $entry = one('SELECT * FROM waitlist WHERE id = ? AND tenant_id = ?', [$id, (int)$user['tenant_id']]);
    if (!$entry) forbid();
    $offers = all("SELECT * FROM waitlist_offers
                   WHERE tenant_id = ? AND waitlist_id = ? AND status = 'offered'",
        [(int)$user['tenant_id'], $id]);
    tx(function () use ($user, $id) {
        q("UPDATE waitlist_offers SET status = 'cancelled', resolved_at = ?
           WHERE tenant_id = ? AND waitlist_id = ? AND status = 'offered'",
            [now_str(), (int)$user['tenant_id'], $id]);
        q("UPDATE waitlist SET status = 'cancelled', cancelled_at = ?
           WHERE id = ? AND tenant_id = ?", [now_str(), $id, (int)$user['tenant_id']]);
        audit((int)$user['tenant_id'], (int)$user['id'], 'waitlist_cancelled_panel', 'waitlist', $id);
    });
    foreach ($offers as $offer) {
        care_offer_next_for_slot((int)$offer['tenant_id'], (int)$offer['professional_id'],
            array_map('intval', explode(',', $offer['service_ids'])), $offer['starts_at'],
            $offer['source_appointment_id'] ? (int)$offer['source_appointment_id'] : null, $id);
    }
    flash('Lista de espera cancelada.');
    redirect('/lista-espera');
}

function action_waitlist_offer_expire_staging(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    if (!is_staging()) { http_response_code(404); exit('No encontrado'); }
    csrf_check();
    q("UPDATE waitlist_offers SET expires_at = ?
       WHERE id = ? AND tenant_id = ? AND status = 'offered'",
        [date('Y-m-d H:i:s', time() - 60), $id, (int)$user['tenant_id']]);
    care_expire_waitlist_offers((int)$user['tenant_id']);
    flash('Oferta vencida en staging. Pasó a la siguiente persona compatible si había.');
    redirect('/lista-espera');
}

function page_stock(array $user): void
{
    require_role($user, ['owner', 'reception']);
    $tenantId = (int)$user['tenant_id'];
    $items = all('SELECT * FROM stock_items WHERE tenant_id = ? AND active = 1 ORDER BY kind, name',
        [$tenantId]);
    $body = page_title('Insumos y stock', 'Insumos de uso y productos de venta. Ajuste siempre con motivo.');
    $low = array_filter($items, fn($i) => (int)$i['qty'] <= (int)$i['min_qty']);
    if ($low) {
        $body .= '<div class="flash error">Stock bajo: '
            . e(implode(', ', array_map(fn($i) => $i['name'], $low))) . '</div>';
    }
    foreach ($items as $item) {
        $body .= '<div class="card"><p><strong>' . e($item['name']) . '</strong> · '
            . e($item['kind'] === 'use' ? 'Uso interno' : 'Venta') . '</p>'
            . '<p><span class="price">' . (int)$item['qty'] . ' ' . e($item['unit']) . '</span>'
            . ' · alerta desde ' . (int)$item['min_qty'];
        if ((int)$item['qty'] <= (int)$item['min_qty']) $body .= ' <span class="badge warn">Stock bajo</span>';
        $body .= '</p><form method="post" action="/stock/' . (int)$item['id'] . '/ajustar">' . csrf_field()
            . '<div class="row"><label>Ajuste (+ entra / − sale)<input type="number" name="delta" required placeholder="-1"></label>'
            . '<label>Tipo<select name="type"><option value="adjustment">Ajuste</option><option value="purchase">Compra</option>'
            . '<option value="use">Uso</option><option value="sale">Venta</option>'
            . '<option value="count">Conteo físico</option></select></label></div>'
            . '<label>Motivo obligatorio<input name="reason" required placeholder="Ej. usado en set completo"></label>'
            . '<p><button class="btn secondary" type="submit">Registrar movimiento</button></p></form></div>';
    }
    if (!$items) $body .= '<div class="card">Sin insumos cargados.</div>';
    if ($user['role'] === 'owner') {
        $body .= '<details><summary>Agregar insumo/producto</summary>'
            . '<form method="post" action="/stock">' . csrf_field()
            . '<label>Nombre<input name="name" required></label>'
            . '<div class="row"><label>Tipo<select name="kind"><option value="use">Uso interno</option>'
            . '<option value="sale">Venta</option></select></label>'
            . '<label>Unidad<input name="unit" value="unidad"></label></div>'
            . '<div class="row"><label>Cantidad inicial<input type="number" min="0" name="qty" value="0"></label>'
            . '<label>Alerta stock bajo<input type="number" min="0" name="min_qty" value="1"></label></div>'
            . '<p><button class="btn block" type="submit">Crear insumo</button></p></form></details>';
    }
    $movements = all('SELECT m.*, i.name AS item_name FROM stock_movements m
                      JOIN stock_items i ON i.id = m.stock_item_id
                      WHERE m.tenant_id = ? ORDER BY m.id DESC LIMIT 15', [$tenantId]);
    if ($movements) {
        $body .= '<h2>Movimientos recientes</h2><div class="card"><table>';
        foreach ($movements as $m) {
            $body .= '<tr><td>' . e($m['item_name']) . '<div class="muted">'
                . e($m['type'] . ' · ' . $m['reason']) . '</div></td><td>'
                . ((int)$m['delta_qty'] > 0 ? '+' : '') . (int)$m['delta_qty'] . '</td></tr>';
        }
        $body .= '</table></div>';
    }
    layout('Insumos y stock', $body, $user);
}

function action_stock_create(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        care_stock_create($user, trim($_POST['name'] ?? ''), $_POST['kind'] ?? 'use',
            trim($_POST['unit'] ?? 'unidad'), (int)($_POST['qty'] ?? 0), (int)($_POST['min_qty'] ?? 0));
        flash('Insumo creado.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/stock');
}

function action_stock_adjust(array $user, int $id): void
{
    require_role($user, ['owner', 'reception']);
    csrf_check();
    try {
        care_stock_adjust($user, $id, (int)($_POST['delta'] ?? 0),
            $_POST['type'] ?? 'adjustment', trim($_POST['reason'] ?? ''));
        flash('Movimiento de stock registrado.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/stock');
}

function page_consent_templates(array $user): void
{
    require_role($user, ['owner', 'reception']);
    $tenantId = (int)$user['tenant_id'];
    care_ensure_consent_templates($tenantId, (int)$user['id']);
    $body = page_title('Textos de consentimiento',
        'Cada cambio crea una versión nueva. Lo ya aceptado conserva su texto y versión.');
    foreach (array_keys(care_consent_defaults()) as $kind) {
        $template = care_active_template($tenantId, $kind);
        $body .= '<div class="card"><h2>' . e(care_consent_label($kind))
            . ' · v' . (int)$template['version'] . '</h2>'
            . '<p><strong>' . e($template['title']) . '</strong></p><p>' . e($template['body']) . '</p>';
        if ($user['role'] === 'owner') {
            $body .= '<details><summary>Crear versión nueva</summary>'
                . '<form method="post" action="/consentimientos">' . csrf_field()
                . '<input type="hidden" name="kind" value="' . e($kind) . '">'
                . '<label>Título<input name="title" required value="' . e($template['title']) . '"></label>'
                . '<label>Texto<textarea name="body" required>' . e($template['body']) . '</textarea></label>'
                . '<p><button class="btn" type="submit">Guardar como versión nueva</button></p></form></details>';
        }
        $body .= '</div>';
    }
    layout('Consentimientos', $body, $user);
}

function action_consent_template_create(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        care_create_template_version($user, $_POST['kind'] ?? '',
            trim($_POST['title'] ?? ''), trim($_POST['body'] ?? ''));
        flash('Nueva versión de consentimiento activa. Las aceptaciones anteriores no se tocaron.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/consentimientos');
}

function page_public_waitlist_token(string $token): void
{
    care_expire_waitlist_offers();
    $entry = care_waitlist_by_token($token);
    if (!$entry) {
        http_response_code(404);
        layout('Lista de espera', '<div class="card"><h1>Este link no es válido</h1></div>', null, true);
        return;
    }
    $body = page_title('Tu lista de espera', 'Te avisamos si se libera un hueco compatible.');
    $body .= '<div class="card"><p><strong>' . e($entry['services_label'] ?? 'Servicio') . '</strong></p>'
        . '<p>Estado: <span class="badge">' . e(care_waitlist_status_label($entry['status'])) . '</span></p>'
        . '<p class="muted">Si te ofrecemos un hueco, tenés 30 minutos para aceptarlo.</p></div>';
    if (in_array($entry['status'], ['waiting', 'offered'], true)) {
        $body .= '<form class="card" method="post" action="/espera/' . e($token) . '/cancelar" '
            . 'onsubmit="return confirm(\'¿Salir de la lista de espera?\')">' . csrf_field()
            . '<button class="btn danger block" type="submit">Salir de la lista de espera</button></form>';
    }
    layout('Lista de espera', $body, null, true);
}

function action_public_waitlist_cancel(string $token): void
{
    csrf_check();
    try {
        care_cancel_waitlist_by_token($token);
        flash('Saliste de la lista de espera.');
    } catch (DomainException $ex) {
        http_response_code(404);
        exit($ex->getMessage());
    }
    redirect('/espera/' . $token);
}

function page_public_offer_token(string $token): void
{
    $offer = care_offer_by_token($token);
    if (!$offer) {
        http_response_code(404);
        layout('Oferta no válida', '<div class="card"><h1>Este link no es válido</h1></div>', null, true);
        return;
    }
    $services = services_by_ids((int)$offer['tenant_id'],
        array_map('intval', explode(',', $offer['service_ids'])));
    $label = implode(' + ', array_map(fn($s) => $s['name'], $services));
    $total = array_sum(array_map(fn($s) => (int)$s['price_cents'], $services));
    $body = page_title('Se liberó un hueco', $offer['tenant_name']);
    $body .= '<div class="card"><p><strong>' . e(fmt_dt($offer['starts_at'])) . '</strong> con '
        . e($offer['professional_name']) . '</p><p>' . e($label) . ' · ' . money($total) . '</p>';
    if ($offer['status'] === 'offered') {
        $body .= '<p>Tenés hasta <strong>' . e(fmt_dt($offer['expires_at']))
            . '</strong> para aceptar. Al aceptar, el turno queda pendiente de seña.</p></div>'
            . '<form class="card" method="post" action="/oferta/' . e($token) . '/aceptar">' . csrf_field()
            . '<label class="check"><input type="checkbox" name="policy" value="1" required> '
            . 'Acepto la política de seña y cancelación del salón.</label>'
            . '<p><button class="btn gold block" type="submit">Aceptar este horario</button></p></form>'
            . '<form class="card" method="post" action="/oferta/' . e($token) . '/rechazar">' . csrf_field()
            . '<button class="btn danger block" type="submit">No puedo, pasar a la siguiente</button></form>';
    } else {
        $body .= '<p>Estado: <span class="badge">' . e(match ($offer['status']) {
            'accepted' => 'Aceptada', 'rejected' => 'Rechazada',
            'expired' => 'Vencida', 'cancelled' => 'Cancelada', default => $offer['status'],
        }) . '</span></p></div>';
    }
    layout('Hueco liberado', $body, null, true);
}

function action_public_offer_accept(string $token): void
{
    csrf_check();
    if (empty($_POST['policy'])) {
        flash('Tenés que aceptar la política de seña y cancelación.', 'error');
        redirect('/oferta/' . $token);
    }
    try {
        $result = care_accept_waitlist_offer($token);
        flash('Horario aceptado. Tu turno quedó pendiente de seña.');
        redirect('/t/' . $result['appointment_token'] . '?nuevo=1');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/oferta/' . $token);
    }
}

function action_public_offer_reject(string $token): void
{
    csrf_check();
    try {
        care_reject_waitlist_offer($token);
        flash('Gracias por avisar. El hueco pasa a la siguiente persona.');
    } catch (DomainException $ex) {
        http_response_code(404);
        exit($ex->getMessage());
    }
    redirect('/oferta/' . $token);
}
