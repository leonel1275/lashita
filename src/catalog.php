<?php
declare(strict_types=1);

// Catálogo por servicio + foto post-turno + reseña (2026-12-22, Leonel).
// Reglas duras:
// - Sin aprobación de la clienta la foto NUNCA se publica: queda privada.
// - Publicar exige además moderación de la dueña (owner_status=approved).
// - Una reseña por turno (unique appointment_id), idempotente.
// - Revocación de la clienta despublica al instante.
// - Reseña negativa queda en el registro interno; la dueña decide publicar.

function catalog_photo_dir(): string
{
    // Misma carpeta privada que las fotos de ficha: fuera del docroot,
    // ya incluida en el backup cifrado. Nunca se sirve sin chequeo.
    return care_photo_dir();
}

function catalog_stars_html(int $stars): string
{
    $stars = max(0, min(5, $stars));
    return '<span class="stars" aria-label="' . $stars . ' de 5 estrellas">'
        . str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) . '</span>';
}

function catalog_first_name(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    return $parts[0] ?? 'Clienta';
}

// Foto publicada = clienta aprobó (o demo pública rotulada) + dueña aprobó
// + no revocada. Es la única condición que mira el catálogo público.
function catalog_photo_is_published(array $p): bool
{
    return ($p['owner_status'] ?? '') === 'approved'
        && empty($p['revoked_at']) && empty($p['client_rejected_at'])
        && (!empty($p['client_approved_at']) || ($p['source'] ?? '') === 'demo_public');
}

// Fotos publicadas de un servicio (directas demo o vía turno con ese servicio).
function catalog_photos_for_service(int $tenantId, int $serviceId, int $limit = 12): array
{
    $rows = all(
        "SELECT DISTINCT cp.* FROM service_catalog_photos cp
         LEFT JOIN appointment_services aps ON aps.appointment_id = cp.appointment_id
         WHERE cp.tenant_id = ? AND cp.owner_status = 'approved'
           AND cp.revoked_at IS NULL AND cp.client_rejected_at IS NULL
           AND (cp.client_approved_at IS NOT NULL OR cp.source = 'demo_public')
           AND (cp.service_id = ? OR aps.service_id = ?)
         ORDER BY cp.created_at DESC LIMIT " . max(1, $limit),
        [$tenantId, $serviceId, $serviceId]);
    return $rows;
}

// Reseñas publicadas de un servicio + promedio honesto (sin reseñas = null).
function catalog_reviews_for_service(int $tenantId, int $serviceId, int $limit = 10): array
{
    $rows = all(
        "SELECT DISTINCT r.* FROM service_reviews r
         LEFT JOIN appointment_services aps ON aps.appointment_id = r.appointment_id
         WHERE r.tenant_id = ? AND r.status = 'approved'
           AND (r.service_id = ? OR aps.service_id = ?)
         ORDER BY r.created_at DESC LIMIT " . max(1, $limit),
        [$tenantId, $serviceId, $serviceId]);
    $agg = one(
        "SELECT COUNT(DISTINCT r.id) AS c, AVG(r.stars) AS avg_stars FROM service_reviews r
         LEFT JOIN appointment_services aps ON aps.appointment_id = r.appointment_id
         WHERE r.tenant_id = ? AND r.status = 'approved'
           AND (r.service_id = ? OR aps.service_id = ?)",
        [$tenantId, $serviceId, $serviceId]);
    return [
        'reviews' => $rows,
        'count' => (int)($agg['c'] ?? 0),
        'avg' => ($agg && $agg['avg_stars'] !== null) ? round((float)$agg['avg_stars'], 1) : null,
    ];
}

function catalog_photo_for_appointment(int $tenantId, int $appointmentId): ?array
{
    return one('SELECT * FROM service_catalog_photos WHERE tenant_id = ? AND appointment_id = ?',
        [$tenantId, $appointmentId]);
}

