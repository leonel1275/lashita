<?php
declare(strict_types=1);

// Rebanada 3: ficha técnica, consentimiento, privacidad, lista de espera,
// no-show/deuda, seguimiento y stock simple. Avisos simulados/registrados:
// ningún WhatsApp ni cobro real sale de este módulo.

function care_phone_digits(?string $phone): string
{
    return preg_replace('/\D+/', '', (string)$phone);
}

function care_mask_phone(?string $phone): string
{
    $digits = care_phone_digits($phone);
    if (strlen($digits) < 4) return '···';
    return '··· ' . substr($digits, -4);
}

function care_client_for_user(array $user, int $clientId, bool $auditSensitive = false): array
{
    $client = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?',
        [$clientId, (int)$user['tenant_id']]);
    if (!$client) throw new DomainException('Esa clienta no existe en tu salón.');
    if ($user['role'] === 'employee') {
        // Regla de escala/privacidad: la empleada ve la ficha solo si tiene
        // turno próximo (60 días) o reciente (30 días) con esa clienta.
        // Un turno histórico no da acceso eterno.
        $mine = one("SELECT COUNT(*) AS c FROM appointments
                     WHERE tenant_id = ? AND client_id = ? AND professional_id = ?
                       AND status IN ('pending_deposit','confirmed','completed')
                       AND starts_at BETWEEN ? AND ?",
            [(int)$user['tenant_id'], $clientId, (int)($user['professional_id'] ?? 0),
             date('Y-m-d H:i:s', strtotime('-30 days')), date('Y-m-d H:i:s', strtotime('+60 days'))]);
        if ((int)$mine['c'] === 0) {
            throw new DomainException('Solo ves fichas de clientas con turno próximo o reciente con vos.');
        }
    }
    if ($auditSensitive) {
        audit((int)$user['tenant_id'], (int)$user['id'], 'client_sensitive_viewed', 'client', $clientId,
            ['role' => $user['role']]);
    }
    return $client;
}

function care_profile(int $tenantId, int $clientId): ?array
{
    return one('SELECT * FROM client_profiles WHERE tenant_id = ? AND client_id = ?',
        [$tenantId, $clientId]);
}

function care_profile_fields(): array
{
    return ['lash_set', 'lash_curl', 'lash_length', 'lash_thickness', 'lash_mapping',
        'lash_adhesive', 'maintenance_days', 'hair_formula', 'hair_tones',
        'hair_proportions', 'hair_developer', 'hair_processing_min',
        'notes_visible', 'notes_internal'];
}

function care_clean_profile_data(array $data, bool $keepInternal): array
{
    $out = [];
    foreach (care_profile_fields() as $field) {
        if ($field === 'notes_internal' && !$keepInternal) continue;
        if (!array_key_exists($field, $data)) continue;
        if (in_array($field, ['maintenance_days', 'hair_processing_min'], true)) {
            $value = trim((string)$data[$field]);
            $out[$field] = $value === '' ? null : max(0, (int)$value);
        } else {
            $value = trim((string)$data[$field]);
            $out[$field] = $value === '' ? null : mb_substr($value, 0, 2000);
        }
    }
    return $out;
}

function care_save_profile(array $user, int $clientId, array $data): array
{
    // La ficha técnica la trabaja dueña o la profesional de la clienta.
    // Recepción opera turnos/cobros, no edita fórmula ni mapping.
    if (!in_array($user['role'], ['owner', 'employee'], true)) throw new DomainException('Sin permiso para esta acción.');
    $client = care_client_for_user($user, $clientId);
    if (!empty($client['anonymized_at'])) throw new DomainException('Clienta anonimizada: no se carga ficha.');
    $clean = care_clean_profile_data($data, $user['role'] === 'owner');
    if (array_key_exists('allergy', $data)) {
        $allergy = trim((string)$data['allergy']);
        q('UPDATE clients SET allergy = ? WHERE id = ? AND tenant_id = ?',
            [$allergy === '' ? null : mb_substr($allergy, 0, 255), $clientId, (int)$user['tenant_id']]);
    }
    if (array_key_exists('notes_visible', $data)) {
        q('UPDATE clients SET notes_visible = ? WHERE id = ? AND tenant_id = ?',
            [$clean['notes_visible'] ?? null, $clientId, (int)$user['tenant_id']]);
    }
    if ($user['role'] === 'owner' && array_key_exists('notes_internal', $data)) {
        q('UPDATE clients SET notes_internal = ? WHERE id = ? AND tenant_id = ?',
            [$clean['notes_internal'] ?? null, $clientId, (int)$user['tenant_id']]);
    }
    $existing = care_profile((int)$user['tenant_id'], $clientId);
    if ($existing) {
        if ($clean) {
            $sets = implode(', ', array_map(fn($f) => "$f = ?", array_keys($clean)));
            q("UPDATE client_profiles SET $sets, updated_by = ?, updated_at = ?
               WHERE id = ? AND tenant_id = ?",
                array_merge(array_values($clean), [(int)$user['id'], now_str(), $existing['id'], (int)$user['tenant_id']]));
        }
    } else {
        $fields = array_keys($clean);
        $cols = array_merge(['tenant_id', 'client_id'], $fields, ['updated_by', 'updated_at']);
        $marks = implode(',', array_fill(0, count($cols), '?'));
        q('INSERT INTO client_profiles (' . implode(',', $cols) . ") VALUES ($marks)",
            array_merge([(int)$user['tenant_id'], $clientId], array_values($clean),
                [(int)$user['id'], now_str()]));
    }
    audit((int)$user['tenant_id'], (int)$user['id'], 'client_profile_saved', 'client', $clientId,
        ['fields' => array_keys($clean)]);
    return care_profile((int)$user['tenant_id'], $clientId);
}

