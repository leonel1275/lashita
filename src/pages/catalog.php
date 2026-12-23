<?php
declare(strict_types=1);

// Catálogo público por servicio, reseña de la clienta y moderación dueña.

function catalog_service_html(int $tenantId, array $service): string
{
    $photos = catalog_photos_for_service($tenantId, (int)$service['id']);
    $rev = catalog_reviews_for_service($tenantId, (int)$service['id']);
    // Sin fotos ni reseñas no se muestra bloque vacío.
    if (!$photos && $rev['count'] === 0) return '';
    $open = (int)($_GET['catalogo'] ?? 0) === (int)$service['id'] ? ' open' : '';
    $h = '<div class="bk-sheet-backdrop' . $open . '" id="catalogo-' . (int)$service['id'] . '"'
        . ' role="dialog" aria-modal="true" aria-label="Trabajos de ' . e($service['name']) . '">'
        . '<div class="bk-sheet"><div class="bk-sheet-handle"></div>'
        . '<div class="bk-sheet-head"><div><h3>' . e($service['name']) . '</h3>'
        . '<p>Fotos y reseñas reales del salón</p></div>'
        . '<button type="button" class="bk-sheet-close" data-close-sheet aria-label="Cerrar">Cerrar</button></div>';
    if ($photos && $rev['count'] > 0) {
        $h .= '<div class="bk-sheet-tabs">'
            . '<button type="button" class="bk-sheet-tab active" data-sheet-tab="fotos">Recién aplicadas</button>'
            . '<button type="button" class="bk-sheet-tab" data-sheet-tab="resenas">Reseñas (' . $rev['count'] . ')</button>'
            . '</div>';
    }
    if ($photos) {
        $h .= '<div data-sheet-panel="fotos"><div class="catalog-grid">';
        foreach ($photos as $p) {
            $h .= '<figure><img src="/catalogo-foto/' . (int)$p['id'] . '" alt="Resultado de '
                . e($service['name']) . '" loading="lazy">'
                . ($p['caption'] ? '<figcaption>' . e($p['caption']) . '</figcaption>' : '')
                . '</figure>';
        }
        $h .= '</div></div>';
    }
    if ($rev['reviews']) {
        $h .= '<div data-sheet-panel="resenas"' . ($photos ? ' style="display:none"' : '') . '>'
            . '<p class="bk-sheet-avg">' . catalog_stars_html((int)round($rev['avg'])) . ' '
            . number_format($rev['avg'], 1, ',', '.')
            . ' (' . $rev['count'] . ($rev['count'] === 1 ? ' reseña' : ' reseñas') . ')</p>';
        foreach ($rev['reviews'] as $r) {
            $h .= '<div class="bk-review">' . catalog_stars_html((int)$r['stars'])
                . ' <strong>' . e($r['client_first_name']) . '</strong>'
                . ' <span class="muted">' . e(date('d/m/Y', strtotime($r['created_at']))) . '</span>'
                . ($r['comment'] ? '<div>' . e($r['comment']) . '</div>' : '')
                . '</div>';
        }
        $h .= '</div>';
    }
    return $h . '</div></div>';
}