function catalog_review_for_appointment(int $tenantId, int $appointmentId): ?array
{
    return one('SELECT * FROM service_reviews WHERE tenant_id = ? AND appointment_id = ?',
        [$tenantId, $appointmentId]);
}

// Sube la foto del resultado al terminar el turno. Empleada solo sus turnos,
// dueña cualquiera de su salón. Queda privada esperando aprobación clienta.
// Si la clienta revocó/rechazó el permiso de foto, no se sube nada.
function catalog_upload_result_photo(array $user, int $appointmentId, array $file): array
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) {
        throw new DomainException('Sin permiso para esta acción.');
    }
    $tenantId = (int)$user['tenant_id'];
    $appt = one('SELECT * FROM appointments WHERE id = ? AND tenant_id = ?',
        [$appointmentId, $tenantId]);
    if (!$appt) throw new DomainException('Turno inexistente en este salón.');
    if ($user['role'] === 'employee'
        && (int)$appt['professional_id'] !== (int)($user['professional_id'] ?? 0)) {
        throw new DomainException('Solo podés subir la foto de tus turnos.');
    }
    if (in_array($appt['status'], ['cancelled', 'expired', 'no_show'], true)) {
        throw new DomainException('Ese turno no se realizó: no lleva foto de resultado.');
    }
    $client = one('SELECT * FROM clients WHERE id = ? AND tenant_id = ?',
        [(int)$appt['client_id'], $tenantId]);
    if (!$client || !empty($client['anonymized_at'])) {
        throw new DomainException('Clienta anonimizada: no se sube foto.');
    }
    $consent = care_latest_consent($tenantId, (int)$appt['client_id'], 'photo');
    if ($consent && ($consent['status'] !== 'accepted' || !empty($consent['revoked_at']))) {
        audit($tenantId, (int)$user['id'], 'catalog_photo_blocked_no_consent', 'appointment', $appointmentId);
        throw new DomainException('La clienta no tiene permiso de foto vigente: no se sube.');
    }
    $existing = catalog_photo_for_appointment($tenantId, $appointmentId);
    if ($existing && empty($existing['revoked_at'])) {
        return $existing; // idempotente: una foto de resultado por turno
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || (int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > 5 * 1024 * 1024) {
        throw new DomainException('La foto debe pesar menos de 5 MB.');
    }
    $mime = mime_content_type($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) throw new DomainException('La foto debe ser JPG, PNG o WebP.');
    $dir = catalog_photo_dir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $name = bin2hex(random_bytes(18)) . '.' . $ext;
    $moved = is_uploaded_file($file['tmp_name'])
        ? move_uploaded_file($file['tmp_name'], $dir . '/' . $name)
        : copy($file['tmp_name'], $dir . '/' . $name);
    if (!$moved) throw new DomainException('No se pudo guardar la foto.');
    @chmod($dir . '/' . $name, 0600);
    $serviceId = one('SELECT service_id FROM appointment_services
                      WHERE appointment_id = ? AND service_id IS NOT NULL ORDER BY id LIMIT 1',
        [$appointmentId]);
    // También queda en la ficha privada de la clienta (client_photos).
    $consentId = ($consent && $consent['status'] === 'accepted' && empty($consent['revoked_at']))
        ? (int)$consent['id'] : null;
    q('INSERT INTO client_photos
       (tenant_id,client_id,appointment_id,consent_id,storage_name,mime,public_allowed,created_by,created_at)
       VALUES (?,?,?,?,?,?,0,?,?)',
        [$tenantId, (int)$appt['client_id'], $appointmentId, $consentId, $name, $mime,
         (int)$user['id'], now_str()]);
    $clientPhotoId = last_id();
    if ($existing) { // revocada antes: se reemplaza el registro del turno
        q('DELETE FROM service_catalog_photos WHERE id = ?', [(int)$existing['id']]);
    }
    q("INSERT INTO service_catalog_photos
       (tenant_id,service_id,appointment_id,client_id,client_photo_id,storage_name,mime,
        source,owner_status,created_by,created_at)
       VALUES (?,?,?,?,?,?,?,'appointment','pending',?,?)",
        [$tenantId, $serviceId ? (int)$serviceId['service_id'] : null, $appointmentId,
         (int)$appt['client_id'], $clientPhotoId, $name, $mime, (int)$user['id'], now_str()]);
    $photo = one('SELECT * FROM service_catalog_photos WHERE id = ?', [last_id()]);
    audit($tenantId, (int)$user['id'], 'catalog_photo_uploaded', 'appointment', $appointmentId,
        ['photo_id' => (int)$photo['id'], 'client_id' => (int)$appt['client_id']]);
    // Aviso a la clienta por el outbox existente (fake en staging, sin envío real).
    try {
        wa_enqueue_for_appointment($appointmentId, 'resena_foto', [
            'detalle' => 'tu resultado',
            'extra' => 'desde tu link seguro del turno',
        ], 'wa-review-photo-appt-' . $appointmentId);
    } catch (Throwable $ex) { error_log('WA reseña: ' . $ex->getMessage()); }
    return $photo;
}