function care_add_visit(array $user, int $clientId, array $data): array
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) throw new DomainException('Sin permiso para esta acción.');
    $client = care_client_for_user($user, $clientId);
    if (!empty($client['anonymized_at'])) throw new DomainException('Clienta anonimizada: no se carga visita.');
    $tenantId = (int)$user['tenant_id'];
    $appointmentId = (int)($data['appointment_id'] ?? 0) ?: null;
    $professionalId = (int)($data['professional_id'] ?? 0) ?: null;
    $serviceLabel = trim((string)($data['service_label'] ?? ''));
    $visitAt = trim((string)($data['visit_at'] ?? ''));
    if ($appointmentId) {
        $appt = one('SELECT * FROM appointments WHERE id = ? AND tenant_id = ? AND client_id = ?',
            [$appointmentId, $tenantId, $clientId]);
        if (!$appt) throw new DomainException('Ese turno no es de esta clienta en tu salón.');
        if ($user['role'] === 'employee'
            && (int)$appt['professional_id'] !== (int)($user['professional_id'] ?? 0)) {
            throw new DomainException('Solo registrás visitas de tus turnos.');
        }
        $professionalId = (int)$appt['professional_id'];
        $visitAt = $visitAt ?: $appt['starts_at'];
        if ($serviceLabel === '') {
            $serviceLabel = (string)(one(
                "SELECT GROUP_CONCAT(name_snapshot, ' + ') AS label FROM appointment_services
                 WHERE tenant_id = ? AND appointment_id = ?", [$tenantId, $appointmentId])['label'] ?? '');
        }
        $exists = one('SELECT * FROM client_visits WHERE tenant_id = ? AND appointment_id = ?',
            [$tenantId, $appointmentId]);
        if ($exists) return $exists;
    }
    if ($user['role'] === 'employee') {
        $professionalId = (int)($user['professional_id'] ?? 0);
    } elseif ($professionalId) {
        if (!one('SELECT id FROM professionals WHERE id = ? AND tenant_id = ?', [$professionalId, $tenantId])) {
            throw new DomainException('Sin permiso para esta acción.');
        }
    }
    if ($visitAt === '') $visitAt = now_str();
    $visitAt = str_replace('T', ' ', $visitAt);
    if (strlen($visitAt) === 16) $visitAt .= ':00';
    $clean = care_clean_profile_data($data, $user['role'] === 'owner');
    unset($clean['maintenance_days']);
    $products = trim((string)($data['products_used'] ?? ''));
    $fields = array_keys($clean);
    $cols = array_merge(
        ['tenant_id', 'client_id', 'appointment_id', 'professional_id', 'service_label', 'visit_at'],
        $fields,
        ['products_used', 'created_by', 'created_at']);
    $marks = implode(',', array_fill(0, count($cols), '?'));
    q('INSERT INTO client_visits (' . implode(',', $cols) . ") VALUES ($marks)",
        array_merge([$tenantId, $clientId, $appointmentId, $professionalId,
            $serviceLabel ?: null, $visitAt],
            array_values($clean),
            [$products === '' ? null : mb_substr($products, 0, 2000), (int)$user['id'], now_str()]));
    $visit = one('SELECT * FROM client_visits WHERE id = ?', [last_id()]);

    // La visita actualiza la ficha vigente, sin borrar notas internas ajenas.
    $profileData = $clean;
    if (isset($data['maintenance_days'])) $profileData['maintenance_days'] = $data['maintenance_days'];
    if ($profileData) care_save_profile($user, $clientId, $profileData);
    audit($tenantId, (int)$user['id'], 'client_visit_recorded', 'client', $clientId,
        ['visit_id' => (int)$visit['id'], 'appointment_id' => $appointmentId]);
    return $visit;
}

function care_consent_defaults(): array
{
    return [
        'treatment' => [
            'title' => 'Consentimiento de servicio de belleza',
            'body' => 'Acepto el servicio explicado por el salón, informé alergias, medicación, '
                . 'embarazo/lactancia y tratamientos recientes que puedan afectar el resultado. '
                . 'Entiendo cuidados posteriores, posibles irritaciones/reacciones y que debo avisar '
                . 'de inmediato ante dolor, hinchazón o enrojecimiento. La prueba de parche puede '
                . 'reducir riesgos, pero ninguna prueba garantiza ausencia total de reacción.',
        ],
        'patch_test' => [
            'title' => 'Prueba de parche',
            'body' => 'El salón me ofreció una prueba de parche previa. Mi decisión queda registrada '
                . 'como aceptada o rechazada, con fecha y hora. Si la rechazo, entiendo que el '
                . 'servicio se realiza sin esa comprobación previa.',
        ],
        'photo' => [
            'title' => 'Permiso de foto',
            'body' => 'Autorizo al salón a guardar fotos del resultado para mi ficha. '
                . 'Solo podrá publicarlas si marco además el permiso de publicación. '
                . 'Puedo revocar este permiso y el salón dejará de usar/publicar las fotos.',
        ],
    ];
}

function care_ensure_consent_templates(int $tenantId, ?int $createdBy = null): void
{
    foreach (care_consent_defaults() as $kind => $template) {
        $exists = one('SELECT id FROM consent_templates WHERE tenant_id = ? AND kind = ?',
            [$tenantId, $kind]);
        if ($exists) continue;
        q('INSERT INTO consent_templates (tenant_id,kind,version,title,body,active,created_by,created_at)
           VALUES (?,?,1,?,?,1,?,?)',
            [$tenantId, $kind, $template['title'], $template['body'], $createdBy, now_str()]);
    }
}

function care_active_template(int $tenantId, string $kind): array
{
    care_ensure_consent_templates($tenantId);
    $template = one('SELECT * FROM consent_templates
                     WHERE tenant_id = ? AND kind = ? AND active = 1
                     ORDER BY version DESC, id DESC LIMIT 1', [$tenantId, $kind]);
    if (!$template) throw new DomainException('Falta el texto de consentimiento activo.');
    return $template;
}

function care_create_template_version(array $user, string $kind, string $title, string $body): array
{
    if (!in_array($user['role'], ['owner'], true)) throw new DomainException('Sin permiso para esta acción.');
    if (!array_key_exists($kind, care_consent_defaults())) {
        throw new DomainException('Tipo de consentimiento inválido.');
    }
    $title = trim($title);
    $body = trim($body);
    if ($title === '' || $body === '') throw new DomainException('Título y texto son obligatorios.');
    $tenantId = (int)$user['tenant_id'];
    care_ensure_consent_templates($tenantId, (int)$user['id']);
    $next = (int)(one('SELECT COALESCE(MAX(version),0) + 1 AS v FROM consent_templates
                       WHERE tenant_id = ? AND kind = ?', [$tenantId, $kind])['v'] ?? 1);
    q('UPDATE consent_templates SET active = 0 WHERE tenant_id = ? AND kind = ?', [$tenantId, $kind]);
    q('INSERT INTO consent_templates (tenant_id,kind,version,title,body,active,created_by,created_at)
       VALUES (?,?,?,?,?,1,?,?)',
        [$tenantId, $kind, $next, mb_substr($title, 0, 180), mb_substr($body, 0, 8000),
         (int)$user['id'], now_str()]);
    $template = one('SELECT * FROM consent_templates WHERE id = ?', [last_id()]);
    audit($tenantId, (int)$user['id'], 'consent_template_version_created', 'consent_template',
        (int)$template['id'], ['kind' => $kind, 'version' => $next]);
    return $template;
}

function care_latest_consent(int $tenantId, int $clientId, string $kind): ?array
{
    return one('SELECT * FROM client_consents
                WHERE tenant_id = ? AND client_id = ? AND kind = ?
                ORDER BY recorded_at DESC, id DESC LIMIT 1',
        [$tenantId, $clientId, $kind]);
}

function care_consent_is_current(?array $consent, array $template): bool
{
    return $consent
        && $consent['status'] === 'accepted'
        && empty($consent['revoked_at'])
        && (int)$consent['version'] === (int)$template['version'];
}

function care_record_consent(int $tenantId, int $clientId, string $kind, string $status,
                             string $channel, ?int $appointmentId = null,
                             ?string $patchStatus = null, ?int $recordedBy = null): array
{
    if (!array_key_exists($kind, care_consent_defaults())) {
        throw new DomainException('Tipo de consentimiento inválido.');
    }
    if (!in_array($status, ['accepted', 'rejected'], true)) {
        throw new DomainException('Estado de consentimiento inválido.');
    }
    if ($patchStatus !== null
        && !in_array($patchStatus, ['offered', 'accepted', 'rejected', 'not_offered'], true)) {
        throw new DomainException('Estado de prueba de parche inválido.');
    }
    $client = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
    if (!$client) throw new DomainException('Clienta inexistente en este salón.');
    if (!empty($client['anonymized_at'])) throw new DomainException('Clienta anonimizada.');
    if ($appointmentId) {
        $appt = one('SELECT id FROM appointments WHERE id = ? AND tenant_id = ? AND client_id = ?',
            [$appointmentId, $tenantId, $clientId]);
        if (!$appt) throw new DomainException('El turno no corresponde a esta clienta.');
    }
    $template = care_active_template($tenantId, $kind);
    q('INSERT INTO client_consents
       (tenant_id,client_id,appointment_id,template_id,kind,version,title_snapshot,body_snapshot,
        status,patch_status,channel,ip,user_agent,recorded_by,recorded_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $clientId, $appointmentId, $template['id'], $kind, $template['version'],
         $template['title'], $template['body'], $status, $patchStatus,
         mb_substr($channel, 0, 30), $_SERVER['REMOTE_ADDR'] ?? 'cli',
         mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250), $recordedBy, now_str()]);
    $consent = one('SELECT * FROM client_consents WHERE id = ?', [last_id()]);
    audit($tenantId, $recordedBy, 'consent_' . $status, 'client', $clientId,
        ['kind' => $kind, 'version' => (int)$template['version'], 'channel' => $channel,
         'patch_status' => $patchStatus, 'appointment_id' => $appointmentId]);
    return $consent;
}

function care_revoke_consent(int $tenantId, int $clientId, string $kind, string $reason,
                             ?int $recordedBy = null, string $channel = 'panel'): array
{
    $latest = care_latest_consent($tenantId, $clientId, $kind);
    if (!$latest || $latest['status'] !== 'accepted' || !empty($latest['revoked_at'])) {
        throw new DomainException('No hay un consentimiento vigente para revocar.');
    }
    q("UPDATE client_consents SET status = 'revoked', revoked_at = ?, revoke_reason = ?
       WHERE id = ? AND tenant_id = ? AND client_id = ?",
        [now_str(), mb_substr(trim($reason) ?: 'Revocado por la clienta', 0, 255),
         $latest['id'], $tenantId, $clientId]);
    if ($kind === 'photo') {
        q('UPDATE client_photos SET revoked_at = ?, public_allowed = 0
           WHERE tenant_id = ? AND client_id = ? AND revoked_at IS NULL',
            [now_str(), $tenantId, $clientId]);
    }
    audit($tenantId, $recordedBy, 'consent_revoked', 'client', $clientId,
        ['kind' => $kind, 'channel' => $channel, 'consent_id' => (int)$latest['id']]);
    return one('SELECT * FROM client_consents WHERE id = ?', [$latest['id']]);
}

function care_photo_dir(): string
{
    return dirname(__DIR__) . '/storage/client-photos';
}

function care_store_client_photo(array $user, int $clientId, array $file,
                                 ?int $visitId = null, ?int $appointmentId = null,
                                 bool $publicAllowed = false): array
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) throw new DomainException('Sin permiso para esta acción.');
    $client = care_client_for_user($user, $clientId, true);
    if (!empty($client['anonymized_at'])) throw new DomainException('Clienta anonimizada.');
    $tenantId = (int)$user['tenant_id'];
    $template = care_active_template($tenantId, 'photo');
    $consent = care_latest_consent($tenantId, $clientId, 'photo');
    if (!care_consent_is_current($consent, $template)) {
        audit($tenantId, (int)$user['id'], 'client_photo_blocked_no_consent', 'client', $clientId);
        throw new DomainException('Foto bloqueada: falta permiso de foto vigente de la clienta.');
    }
    if ($visitId) {
        $visit = one('SELECT id FROM client_visits WHERE id = ? AND tenant_id = ? AND client_id = ?',
            [$visitId, $tenantId, $clientId]);
        if (!$visit) throw new DomainException('Sin permiso para esta acción.');
    }
    if ($appointmentId) {
        $appt = one('SELECT * FROM appointments WHERE id = ? AND tenant_id = ? AND client_id = ?',
            [$appointmentId, $tenantId, $clientId]);
        if (!$appt) throw new DomainException('Sin permiso para esta acción.');
        if ($user['role'] === 'employee'
            && (int)$appt['professional_id'] !== (int)($user['professional_id'] ?? 0)) throw new DomainException('Sin permiso para esta acción.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || (int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > 5 * 1024 * 1024) {
        throw new DomainException('La foto debe pesar menos de 5 MB.');
    }
    $mime = mime_content_type($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) throw new DomainException('La foto debe ser JPG, PNG o WebP.');
    $dir = care_photo_dir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $name = bin2hex(random_bytes(18)) . '.' . $ext;
    $moved = is_uploaded_file($file['tmp_name'])
        ? move_uploaded_file($file['tmp_name'], $dir . '/' . $name)
        : copy($file['tmp_name'], $dir . '/' . $name);
    if (!$moved) throw new DomainException('No se pudo guardar la foto.');
    @chmod($dir . '/' . $name, 0600);
    q('INSERT INTO client_photos
       (tenant_id,client_id,visit_id,appointment_id,consent_id,storage_name,mime,public_allowed,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $clientId, $visitId, $appointmentId, $consent['id'], $name, $mime,
         $publicAllowed ? 1 : 0, (int)$user['id'], now_str()]);
    $photo = one('SELECT * FROM client_photos WHERE id = ?', [last_id()]);
    audit($tenantId, (int)$user['id'], 'client_photo_saved', 'client', $clientId,
        ['photo_id' => (int)$photo['id'], 'public_allowed' => $publicAllowed ? 1 : 0]);
    return $photo;
}

function care_anonymize_client(array $user, int $clientId, string $reason): array
{
    if (!in_array($user['role'], ['owner'], true)) throw new DomainException('Sin permiso para esta acción.');
    $tenantId = (int)$user['tenant_id'];
    $client = care_client_for_user($user, $clientId, true);
    if (!empty($client['anonymized_at'])) return $client;
    if (trim($reason) === '') throw new DomainException('La anonimización necesita motivo/registro del pedido.');

    $photos = all('SELECT * FROM client_photos WHERE tenant_id = ? AND client_id = ?',
        [$tenantId, $clientId]);
    tx(function () use ($user, $tenantId, $clientId, $reason) {
        q("UPDATE clients SET name = ?, phone = NULL, email = NULL, notes_internal = NULL,
           notes_visible = NULL, allergy = NULL, anonymized_at = ?
           WHERE id = ? AND tenant_id = ?",
            ['Clienta anonimizada #' . $clientId, now_str(), $clientId, $tenantId]);
        q('DELETE FROM client_profiles WHERE tenant_id = ? AND client_id = ?', [$tenantId, $clientId]);
        q('UPDATE client_visits SET lash_set = NULL, lash_curl = NULL, lash_length = NULL,
           lash_thickness = NULL, lash_mapping = NULL, lash_adhesive = NULL,
           hair_formula = NULL, hair_tones = NULL, hair_proportions = NULL,
           hair_developer = NULL, hair_processing_min = NULL, products_used = NULL,
           notes_visible = NULL, notes_internal = NULL
           WHERE tenant_id = ? AND client_id = ?', [$tenantId, $clientId]);
        q('UPDATE client_consents SET ip = NULL, user_agent = NULL
           WHERE tenant_id = ? AND client_id = ?', [$tenantId, $clientId]);
        q('DELETE FROM client_photos WHERE tenant_id = ? AND client_id = ?', [$tenantId, $clientId]);
        q("UPDATE waitlist SET name = ?, phone = '', notes = NULL, status = 'cancelled',
           cancelled_at = ?, public_token_hash = NULL
           WHERE tenant_id = ? AND client_id = ? AND status IN ('waiting','offered')",
            ['Clienta anonimizada #' . $clientId, now_str(), $tenantId, $clientId]);
        q("UPDATE followup_tasks SET status = 'cancelled', resolved_at = ?, resolved_by = ?
           WHERE tenant_id = ? AND client_id = ? AND status = 'pending'",
            [now_str(), (int)$user['id'], $tenantId, $clientId]);
        q('UPDATE appointments SET public_token_hash = NULL
           WHERE tenant_id = ? AND client_id = ?', [$tenantId, $clientId]);
        audit($tenantId, (int)$user['id'], 'client_anonymized', 'client', $clientId,
            ['reason' => mb_substr(trim($reason), 0, 255),
             'sales_retained_anonymized' => 1]);
    });
    foreach ($photos as $photo) {
        $path = care_photo_dir() . '/' . basename($photo['storage_name']);
        if (is_file($path)) @unlink($path);
    }
    return one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?', [$clientId, $tenantId]);
}

function care_service_ids_normalize(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
    sort($ids);
    return $ids;
}

function care_service_ids_csv(array $ids): string
{
    return implode(',', care_service_ids_normalize($ids));
}

function care_waitlist_create(int $tenantId, string $name, string $phone, array $serviceIds,
                              ?int $professionalId = null, array $prefs = [],
                              string $source = 'public', ?int $createdBy = null): array
{
    $name = trim($name);
    $phone = trim($phone);
    $serviceIds = care_service_ids_normalize($serviceIds);
    if ($name === '' || care_phone_digits($phone) === '' || !$serviceIds) {
        throw new DomainException('Nombre, teléfono y servicio son obligatorios para la lista de espera.');
    }
    $services = services_by_ids($tenantId, $serviceIds);
    if (count($services) !== count($serviceIds)) {
        throw new DomainException('Servicio no disponible en este salón.');
    }
    if ($professionalId) {
        $pros = professionals_for_services($tenantId, $serviceIds);
        if (!in_array($professionalId, array_map(fn($p) => (int)$p['id'], $pros), true)) {
            throw new DomainException('Esa profesional no hace ese servicio.');
        }
    }
    $weekdays = array_values(array_unique(array_filter(
        array_map('intval', (array)($prefs['weekdays'] ?? [])),
        fn($d) => $d >= 0 && $d <= 6)));
    sort($weekdays);
    $timeFrom = trim((string)($prefs['time_from'] ?? ''));
    $timeTo = trim((string)($prefs['time_to'] ?? ''));
    foreach ([$timeFrom, $timeTo] as $time) {
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new DomainException('Horario preferido inválido.');
        }
    }
    if ($timeFrom !== '' && $timeTo !== '' && $timeFrom >= $timeTo) {
        throw new DomainException('El horario preferido debe terminar después de empezar.');
    }
    $earliest = trim((string)($prefs['earliest_date'] ?? ''));
    $latest = trim((string)($prefs['latest_date'] ?? ''));
    foreach ([$earliest, $latest] as $date) {
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainException('Fecha preferida inválida.');
        }
    }
    if ($earliest !== '' && $latest !== '' && $earliest > $latest) {
        throw new DomainException('El rango de fechas preferidas es inválido.');
    }
    $client = find_or_create_client($tenantId, $name, $phone, trim((string)($prefs['email'] ?? '')) ?: null);
    if (!empty($client['anonymized_at'])) {
        throw new DomainException('No se puede anotar una clienta anonimizada.');
    }
    $token = bin2hex(random_bytes(24));
    q('INSERT INTO waitlist
       (tenant_id,client_id,name,phone,service_id,service_ids,professional_id,preferred_weekdays,
        time_from,time_to,earliest_date,latest_date,notes,source,public_token_hash,status,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tenantId, $client['id'], $name, $phone, $serviceIds[0], care_service_ids_csv($serviceIds),
         $professionalId, $weekdays ? implode(',', $weekdays) : null,
         $timeFrom ?: null, $timeTo ?: null, $earliest ?: null, $latest ?: null,
         mb_substr(trim((string)($prefs['notes'] ?? '')), 0, 255) ?: null,
         in_array($source, ['public', 'panel'], true) ? $source : 'public',
         hash('sha256', $token), 'waiting', now_str()]);
    $entry = one('SELECT * FROM waitlist WHERE id = ?', [last_id()]);
    $entry['token'] = $token;
    audit($tenantId, $createdBy, 'waitlist_created', 'waitlist', (int)$entry['id'],
        ['service_ids' => $serviceIds, 'professional_id' => $professionalId, 'source' => $source]);
    return $entry;
}

function care_waitlist_matches(array $entry, int $professionalId, array $serviceIds, string $startsAt): bool
{
    if ($entry['status'] !== 'waiting') return false;
    $entryServices = care_service_ids_normalize(explode(',', (string)($entry['service_ids'] ?: $entry['service_id'])));
    if ($entryServices !== care_service_ids_normalize($serviceIds)) return false;
    if (!empty($entry['professional_id']) && (int)$entry['professional_id'] !== $professionalId) return false;
    $date = substr($startsAt, 0, 10);
    $time = substr($startsAt, 11, 5);
    if (!empty($entry['earliest_date']) && $date < $entry['earliest_date']) return false;
    if (!empty($entry['latest_date']) && $date > $entry['latest_date']) return false;
    if (!empty($entry['preferred_weekdays'])) {
        $days = array_map('intval', explode(',', $entry['preferred_weekdays']));
        if (!in_array((int)date('w', strtotime($date)), $days, true)) return false;
    }
    if (!empty($entry['time_from']) && $time < $entry['time_from']) return false;
    if (!empty($entry['time_to']) && $time >= $entry['time_to']) return false;
    return $startsAt > now_str();
}

function care_offer_next_for_slot(int $tenantId, int $professionalId, array $serviceIds,
                                  string $startsAt, ?int $sourceAppointmentId = null,
                                  ?int $excludeWaitlistId = null): ?array
{
    $serviceIds = care_service_ids_normalize($serviceIds);
    $services = services_by_ids($tenantId, $serviceIds);
    if (!$services || count($services) !== count($serviceIds)) return null;
    $calc = total_block_minutes($tenantId, $services, $professionalId);
    $blockEnd = date('Y-m-d H:i:s', strtotime($startsAt) + $calc['block_min'] * 60);

    return tx(function () use ($tenantId, $professionalId, $serviceIds, $startsAt, $blockEnd,
                                $sourceAppointmentId, $excludeWaitlistId) {
        if (is_mysql()) {
            q('SELECT tenant_id FROM salon_settings WHERE tenant_id = ? FOR UPDATE', [$tenantId]);
        }
        // Una oferta vigente reserva el hueco: slot_is_free la cuenta por
        // profesional y por capacidad física, así no se vende dos veces.
        if (!slot_is_free($tenantId, $professionalId, $startsAt, $blockEnd)) return null;

        // Quien ya rechazó o dejó vencer ESTE hueco no vuelve a ser primera
        // para el mismo horario; sigue esperando otros huecos.
        $passed = array_map(fn($r) => (int)$r['waitlist_id'], all(
            "SELECT waitlist_id FROM waitlist_offers
             WHERE tenant_id = ? AND professional_id = ? AND starts_at = ?
               AND status IN ('rejected','expired')",
            [$tenantId, $professionalId, $startsAt]));
        $entries = all("SELECT w.*, c.anonymized_at FROM waitlist w
                        LEFT JOIN clients c ON c.id = w.client_id
                        WHERE w.tenant_id = ? AND w.status = 'waiting'
                        ORDER BY w.created_at ASC, w.id ASC", [$tenantId]);
        foreach ($entries as $entry) {
            if ($excludeWaitlistId && (int)$entry['id'] === $excludeWaitlistId) continue;
            if (in_array((int)$entry['id'], $passed, true)) continue;
            if (!empty($entry['anonymized_at'])) continue;
            if (!care_waitlist_matches($entry, $professionalId, $serviceIds, $startsAt)) continue;

            $token = bin2hex(random_bytes(24));
            $expires = date('Y-m-d H:i:s', time() + 1800);
            q('INSERT INTO waitlist_offers
               (tenant_id,waitlist_id,professional_id,service_ids,starts_at,block_ends_at,status,
                public_token_hash,expires_at,source_appointment_id,created_at,notified_at,notification_channel)
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$tenantId, $entry['id'], $professionalId, care_service_ids_csv($serviceIds),
                 $startsAt, $blockEnd, 'offered', hash('sha256', $token), $expires,
                 $sourceAppointmentId, now_str(), now_str(), 'simulated_whatsapp']);
            $offer = one('SELECT * FROM waitlist_offers WHERE id = ?', [last_id()]);
            $offer['token'] = $token;
            q("UPDATE waitlist SET status = 'offered' WHERE id = ? AND tenant_id = ?",
                [$entry['id'], $tenantId]);
            notify($tenantId, null, 'reception', $professionalId, 'waitlist_offer',
                'Hueco ofrecido a lista de espera',
                'Oferta simulada por WhatsApp para el ' . fmt_dt($startsAt) . '; vence en 30 min.',
                null, $sourceAppointmentId);
            notify($tenantId, null, 'owner', $professionalId, 'waitlist_offer',
                'Hueco ofrecido a lista de espera',
                'Oferta simulada por WhatsApp para el ' . fmt_dt($startsAt) . '; vence en 30 min.',
                null, $sourceAppointmentId);
            if (function_exists('wa_enqueue')) {
                try {
                    $prof = one('SELECT name FROM professionals WHERE id = ?', [$professionalId]);
                    wa_enqueue($tenantId, $entry['client_id'] ? (int)$entry['client_id'] : null,
                        $entry['phone'], 'lista_espera',
                        ['clienta' => $entry['name'], 'detalle' => fmt_dt($startsAt),
                         'extra' => ($prof['name'] ?? 'el equipo') . ' · Aceptá acá: '
                             . (function_exists('integrations_base_url') ? integrations_base_url() : '')
                             . '/oferta/' . $token],
                        'wa-waitlist-offer-' . $offer['id']);
                } catch (Throwable $ex) { error_log('WA oferta: ' . $ex->getMessage()); }
            }
            audit($tenantId, null, 'waitlist_offer_created', 'waitlist', (int)$entry['id'],
                ['offer_id' => (int)$offer['id'], 'starts_at' => $startsAt,
                 'professional_id' => $professionalId, 'channel' => 'simulated_whatsapp']);
            return $offer;
        }
        return null;
    });
}

function care_expire_waitlist_offers(?int $tenantId = null): int
{
    $sql = "SELECT * FROM waitlist_offers WHERE status = 'offered' AND expires_at <= ?";
    $params = [now_str()];
    if ($tenantId) { $sql .= ' AND tenant_id = ?'; $params[] = $tenantId; }
    $expired = all($sql . ' ORDER BY expires_at, id', $params);
    $count = 0;
    foreach ($expired as $offer) {
        $didExpire = tx(function () use ($offer) {
            $fresh = lock_row('SELECT * FROM waitlist_offers WHERE id = ? AND tenant_id = ?',
                [$offer['id'], $offer['tenant_id']]);
            if (!$fresh || $fresh['status'] !== 'offered' || $fresh['expires_at'] > now_str()) return false;
            q("UPDATE waitlist_offers SET status = 'expired', resolved_at = ? WHERE id = ?",
                [now_str(), $fresh['id']]);
            q("UPDATE waitlist SET status = 'waiting' WHERE id = ? AND tenant_id = ? AND status = 'offered'",
                [$fresh['waitlist_id'], $fresh['tenant_id']]);
            audit((int)$fresh['tenant_id'], null, 'waitlist_offer_expired', 'waitlist',
                (int)$fresh['waitlist_id'], ['offer_id' => (int)$fresh['id']]);
            return $fresh;
        });
        if ($didExpire) {
            $count++;
            // Pasa a la siguiente persona compatible, sin volver a ofrecer
            // inmediatamente a quien dejó vencer esta misma oferta.
            care_offer_next_for_slot((int)$offer['tenant_id'], (int)$offer['professional_id'],
                array_map('intval', explode(',', $offer['service_ids'])), $offer['starts_at'],
                $offer['source_appointment_id'] ? (int)$offer['source_appointment_id'] : null,
                (int)$offer['waitlist_id']);
        }
    }
    return $count;
}

function care_expire_pending_deposits(?int $tenantId = null): int
{
    care_expire_waitlist_offers($tenantId);
    $sql = "SELECT * FROM appointments
            WHERE status = 'pending_deposit' AND deposit_paid_cents <= 0
              AND created_at <= ?";
    $params = [date('Y-m-d H:i:s', time() - 7200)];
    if ($tenantId) { $sql .= ' AND tenant_id = ?'; $params[] = $tenantId; }
    $rows = all($sql . ' ORDER BY created_at, id', $params);
    $count = 0;
    foreach ($rows as $appt) {
        $released = tx(function () use ($appt) {
            $fresh = lock_row('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
                [$appt['id'], $appt['tenant_id']]);
            if (!$fresh || $fresh['status'] !== 'pending_deposit'
                || (int)$fresh['deposit_paid_cents'] > 0
                || $fresh['created_at'] > date('Y-m-d H:i:s', time() - 7200)) return null;
            q("UPDATE appointments SET status = 'expired', cancelled_at = ?,
               cancel_reason = 'Seña vencida (2 h)' WHERE id = ? AND tenant_id = ?",
                [now_str(), $fresh['id'], $fresh['tenant_id']]);
            audit((int)$fresh['tenant_id'], null, 'deposit_expired', 'appointment', (int)$fresh['id']);
            return $fresh;
        });
        if ($released) {
            $count++;
            $serviceIds = array_map(fn($r) => (int)$r['service_id'],
                all('SELECT service_id FROM appointment_services
                     WHERE tenant_id = ? AND appointment_id = ? AND service_id IS NOT NULL',
                    [$released['tenant_id'], $released['id']]));
            if ($serviceIds && $released['starts_at'] > now_str()) {
                care_offer_next_for_slot((int)$released['tenant_id'], (int)$released['professional_id'],
                    $serviceIds, $released['starts_at'], (int)$released['id']);
            }
        }
    }
    return $count;
}

function care_release_appointment_slot(array $appointment): ?array
{
    if ($appointment['starts_at'] <= now_str()) return null;
    $serviceIds = array_map(fn($r) => (int)$r['service_id'],
        all('SELECT service_id FROM appointment_services
             WHERE tenant_id = ? AND appointment_id = ? AND service_id IS NOT NULL',
            [$appointment['tenant_id'], $appointment['id']]));
    if (!$serviceIds) return null;
    return care_offer_next_for_slot((int)$appointment['tenant_id'],
        (int)$appointment['professional_id'], $serviceIds, $appointment['starts_at'],
        (int)$appointment['id']);
}

function care_waitlist_by_token(string $token): ?array
{
    $row = one('SELECT w.*, p.name AS professional_name
                FROM waitlist w
                LEFT JOIN professionals p ON p.id = w.professional_id
                WHERE w.public_token_hash = ?', [hash('sha256', $token)]);
    if ($row) {
        $services = services_by_ids((int)$row['tenant_id'],
            array_map('intval', explode(',', (string)($row['service_ids'] ?: $row['service_id']))));
        $row['services_label'] = implode(' + ', array_map(fn($x) => $x['name'], $services));
    }
    return $row;
}

function care_offer_by_token(string $token): ?array
{
    care_expire_waitlist_offers();
    return one('SELECT o.*, w.name AS client_name, w.phone AS client_phone, w.client_id,
                   p.name AS professional_name, t.name AS tenant_name, t.slug AS tenant_slug
                FROM waitlist_offers o
                JOIN waitlist w ON w.id = o.waitlist_id
                JOIN professionals p ON p.id = o.professional_id
                JOIN tenants t ON t.id = o.tenant_id
                WHERE o.public_token_hash = ?', [hash('sha256', $token)]);
}

function care_accept_waitlist_offer(string $token): array
{
    $offer = care_offer_by_token($token);
    if (!$offer) throw new DomainException('Este link de oferta no es válido.');
    if ($offer['status'] !== 'offered') {
        throw new DomainException('Esta oferta ya no está vigente.');
    }
    if ($offer['expires_at'] <= now_str()) {
        care_expire_waitlist_offers((int)$offer['tenant_id']);
        throw new DomainException('La oferta venció. El hueco pasa a la siguiente persona.');
    }
    $entry = one('SELECT * FROM waitlist WHERE id = ? AND tenant_id = ?',
        [$offer['waitlist_id'], $offer['tenant_id']]);
    if (!$entry || $entry['status'] !== 'offered') {
        throw new DomainException('Esta lista de espera ya no está vigente.');
    }
    $clientId = (int)($entry['client_id'] ?? 0);
    if (!$clientId) {
        $client = find_or_create_client((int)$offer['tenant_id'], $entry['name'], $entry['phone']);
        $clientId = (int)$client['id'];
    }
    $serviceIds = array_map('intval', explode(',', $offer['service_ids']));

    // Crear turno ignorando solo esta oferta; cualquier otro turno/oferta bloquea.
    [$appointmentId, $appointmentToken] = create_appointment(
        (int)$offer['tenant_id'], $clientId, (int)$offer['professional_id'], $serviceIds,
        $offer['starts_at'], 'waitlist', null, true, (int)$offer['id']);
    tx(function () use ($offer, $entry, $appointmentId) {
        $fresh = lock_row('SELECT * FROM waitlist_offers WHERE id = ? AND tenant_id = ?',
            [$offer['id'], $offer['tenant_id']]);
        if (!$fresh || $fresh['status'] !== 'offered') {
            throw new DomainException('Esta oferta ya fue resuelta.');
        }
        q("UPDATE waitlist_offers SET status = 'accepted', appointment_id = ?, resolved_at = ?
           WHERE id = ? AND tenant_id = ?",
            [$appointmentId, now_str(), $offer['id'], $offer['tenant_id']]);
        q("UPDATE waitlist SET status = 'accepted', accepted_appointment_id = ?, client_id = ?
           WHERE id = ? AND tenant_id = ?",
            [$appointmentId, $entry['client_id'] ?: null, $entry['id'], $offer['tenant_id']]);
        q('UPDATE appointments SET waitlist_offer_id = ? WHERE id = ? AND tenant_id = ?',
            [$offer['id'], $appointmentId, $offer['tenant_id']]);
        audit((int)$offer['tenant_id'], null, 'waitlist_offer_accepted', 'waitlist',
            (int)$entry['id'], ['offer_id' => (int)$offer['id'], 'appointment_id' => $appointmentId]);
    });
    return ['appointment_id' => $appointmentId, 'appointment_token' => $appointmentToken,
            'offer' => one('SELECT * FROM waitlist_offers WHERE id = ?', [$offer['id']])];
}

function care_reject_waitlist_offer(string $token): array
{
    $offer = care_offer_by_token($token);
    if (!$offer) throw new DomainException('Este link de oferta no es válido.');
    if ($offer['status'] !== 'offered') return $offer;
    tx(function () use ($offer) {
        q("UPDATE waitlist_offers SET status = 'rejected', resolved_at = ?
           WHERE id = ? AND tenant_id = ? AND status = 'offered'",
            [now_str(), $offer['id'], $offer['tenant_id']]);
        q("UPDATE waitlist SET status = 'waiting'
           WHERE id = ? AND tenant_id = ? AND status = 'offered'",
            [$offer['waitlist_id'], $offer['tenant_id']]);
        audit((int)$offer['tenant_id'], null, 'waitlist_offer_rejected', 'waitlist',
            (int)$offer['waitlist_id'], ['offer_id' => (int)$offer['id']]);
    });
    care_offer_next_for_slot((int)$offer['tenant_id'], (int)$offer['professional_id'],
        array_map('intval', explode(',', $offer['service_ids'])), $offer['starts_at'],
        $offer['source_appointment_id'] ? (int)$offer['source_appointment_id'] : null,
        (int)$offer['waitlist_id']);
    return one('SELECT * FROM waitlist_offers WHERE id = ?', [$offer['id']]);
}

function care_cancel_waitlist_by_token(string $token): array
{
    $entry = care_waitlist_by_token($token);
    if (!$entry) throw new DomainException('Este link de lista de espera no es válido.');
    if (in_array($entry['status'], ['cancelled', 'accepted'], true)) return $entry;
    $offers = all("SELECT * FROM waitlist_offers
                   WHERE tenant_id = ? AND waitlist_id = ? AND status = 'offered'",
        [$entry['tenant_id'], $entry['id']]);
    tx(function () use ($entry) {
        q("UPDATE waitlist_offers SET status = 'cancelled', resolved_at = ?
           WHERE tenant_id = ? AND waitlist_id = ? AND status = 'offered'",
            [now_str(), $entry['tenant_id'], $entry['id']]);
        q("UPDATE waitlist SET status = 'cancelled', cancelled_at = ?
           WHERE id = ? AND tenant_id = ?",
            [now_str(), $entry['id'], $entry['tenant_id']]);
        audit((int)$entry['tenant_id'], null, 'waitlist_cancelled', 'waitlist', (int)$entry['id']);
    });
    foreach ($offers as $offer) {
        care_offer_next_for_slot((int)$offer['tenant_id'], (int)$offer['professional_id'],
            array_map('intval', explode(',', $offer['service_ids'])), $offer['starts_at'],
            $offer['source_appointment_id'] ? (int)$offer['source_appointment_id'] : null,
            (int)$entry['id']);
    }
    return one('SELECT * FROM waitlist WHERE id = ?', [$entry['id']]);
}

function care_client_requires_deposit(array $client, array $settings): bool
{
    return (int)($client['no_show_count'] ?? 0) >= max(1, (int)($settings['no_show_threshold'] ?? 1))
        || (int)($client['debt_cents'] ?? 0) > 0;
}

function care_mark_no_show(array $user, int $appointmentId, string $reason, int $debtCents = 0): array
{
    if (!in_array($user['role'], ['owner', 'reception'], true)) throw new DomainException('Sin permiso para esta acción.');
    $reason = trim($reason);
    if ($reason === '') throw new DomainException('El no-show necesita motivo.');
    if ($debtCents < 0) throw new DomainException('La deuda no puede ser negativa.');
    $tenantId = (int)$user['tenant_id'];
    $result = tx(function () use ($user, $tenantId, $appointmentId, $reason, $debtCents) {
        $appt = lock_row('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
            [$appointmentId, $tenantId]);
        if (!$appt) throw new DomainException('Ese turno no existe en tu salón.');
        if ($appt['status'] === 'no_show') return $appt;
        if (in_array($appt['status'], ['cancelled', 'completed'], true)) {
            throw new DomainException('Ese turno ya está cerrado o cancelado.');
        }
        $paidDeposit = (int)$appt['deposit_paid_cents'];
        q("UPDATE appointments SET status = 'no_show', no_show_at = ?, no_show_reason = ?,
           deposit_outcome = ?, deposit_outcome_cents = ?
           WHERE id = ? AND tenant_id = ?",
            [now_str(), mb_substr($reason, 0, 200), $paidDeposit > 0 ? 'forfeited' : 'none',
             $paidDeposit, $appointmentId, $tenantId]);
        if ($paidDeposit > 0 && function_exists('add_cash_movement')) {
            add_cash_movement($tenantId, date('Y-m-d'), 'in', 'deposit_forfeited', 'mercadopago',
                $paidDeposit, 'deposit_forfeited',
                'Seña perdida por no-show · turno #' . $appointmentId,
                null, null, 'deposit-forfeited-appt-' . $appointmentId, (int)$user['id']);
        }
        q('UPDATE clients SET no_show_count = no_show_count + 1, debt_cents = debt_cents + ?
           WHERE id = ? AND tenant_id = ?',
            [$debtCents, $appt['client_id'], $tenantId]);
        q('INSERT INTO client_risk_events
           (tenant_id,client_id,appointment_id,type,amount_cents,reason,created_by,created_at)
           VALUES (?,?,?,?,?,?,?,?)',
            [$tenantId, $appt['client_id'], $appointmentId, 'no_show', $debtCents,
             mb_substr($reason, 0, 255), (int)$user['id'], now_str()]);
        notify($tenantId, null, 'owner', (int)$appt['professional_id'], 'no_show',
            'Clienta no vino', 'Quedó registrado el no-show y la regla de seña para próximas reservas.',
            null, $appointmentId);
        audit($tenantId, (int)$user['id'], 'appointment_no_show', 'appointment', $appointmentId,
            ['client_id' => (int)$appt['client_id'], 'debt_cents' => $debtCents, 'reason' => $reason]);
        return one('SELECT * FROM appointments WHERE id = ?', [$appointmentId]);
    });
    return $result;
}

// Ciclo por defecto si la dueña no configuró el servicio: lash 21 días,
// color 35 (rango 30-45), corte 30, tratamiento/nutrición 15.
function care_maintenance_cycle_default(array $service): int
{
    $configured = (int)($service['maintenance_cycle_days'] ?? 0);
    if ($configured > 0) return $configured;
    $name = mb_strtolower((string)($service['name'] ?? '') . ' ' . (string)($service['category_name'] ?? ''));
    if (preg_match('/pestañ|lash|mantenimiento/', $name)) return 21;
    if (preg_match('/color|balayage|mechas|tintura|decolor/', $name)) return 35;
    if (preg_match('/tratamiento|nutrici|keratina|alisado|botox|hidrat/', $name)) return 15;
    if (preg_match('/corte|perfilado|barba/', $name)) return 30;
    return 21;
}

function care_create_followups_for_sale(array $sale): void
{
    if (($sale['status'] ?? '') !== 'closed' || empty($sale['appointment_id'])) return;
    $tenantId = (int)$sale['tenant_id'];
    $appt = one('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
        [$sale['appointment_id'], $tenantId]);
    if (!$appt) return;
    $settings = salon_settings($tenantId);
    $services = all('SELECT s.*, c.name AS category_name FROM appointment_services aps
                     JOIN services s ON s.id = aps.service_id AND s.tenant_id = aps.tenant_id
                     LEFT JOIN categories c ON c.id = s.category_id AND c.tenant_id = s.tenant_id
                     WHERE aps.tenant_id = ? AND aps.appointment_id = ?',
        [$tenantId, $appt['id']]);
    $cycles = array_map(fn($s) => care_maintenance_cycle_default($s), $services);
    $profile = care_profile($tenantId, (int)$appt['client_id']);
    if ($profile && (int)($profile['maintenance_days'] ?? 0) > 0) {
        $cycles[] = (int)$profile['maintenance_days'];
    }
    $cycle = $cycles ? min($cycles) : 21;
    $base = strtotime($appt['service_ends_at'] ?: $appt['starts_at']);
    $tasks = [
        ['followup_48h', date('Y-m-d H:i:s', $base + max(1, (int)$settings['followup_hours']) * 3600), null,
         'Seguimiento 48 h simulado: preguntar cómo quedó y registrar respuesta.'],
        ['guarantee', date('Y-m-d H:i:s', $base + max(1, (int)$settings['guarantee_days']) * 86400), null,
         'Garantía/retoque: revisar si corresponde según política del salón.'],
        ['next_appointment', date('Y-m-d H:i:s', strtotime($appt['starts_at']) + $cycle * 86400),
         date('Y-m-d', strtotime($appt['starts_at']) + $cycle * 86400),
         'Próximo turno sugerido según ciclo del servicio (' . $cycle . ' días).'],
    ];
    foreach ($tasks as [$type, $dueAt, $suggestedDate, $note]) {
        $exists = one('SELECT id FROM followup_tasks WHERE appointment_id = ? AND type = ?',
            [$appt['id'], $type]);
        if ($exists) continue;
        q('INSERT INTO followup_tasks
           (tenant_id,client_id,appointment_id,professional_id,type,due_at,suggested_date,
            status,channel,note,created_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $appt['client_id'], $appt['id'], $appt['professional_id'], $type,
             $dueAt, $suggestedDate, 'pending', 'simulated_whatsapp', $note, now_str()]);
    }
}

function care_stock_create(array $user, string $name, string $kind, string $unit,
                           int $qty, int $minQty): array
{
    if (!in_array($user['role'], ['owner'], true)) throw new DomainException('Sin permiso para esta acción.');
    $name = trim($name);
    if ($name === '') throw new DomainException('El insumo necesita nombre.');
    if (!in_array($kind, ['use', 'sale'], true)) throw new DomainException('Tipo de stock inválido.');
    if ($qty < 0 || $minQty < 0) throw new DomainException('Cantidades inválidas.');
    q('INSERT INTO stock_items
       (tenant_id,name,kind,unit,qty,min_qty,active,created_by,created_at,updated_at)
       VALUES (?,?,?,?,?,?,1,?,?,?)',
        [(int)$user['tenant_id'], mb_substr($name, 0, 160), $kind,
         mb_substr(trim($unit) ?: 'unidad', 0, 30), $qty, $minQty,
         (int)$user['id'], now_str(), now_str()]);
    $item = one('SELECT * FROM stock_items WHERE id = ?', [last_id()]);
    if ($qty !== 0) {
        q('INSERT INTO stock_movements (tenant_id,stock_item_id,delta_qty,type,reason,created_by,created_at)
           VALUES (?,?,?,?,?,?,?)',
            [(int)$user['tenant_id'], $item['id'], $qty, 'initial', 'Stock inicial', (int)$user['id'], now_str()]);
    }
    audit((int)$user['tenant_id'], (int)$user['id'], 'stock_item_created', 'stock_item', (int)$item['id']);
    return $item;
}

function care_stock_adjust(array $user, int $itemId, int $delta, string $type, string $reason): array
{
    if (!in_array($user['role'], ['owner', 'reception'], true)) throw new DomainException('Sin permiso para esta acción.');
    if ($delta === 0) throw new DomainException('El ajuste no puede ser cero.');
    if (!in_array($type, ['adjustment', 'use', 'sale', 'count', 'purchase'], true)) {
        throw new DomainException('Tipo de movimiento inválido.');
    }
    if (trim($reason) === '') throw new DomainException('El ajuste de stock necesita motivo.');
    $tenantId = (int)$user['tenant_id'];
    return tx(function () use ($user, $tenantId, $itemId, $delta, $type, $reason) {
        $item = lock_row('SELECT * FROM stock_items WHERE id = ? AND tenant_id = ? AND active = 1',
            [$itemId, $tenantId]);
        if (!$item) throw new DomainException('Ese insumo no existe en tu salón.');
        $newQty = (int)$item['qty'] + $delta;
        if ($newQty < 0) throw new DomainException('No hay stock suficiente para ese movimiento.');
        q('UPDATE stock_items SET qty = ?, updated_at = ? WHERE id = ? AND tenant_id = ?',
            [$newQty, now_str(), $itemId, $tenantId]);
        q('INSERT INTO stock_movements (tenant_id,stock_item_id,delta_qty,type,reason,created_by,created_at)
           VALUES (?,?,?,?,?,?,?)',
            [$tenantId, $itemId, $delta, $type, mb_substr(trim($reason), 0, 255),
             (int)$user['id'], now_str()]);
        audit($tenantId, (int)$user['id'], 'stock_adjusted', 'stock_item', $itemId,
            ['delta_qty' => $delta, 'type' => $type, 'new_qty' => $newQty]);
        return one('SELECT * FROM stock_items WHERE id = ?', [$itemId]);
    });
}