// Sección foto + reseña en el link seguro de la clienta (/t/{token}).
function catalog_token_section_html(array $a, string $token): string
{
    $photo = catalog_photo_for_appointment((int)$a['tenant_id'], (int)$a['id']);
    $review = catalog_review_for_appointment((int)$a['tenant_id'], (int)$a['id']);
    $finished = $a['status'] === 'completed' || $photo;
    if (!$finished && !$review) return '';
    $h = '<div class="card"><h2>Tu resultado y tu reseña</h2>';
    if ($photo && empty($photo['revoked_at'])) {
        $h .= '<p><img class="result-photo" src="/t/' . e($token) . '/foto" alt="Foto de tu resultado"></p>';
        if (!empty($photo['client_approved_at'])) {
            $h .= '<p><span class="badge ok">Aprobaste publicar esta foto</span></p>'
                . '<p class="muted">Se muestra en el catálogo del servicio cuando la dueña la aprueba. '
                . 'Podés revocar cuando quieras y se despublica al instante.</p>'
                . '<form method="post" action="/t/' . e($token) . '/foto-decision">' . csrf_field()
                . '<button class="btn danger" name="decision" value="revoke" type="submit">Revocar y despublicar</button></form>';
        } elseif (!empty($photo['client_rejected_at'])) {
            $h .= '<p><span class="badge warn">No se publica</span></p>'
                . '<p class="muted">Queda solo en tu ficha privada. Si cambiás de idea, podés aprobarla.</p>'
                . '<form method="post" action="/t/' . e($token) . '/foto-decision">' . csrf_field()
                . '<button class="btn secondary" name="decision" value="approve" type="submit">Ahora sí, aprobar publicación</button></form>';
        } else {
            $h .= '<p>¿Podemos mostrar esta foto en el catálogo de este servicio? '
                . 'Sin tu aprobación no se publica nunca.</p>'
                . '<form method="post" action="/t/' . e($token) . '/foto-decision">' . csrf_field()
                . '<div class="row">'
                . '<button class="btn gold" name="decision" value="approve" type="submit">Sí, publicar</button>'
                . '<button class="btn secondary" name="decision" value="reject" type="submit">No publicar</button>'
                . '</div></form>';
        }
    } elseif ($photo) {
        $h .= '<p class="muted">Revocaste la publicación de tu foto: ya no se muestra en el catálogo.</p>';
    }
    if ($review) {
        $h .= '<p>Tu reseña: ' . catalog_stars_html((int)$review['stars'])
            . ($review['comment'] ? ' · ' . e($review['comment']) : '') . '</p>'
            . '<p class="muted">' . ($review['status'] === 'approved'
                ? 'Ya se muestra en el catálogo del servicio. ¡Gracias!'
                : 'Quedó registrada; la dueña la revisa antes de mostrarla.') . '</p>';
    } elseif ($finished) {
        $h .= '<form method="post" action="/t/' . e($token) . '/resena">' . csrf_field()
            . '<label>¿Cómo quedó tu servicio?</label><div class="star-row" role="radiogroup" aria-label="Estrellas">';
        for ($i = 5; $i >= 1; $i--) {
            $h .= '<label class="star-pick"><input type="radio" name="stars" value="' . $i . '" required>'
                . '<span>' . $i . ' ★</span></label>';
        }
        $h .= '</div>'
            . '<label>Comentario corto (opcional)<textarea name="comment" maxlength="500" '
            . 'placeholder="Ej. Quedó hermoso y duró un montón"></textarea></label>'
            . '<p class="muted">Se muestra solo tu nombre de pila, con la fecha, si la dueña aprueba la reseña.</p>'
            . '<p><button class="btn gold block" type="submit">Enviar mi reseña</button></p></form>';
    }
    $slug = $a['tenant_slug'] ?? '';
    if ($slug !== '') {
        $h .= '<p><a class="btn secondary block" href="/r/' . e($slug) . '">Reservar mi próximo turno</a></p>';
    }
    return $h . '</div>';
}