// Decisión de la clienta desde su link seguro: aprobar / rechazar / revocar.
function catalog_client_photo_decision(array $appt, string $decision): array
{
    $tenantId = (int)$appt['tenant_id'];
    $photo = catalog_photo_for_appointment($tenantId, (int)$appt['id']);
    if (!$photo) throw new DomainException('Este turno no tiene foto de resultado.');
    if ($decision === 'approve') {
        if (!empty($photo['revoked_at'])) throw new DomainException('La foto fue revocada.');
        q('UPDATE service_catalog_photos
           SET client_approved_at = ?, client_rejected_at = NULL WHERE id = ?',
            [now_str(), (int)$photo['id']]);
        q('UPDATE client_photos SET public_allowed = 1 WHERE id = ?', [(int)($photo['client_photo_id'] ?? 0)]);
        audit($tenantId, null, 'catalog_photo_client_approved', 'appointment', (int)$appt['id'],
            ['photo_id' => (int)$photo['id']]);
    } elseif ($decision === 'reject') {
        q('UPDATE service_catalog_photos
           SET client_rejected_at = ?, client_approved_at = NULL WHERE id = ?',
            [now_str(), (int)$photo['id']]);
        q('UPDATE client_photos SET public_allowed = 0 WHERE id = ?', [(int)($photo['client_photo_id'] ?? 0)]);
        audit($tenantId, null, 'catalog_photo_client_rejected', 'appointment', (int)$appt['id'],
            ['photo_id' => (int)$photo['id']]);
    } elseif ($decision === 'revoke') {
        q('UPDATE service_catalog_photos
           SET revoked_at = ?, client_approved_at = NULL WHERE id = ?',
            [now_str(), (int)$photo['id']]);
        q('UPDATE client_photos SET public_allowed = 0, revoked_at = ? WHERE id = ?',
            [now_str(), (int)($photo['client_photo_id'] ?? 0)]);
        audit($tenantId, null, 'catalog_photo_client_revoked', 'appointment', (int)$appt['id'],
            ['photo_id' => (int)$photo['id']]);
    } else {
        throw new DomainException('Decisión inválida.');
    }
    return one('SELECT * FROM service_catalog_photos WHERE id = ?', [(int)$photo['id']]);
}

