<?php
declare(strict_types=1);
// Tests catálogo por servicio + foto post-turno + reseña. php tests/catalogo.php
$root = dirname(__DIR__);
$dbFile = sys_get_temp_dir() . '/lashita-catalogo-test-' . getmypid() . '.sqlite';
@unlink($dbFile);
putenv('LASHITA_DB_DSN=sqlite:' . $dbFile);
putenv('LASHITA_ENV=test');
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/catalog.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  OK  $name\n"; }
    else { $fail++; echo "FAIL  $name $extra\n"; }
}
function throws(callable $fn): bool {
    try { $fn(); return false; } catch (DomainException) { return true; }
}
$env = ['LASHITA_DB_DSN' => 'sqlite:' . $dbFile, 'LASHITA_ENV' => 'test',
        'LASHITA_SEED_PASSWORD' => 'clave-de-test-123', 'PATH' => getenv('PATH')];
$proc = proc_open(PHP_BINARY . ' bin/seed.php', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
if (proc_close($proc) !== 0) { fwrite(STDERR, "seed falló: $err\n"); exit(1); }
register_shutdown_function(fn() => @unlink($dbFile));
migrate();

$tenant = one("SELECT * FROM tenants WHERE slug = 'estudio-ejemplo'");
$tid = (int)$tenant['id'];
$other = one("SELECT * FROM tenants WHERE slug != 'estudio-ejemplo' ORDER BY id LIMIT 1");
$owner = one("SELECT * FROM users WHERE email = 'duena@estudio-ejemplo.test'");
$reception = one("SELECT * FROM users WHERE email = 'recepcion@estudio-ejemplo.test'");
$julieta = one("SELECT * FROM users WHERE email = 'julieta@estudio-ejemplo.test'");
$camila = one("SELECT * FROM users WHERE email = 'camila@estudio-ejemplo.test'");
$otherOwner = one('SELECT * FROM users WHERE tenant_id = ? ORDER BY id LIMIT 1', [(int)$other['id']]);
$pros = [];
foreach (all('SELECT * FROM professionals WHERE tenant_id = ?', [$tid]) as $p) $pros[$p['name']] = $p;
$setId = (int)one("SELECT id FROM services WHERE tenant_id = ? AND name = 'Set completo de pestañas'", [$tid])['id'];
$maria = one("SELECT * FROM clients WHERE tenant_id = ? AND phone LIKE '%5555 0001'", [$tid]);

$png = tempnam(sys_get_temp_dir(), 'foto') . '.png';
file_put_contents($png, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
$file = ['error' => UPLOAD_ERR_OK, 'size' => filesize($png), 'tmp_name' => $png, 'name' => 'resultado.png'];

$slots = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
check('hay huecos', count($slots) >= 3);
[$apptId, $token] = create_appointment($tid, (int)$maria['id'], (int)$pros['Julieta']['id'],
    [$setId], $slots[0]['starts_at'], 'panel', (int)$owner['id'], true);
q("UPDATE appointments SET status = 'completed' WHERE id = ?", [$apptId]); // Terminé
$appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);

echo "== Foto post-turno ==\n";
check('recepción no sube foto', throws(fn() => catalog_upload_result_photo($reception, $apptId, $file)));
check('empleada ajena no sube foto', throws(fn() => catalog_upload_result_photo($camila, $apptId, $file)));
check('dueña de otro salón no sube foto',
    !$otherOwner || throws(fn() => catalog_upload_result_photo($otherOwner, $apptId, $file)));
$photo = catalog_upload_result_photo($julieta, $apptId, $file);
check('empleada sube foto de su turno, privada pendiente',
    $photo && $photo['owner_status'] === 'pending' && empty($photo['client_approved_at']));
check('archivo fuera del docroot', is_file(catalog_photo_dir() . '/' . $photo['storage_name'])
    && !str_contains(catalog_photo_dir(), '/public'));
check('segunda subida idempotente', (int)catalog_upload_result_photo($julieta, $apptId, $file)['id'] === (int)$photo['id']);
check('sin aprobación clienta no está en catálogo',
    catalog_photos_for_service($tid, $setId) === []);
check('dueña no puede publicar sin aprobación clienta',
    throws(fn() => catalog_moderate($owner, 'photo', (int)$photo['id'], 'approve')));
check('aviso WA fake en outbox (sin envío real)',
    one("SELECT id FROM wa_outbox WHERE template_name = 'resena_foto' AND appointment_id = ?", [$apptId]) !== null);

$photo = catalog_client_photo_decision($appt, 'approve');
check('clienta aprueba, aún falta dueña',
    !empty($photo['client_approved_at']) && catalog_photos_for_service($tid, $setId) === []);
catalog_moderate($owner, 'photo', (int)$photo['id'], 'approve');
check('clienta + dueña = publicada en catálogo',
    count(catalog_photos_for_service($tid, $setId)) === 1);

echo "== Reseña ==\n";
$rev0 = catalog_reviews_for_service($tid, $setId);
check('sin reseñas: promedio vacío honesto', $rev0['count'] === 0 && $rev0['avg'] === null);
check('estrellas inválidas rechazadas', throws(fn() => catalog_submit_review($appt, 6, 'x')));
$review = catalog_submit_review($appt, 5, 'Quedó hermoso');
check('reseña nace pendiente, nombre de pila',
    $review['status'] === 'pending' && $review['client_first_name'] === catalog_first_name($maria['name']));
check('reseña duplicada idempotente',
    (int)catalog_submit_review($appt, 1, 'otra')['id'] === (int)$review['id']
    && (int)one('SELECT COUNT(*) c FROM service_reviews WHERE appointment_id = ?', [$apptId])['c'] === 1);
check('pendiente no sale en catálogo', catalog_reviews_for_service($tid, $setId)['count'] === 0);
check('empleada no modera', throws(fn() => catalog_moderate($julieta, 'review', (int)$review['id'], 'approve')));
catalog_moderate($owner, 'review', (int)$review['id'], 'approve');
$rev1 = catalog_reviews_for_service($tid, $setId);
check('aprobada sale con promedio 5.0', $rev1['count'] === 1 && $rev1['avg'] === 5.0);

echo "== Negativa oculta + revocación ==\n";
[$appt2] = create_appointment($tid, (int)$maria['id'], (int)$pros['Julieta']['id'],
    [$setId], $slots[5]['starts_at'], 'panel', (int)$owner['id'], true);
q("UPDATE appointments SET status = 'completed' WHERE id = ?", [$appt2]);
$appt2Row = one('SELECT * FROM appointments WHERE id = ?', [$appt2]);
$neg = catalog_submit_review($appt2Row, 1, 'No me gustó');
catalog_moderate($owner, 'review', (int)$neg['id'], 'hide');
check('negativa oculta no sale pero queda en registro interno',
    catalog_reviews_for_service($tid, $setId)['count'] === 1
    && one('SELECT status FROM service_reviews WHERE id = ?', [(int)$neg['id']])['status'] === 'hidden');
$photo = catalog_client_photo_decision($appt, 'revoke');
check('revocación despublica al instante',
    catalog_photos_for_service($tid, $setId) === [] && !empty($photo['revoked_at']));

echo "== Rechazo y consentimiento ==\n";
$photo2 = catalog_upload_result_photo($owner, $appt2, $file);
check('dueña sube foto de turno de su salón', $photo2['owner_status'] === 'pending');
catalog_client_photo_decision($appt2Row, 'reject');
check('rechazada nunca se publica ni con dueña',
    throws(fn() => catalog_moderate($owner, 'photo', (int)$photo2['id'], 'approve'))
    && catalog_photos_for_service($tid, $setId) === []);
$slots3 = available_slots($tid, [$setId], (int)$pros['Julieta']['id'], 7);
[$appt3] = create_appointment($tid, (int)$maria['id'], (int)$pros['Julieta']['id'],
    [$setId], $slots3[3]['starts_at'], 'panel', (int)$owner['id'], true);
care_record_consent($tid, (int)$maria['id'], 'photo', 'rejected', 'test', $appt3);
check('permiso de foto rechazado bloquea subida',
    throws(fn() => catalog_upload_result_photo($julieta, $appt3, $file)));
$bad = tempnam(sys_get_temp_dir(), 'bad') . '.txt';
file_put_contents($bad, 'no es foto');
care_record_consent($tid, (int)$maria['id'], 'photo', 'accepted', 'test', $appt3);
check('archivo no imagen rechazado', throws(fn() => catalog_upload_result_photo($julieta, $appt3,
    ['error' => UPLOAD_ERR_OK, 'size' => filesize($bad), 'tmp_name' => $bad, 'name' => 'x.txt'])));
check('auditoría del flujo',
    (int)one("SELECT COUNT(*) c FROM audit_log WHERE tenant_id = ? AND action LIKE 'catalog_photo_%'
              OR action IN ('review_submitted','review_moderated')", [$tid])['c'] >= 6);

echo "\n$pass OK, $fail FAIL\n";
exit($fail ? 1 : 0);