function action_public_photo_decision(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        catalog_client_photo_decision($a, $_POST['decision'] ?? '');
        flash(match ($_POST['decision'] ?? '') {
            'approve' => '¡Gracias! Tu foto se publica cuando la dueña la apruebe.',
            'reject' => 'Listo: tu foto no se publica, queda en tu ficha privada.',
            'revoke' => 'Publicación revocada: tu foto ya no se muestra.',
            default => 'Decisión registrada.',
        });
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

function action_public_review(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        catalog_submit_review($a, (int)($_POST['stars'] ?? 0), (string)($_POST['comment'] ?? ''));
        flash('¡Gracias por tu reseña! La dueña la revisa antes de mostrarla en el catálogo.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

// Foto propia desde el link seguro (privada, solo ese turno).
function action_public_token_photo(string $token): void
{
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Foto no encontrada'); }
    $photo = catalog_photo_for_appointment((int)$a['tenant_id'], (int)$a['id']);
    if (!$photo || !empty($photo['revoked_at'])) { http_response_code(404); exit('Foto no encontrada'); }
    catalog_serve_photo($photo);
}

// Foto pública del catálogo: solo si está publicada (clienta + dueña).
function action_catalog_photo_public(int $photoId): void
{
    $photo = one('SELECT * FROM service_catalog_photos WHERE id = ?', [$photoId]);
    if (!$photo || !catalog_photo_is_published($photo)) {
        http_response_code(404); exit('Foto no encontrada');
    }
    $tenant = one('SELECT status FROM tenants WHERE id = ?', [(int)$photo['tenant_id']]);
    if (!$tenant || $tenant['status'] !== 'active') { http_response_code(404); exit('Foto no encontrada'); }
    catalog_serve_photo($photo);
}

// Subida de foto de resultado desde el panel (dueña o empleada de su turno).
function action_appointment_result_photo(array $user, int $apptId): void
{
    csrf_check();
    try {
        catalog_upload_result_photo($user, $apptId, $_FILES['photo'] ?? []);
        flash('Foto del resultado guardada privada. La clienta decide si se publica y deja su reseña desde su link.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/turno/' . $apptId);
}

// Foto privada en panel: dueña o empleada del turno.
function action_catalog_photo_panel(array $user, int $photoId): void
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) forbid();
    $photo = one('SELECT * FROM service_catalog_photos WHERE id = ? AND tenant_id = ?',
        [$photoId, (int)$user['tenant_id']]);
    if (!$photo) { http_response_code(404); exit('Foto no encontrada'); }
    if ($user['role'] === 'employee' && $photo['appointment_id']) {
        $appt = one('SELECT professional_id FROM appointments WHERE id = ? AND tenant_id = ?',
            [(int)$photo['appointment_id'], (int)$user['tenant_id']]);
        if (!$appt || (int)$appt['professional_id'] !== (int)($user['professional_id'] ?? 0)) forbid();
    }
    audit((int)$user['tenant_id'], (int)$user['id'], 'catalog_photo_viewed', 'catalog_photo', $photoId);
    catalog_serve_photo($photo);
}

// Moderación de la dueña: fotos y reseñas pendientes/publicadas/ocultas.
function page_catalog_moderation(array $user): void
{
    require_role($user, ['owner']);
    $tid = (int)$user['tenant_id'];
    $body = page_title('Catálogo y reseñas', 'Nada se publica sin aprobación de la clienta y tuya. '
        . 'Lo oculto queda en el registro interno.');
    $photos = all(
        "SELECT cp.*, s.name AS service_name, c.name AS client_name
         FROM service_catalog_photos cp
         LEFT JOIN services s ON s.id = cp.service_id
         LEFT JOIN clients c ON c.id = cp.client_id
         WHERE cp.tenant_id = ? ORDER BY cp.created_at DESC LIMIT 60", [$tid]);
    $body .= '<h2>Fotos de resultados</h2>';
    if (!$photos) $body .= '<div class="card">Todavía no hay fotos. Se suben al terminar cada turno.</div>';
    foreach ($photos as $p) {
        $clientState = !empty($p['revoked_at']) ? 'revocada por la clienta'
            : (!empty($p['client_approved_at']) ? 'clienta aprobó publicar'
            : (!empty($p['client_rejected_at']) ? 'clienta NO quiere publicar'
            : (($p['source'] ?? '') === 'demo_public' ? 'foto pública demo' : 'esperando decisión de la clienta')));
        $published = catalog_photo_is_published($p);
        $body .= '<div class="card"><div class="row" style="align-items:flex-start">'
            . '<img class="result-photo" style="max-width:140px" src="/catalogo/foto/' . (int)$p['id'] . '" alt="">'
            . '<div><strong>' . e($p['service_name'] ?? 'Servicio') . '</strong>'
            . '<div class="muted">' . e($p['client_name'] ?? 'Demo') . ' · '
            . e(date('d/m/Y', strtotime($p['created_at']))) . '</div>'
            . '<p><span class="badge' . ($published ? ' ok' : ' warn') . '">'
            . ($published ? 'Publicada en catálogo' : 'No publicada') . '</span> '
            . '<span class="badge">' . e($clientState) . '</span> '
            . '<span class="badge">dueña: ' . e($p['owner_status']) . '</span></p>'
            . ($p['caption'] ? '<p class="muted">' . e($p['caption']) . '</p>' : '')
            . '<form method="post" action="/catalogo/moderar">' . csrf_field()
            . '<input type="hidden" name="kind" value="photo"><input type="hidden" name="id" value="' . (int)$p['id'] . '">'
            . '<div class="row">'
            . '<button class="btn gold" name="action" value="approve" type="submit">Aprobar y publicar</button>'
            . '<button class="btn secondary" name="action" value="hide" type="submit">Ocultar</button>'
            . '</div></form></div></div></div>';
    }
    $reviews = all(
        "SELECT r.*, s.name AS service_name FROM service_reviews r
         LEFT JOIN services s ON s.id = r.service_id
         WHERE r.tenant_id = ? ORDER BY r.created_at DESC LIMIT 60", [$tid]);
    $body .= '<h2>Reseñas</h2>';
    if (!$reviews) $body .= '<div class="card">Sin reseñas todavía.</div>';
    foreach ($reviews as $r) {
        $body .= '<div class="card">' . catalog_stars_html((int)$r['stars'])
            . ' <strong>' . e($r['client_first_name']) . '</strong>'
            . ' <span class="muted">' . e($r['service_name'] ?? '') . ' · '
            . e(date('d/m/Y', strtotime($r['created_at']))) . '</span>'
            . ($r['comment'] ? '<div>' . e($r['comment']) . '</div>' : '')
            . '<p><span class="badge' . ($r['status'] === 'approved' ? ' ok' : ' warn') . '">'
            . e(match ($r['status']) { 'approved' => 'Publicada', 'hidden' => 'Oculta (registro interno)', default => 'Pendiente' })
            . '</span></p>'
            . '<form method="post" action="/catalogo/moderar">' . csrf_field()
            . '<input type="hidden" name="kind" value="review"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<div class="row">'
            . '<button class="btn gold" name="action" value="approve" type="submit">Aprobar y publicar</button>'
            . '<button class="btn secondary" name="action" value="hide" type="submit">Ocultar</button>'
            . '</div></form></div>';
    }
    layout('Catálogo y reseñas', $body, $user);
}

function action_catalog_moderate(array $user): void
{
    require_role($user, ['owner']);
    csrf_check();
    try {
        catalog_moderate($user, $_POST['kind'] ?? '', (int)($_POST['id'] ?? 0), $_POST['action'] ?? '');
        flash('Moderación guardada y registrada.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/catalogo');
}

// Formulario de subida para detalle de turno / Terminé.
function catalog_upload_form_html(array $user, array $appt): string
{
    if (!in_array($user['role'], ['owner', 'employee'], true)) return '';
    if ($user['role'] === 'employee'
        && (int)$appt['professional_id'] !== (int)($user['professional_id'] ?? 0)) return '';
    if (in_array($appt['status'], ['cancelled', 'expired', 'no_show'], true)) return '';
    $photo = catalog_photo_for_appointment((int)$user['tenant_id'], (int)$appt['id']);
    $review = catalog_review_for_appointment((int)$user['tenant_id'], (int)$appt['id']);
    $h = '<div class="card"><h2>Foto del resultado y reseña</h2>';
    if ($photo && empty($photo['revoked_at'])) {
        $h .= '<p><img class="result-photo" style="max-width:180px" src="/catalogo/foto/'
            . (int)$photo['id'] . '" alt="Foto del resultado"></p>'
            . '<p class="muted">'
            . (!empty($photo['client_approved_at'])
                ? 'La clienta aprobó publicarla; falta tu aprobación en Catálogo y reseñas.'
                : (!empty($photo['client_rejected_at'])
                    ? 'La clienta no quiere publicarla: queda en su ficha privada.'
                    : 'Privada, esperando que la clienta apruebe publicarla desde su link.'))
            . '</p>';
    } else {
        $h .= '<form method="post" enctype="multipart/form-data" action="/turno/'
            . (int)$appt['id'] . '/foto-resultado">' . csrf_field()
            . '<label>Foto del resultado (JPG, PNG o WebP, hasta 5 MB)'
            . '<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>'
            . '<p class="muted">Queda privada: la clienta la aprueba o rechaza y deja su reseña '
            . 'desde su link seguro. Sin su aprobación no se publica.</p>'
            . '<p><button class="btn gold block" type="submit">Subir foto y pedir reseña</button></p></form>';
    }
    if ($review) {
        $h .= '<p>Reseña de la clienta: ' . catalog_stars_html((int)$review['stars'])
            . ' <span class="badge">' . e($review['status']) . '</span></p>';
    }
    return $h . '</div>';
}