// Reseña de la clienta: una por turno, idempotente (reenviar no duplica ni
// pisa la ya registrada). Nace pendiente de moderación de la dueña.
function catalog_submit_review(array $appt, int $stars, string $comment): array
{
    $tenantId = (int)$appt['tenant_id'];
    $existing = catalog_review_for_appointment($tenantId, (int)$appt['id']);
    if ($existing) return $existing;
    if (!in_array($appt['status'], ['completed', 'confirmed'], true)
        && !catalog_photo_for_appointment($tenantId, (int)$appt['id'])) {
        throw new DomainException('La reseña se deja después del turno.');
    }
    if ($stars < 1 || $stars > 5) throw new DomainException('Elegí de 1 a 5 estrellas.');
    $comment = mb_substr(trim($comment), 0, 500);
    $serviceId = one('SELECT service_id FROM appointment_services
                      WHERE appointment_id = ? AND service_id IS NOT NULL ORDER BY id LIMIT 1',
        [(int)$appt['id']]);
    $client = one('SELECT name FROM clients WHERE id = ? AND tenant_id = ?',
        [(int)$appt['client_id'], $tenantId]);
    try {
        q("INSERT INTO service_reviews
           (tenant_id,service_id,appointment_id,client_id,stars,comment,client_first_name,status,created_at)
           VALUES (?,?,?,?,?,?,?,'pending',?)",
            [$tenantId, $serviceId ? (int)$serviceId['service_id'] : null, (int)$appt['id'],
             (int)$appt['client_id'], $stars, $comment !== '' ? $comment : null,
             catalog_first_name($client['name'] ?? 'Clienta'), now_str()]);
    } catch (PDOException) {
        $existing = catalog_review_for_appointment($tenantId, (int)$appt['id']);
        if ($existing) return $existing;
        throw new DomainException('No se pudo guardar la reseña.');
    }
    $review = one('SELECT * FROM service_reviews WHERE id = ?', [last_id()]);
    audit($tenantId, null, 'review_submitted', 'appointment', (int)$appt['id'],
        ['review_id' => (int)$review['id'], 'stars' => $stars]);
    return $review;
}

// Moderación dueña: aprobar/ocultar foto o reseña, siempre auditado.
function catalog_moderate(array $user, string $kind, int $id, string $action): void
{
    if ($user['role'] !== 'owner') throw new DomainException('Solo la dueña modera el catálogo.');
    if (!in_array($action, ['approve', 'hide'], true)) throw new DomainException('Acción inválida.');
    $tenantId = (int)$user['tenant_id'];
    if ($kind === 'photo') {
        $photo = one('SELECT * FROM service_catalog_photos WHERE id = ? AND tenant_id = ?',
            [$id, $tenantId]);
        if (!$photo) throw new DomainException('Foto inexistente en este salón.');
        if ($action === 'approve' && !catalog_photo_is_published(array_merge($photo, ['owner_status' => 'approved']))) {
            throw new DomainException('Sin aprobación de la clienta la foto no se puede publicar.');
        }
        q('UPDATE service_catalog_photos SET owner_status = ?, moderated_by = ?, moderated_at = ?
           WHERE id = ?', [$action === 'approve' ? 'approved' : 'hidden',
            (int)$user['id'], now_str(), $id]);
        audit($tenantId, (int)$user['id'], 'catalog_photo_moderated', 'catalog_photo', $id,
            ['action' => $action]);
    } elseif ($kind === 'review') {
        $review = one('SELECT * FROM service_reviews WHERE id = ? AND tenant_id = ?',
            [$id, $tenantId]);
        if (!$review) throw new DomainException('Reseña inexistente en este salón.');
        q('UPDATE service_reviews SET status = ?, moderated_by = ?, moderated_at = ? WHERE id = ?',
            [$action === 'approve' ? 'approved' : 'hidden', (int)$user['id'], now_str(), $id]);
        audit($tenantId, (int)$user['id'], 'review_moderated', 'service_review', $id,
            ['action' => $action, 'stars' => (int)$review['stars']]);
    } else {
        throw new DomainException('Tipo inválido.');
    }
}

// Sirve una foto del catálogo según contexto: pública solo si publicada;
// privada solo dueña/empleada del turno o la clienta con su token.
function catalog_serve_photo(array $photo): never
{
    $path = catalog_photo_dir() . '/' . basename((string)$photo['storage_name']);
    if (!is_file($path)) { http_response_code(404); exit('Foto no encontrada'); }
    header('Content-Type: ' . $photo['mime']);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($path);
    exit;
}
