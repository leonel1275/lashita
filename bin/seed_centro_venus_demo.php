<?php
declare(strict_types=1);
// Seed idempotente SOLO staging: tenant demo Centro Venus sin consentimiento.
// Uso en servidor: LASHITA_APP_ROOT=/home/lashstg/app php seed_demo_staging.php
$root = getenv('LASHITA_APP_ROOT') ?: '/home/lashstg/app';
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/care.php';
require $root . '/src/catalog.php';
if (!is_staging()) { fwrite(STDERR, "Solo staging\n"); exit(1); }
migrate();

$slug = 'centro-venus-demo';
$name = 'Centro Venus (demo, sin consentimiento, no contactar)';
$tenant = one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
if (!$tenant) {
    q('INSERT INTO tenants (slug,name,status,created_at) VALUES (?,?,?,?)', [$slug, $name, 'active', now_str()]);
    $tenant = one('SELECT * FROM tenants WHERE id = ?', [last_id()]);
} else {
    q('UPDATE tenants SET name=?, status=? WHERE id=?', [$name, 'active', $tenant['id']]);
}
$tid = (int)$tenant['id'];
$branch = one('SELECT * FROM branches WHERE tenant_id=? ORDER BY id LIMIT 1', [$tid]);
if (!$branch) {
    q('INSERT INTO branches (tenant_id,name) VALUES (?,?)', [$tid, 'Blas Parera 488, Castelar Sur (demo)']);
    $branch = one('SELECT * FROM branches WHERE id=?', [last_id()]);
}
$bid = (int)$branch['id'];
salon_settings($tid);
$policy = 'DEMO sin consentimiento del centro y sin cobros reales. Precios a consultar: '
    . 'el $0 que muestra el sistema significa precio no publicado, no gratis. '
    . 'Horarios, profesionales y duraciones son de ejemplo. No contactar al centro por esta demo.';
q('UPDATE salon_settings SET booking_window_days=7, allow_next_week=0, deposit_percent=0, '
    . 'cancel_hours=24, resources_count=2, resource_name=?, policy_text=? WHERE tenant_id=?',
    ['sillones/camillas (demo)', $policy, $tid]);
for ($d = 0; $d <= 6; $d++) {
    $closed = $d === 0 ? 1 : 0;
    if (opening_for($tid, $d)) {
        q('UPDATE opening_hours SET opens=?,closes=?,closed=? WHERE tenant_id=? AND weekday=?',
            ['10:00', '18:00', $closed, $tid, $d]);
    } else {
        q('INSERT INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,?)',
            [$tid, $d, '10:00', '18:00', $closed]);
    }
}

function pro(int $tid, int $bid, string $name, string $spec, int $sort): int {
    $p = one('SELECT * FROM professionals WHERE tenant_id=? AND name=?', [$tid, $name]);
    if (!$p) {
        q('INSERT INTO professionals (tenant_id,branch_id,name,specialty_public,active,sort) VALUES (?,?,?,?,1,?)',
            [$tid, $bid, $name, $spec, $sort]);
        $p = one('SELECT * FROM professionals WHERE id=?', [last_id()]);
    } else {
        q('UPDATE professionals SET specialty_public=?, active=1, sort=? WHERE id=? AND tenant_id=?',
            [$spec, $sort, $p['id'], $tid]);
    }
    $pid = (int)$p['id'];
    q('DELETE FROM professional_hours WHERE tenant_id=? AND professional_id=?', [$tid, $pid]);
    for ($d = 1; $d <= 6; $d++) {
        q('INSERT INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end) VALUES (?,?,?,?,?,?,?)',
            [$tid, $pid, $d, '10:00', '18:00', '14:00', '15:00']);
    }
    return $pid;
}
$p1 = pro($tid, $bid, 'Profesional demo 1', 'Uñas (ejemplo demo)', 1);
$p2 = pro($tid, $bid, 'Profesional demo 2', 'Estética integral (ejemplo demo)', 2);

$cats = [
    'Uñas' => 'Lo fuerte del feed · precio a consultar',
    'Cejas y pestañas' => 'Vigencia 2024 a confirmar · precio a consultar',
    'Capilar' => 'Vigencia 2024 a confirmar · precio a consultar',
    'Corporal' => 'Vigencia 2024 a confirmar · precio a consultar',
    'Depilación' => 'Vigencia 2024 a confirmar · precio a consultar',
    'Espiritual' => 'Vigencia 2024 a confirmar · precio a consultar',
    'Extra' => 'Vigencia 2024 a confirmar · precio a consultar',
];
$catIds = []; $sort = 1;
foreach ($cats as $cat => $tag) {
    $row = one('SELECT * FROM categories WHERE tenant_id=? AND name=?', [$tid, $cat]);
    $img = $cat === 'Uñas' ? '/uploads/centro-venus/hero.webp' : null;
    if (!$row) {
        q('INSERT INTO categories (tenant_id,name,tagline,image_path,sort,active) VALUES (?,?,?,?,?,1)',
            [$tid, $cat, $tag, $img, $sort]);
        $row = one('SELECT * FROM categories WHERE id=?', [last_id()]);
    } else {
        q('UPDATE categories SET tagline=?, image_path=?, sort=?, active=1 WHERE id=? AND tenant_id=?',
            [$tag, $img, $sort, $row['id'], $tid]);
    }
    $catIds[$cat] = (int)$row['id']; $sort++;
}

// [categoria, servicio, duracion demo, foto|null, profesionales]
$services = [
    ['Uñas','Semipermanente',60,'semi.webp',[$p1]],
    ['Uñas','Kapping gel',75,'kapping.webp',[$p1]],
    ['Uñas','Soft gel',90,'soft.webp',[$p1]],
    ['Uñas','Esculpidas en polygel',120,'esculpidas.webp',[$p1]],
    ['Uñas','Diseños personalizados',30,'disenos.webp',[$p1]],
    ['Cejas y pestañas','Laminado y perfilado de cejas',60,null,[$p2]],
    ['Cejas y pestañas','Lifting de pestañas',60,null,[$p2]],
    ['Cejas y pestañas','Extensiones de pestañas',120,null,[$p2]],
    ['Capilar','Liso Premium extra ácido',120,null,[$p2]],
    ['Capilar','Alisado 4D',120,null,[$p2]],
    ['Capilar','Alisado 3 en 1',120,null,[$p2]],
    ['Capilar','Levanta muertos',60,null,[$p2]],
    ['Capilar','Shock de keratina',60,null,[$p2]],
    ['Corporal','Masajes descontracturantes / combinado relajante',60,null,[$p2]],
    ['Corporal','Spa de pies',60,null,[$p2]],
    ['Corporal','Pulido corporal',60,null,[$p2]],
    ['Corporal','Maderoterapia',60,null,[$p2]],
    ['Depilación','Cera de miel',45,null,[$p2]],
    ['Depilación','Cera azul',45,null,[$p2]],
    ['Espiritual','Reiki',60,null,[$p2]],
    ['Espiritual','Terapias alternativas',60,null,[$p2]],
    ['Espiritual','Limpieza energética',60,null,[$p2]],
    ['Extra','Gift card con servicios a elección',30,'rosa.webp',[$p1,$p2]],
];
$sort = 1;
foreach ($services as [$cat, $svcName, $dur, $img, $pros]) {
    $vig = $cat === 'Uñas' ? 'Servicio visto en Instagram.' : 'Servicio de destacadas 2024: vigencia a confirmar.';
    $desc = "Precio a consultar (no publicado). $vig Duración de ejemplo demo: $dur min.";
    $imgPath = $img ? '/uploads/centro-venus/' . $img : null;
    $row = one('SELECT * FROM services WHERE tenant_id=? AND name=?', [$tid, $svcName]);
    if (!$row) {
        q('INSERT INTO services (tenant_id,category_id,name,description,price_cents,price_from,deposit_percent,duration_min,prep_min,image_path,sort,active)
           VALUES (?,?,?,?,0,0,0,?,10,?,?,1)',
            [$tid, $catIds[$cat], $svcName, $desc, $dur, $imgPath, $sort]);
        $row = one('SELECT * FROM services WHERE id=?', [last_id()]);
    } else {
        q('UPDATE services SET category_id=?,description=?,price_cents=0,price_from=0,deposit_percent=0,'
            . 'duration_min=?,prep_min=10,image_path=?,sort=?,active=1 WHERE id=? AND tenant_id=?',
            [$catIds[$cat], $desc, $dur, $imgPath, $sort, $row['id'], $tid]);
    }
    q('DELETE FROM service_professionals WHERE tenant_id=? AND service_id=?', [$tid, $row['id']]);
    foreach ($pros as $pid) {
        q('INSERT INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)',
            [$tid, $row['id'], $pid]);
    }
    $sort++;
}
// Catálogo demo: solo fotos públicas ya cargadas, rotuladas demo, sin reseñas.
$catalogDemo = [
    'Semipermanente' => 'semi.webp', 'Kapping gel' => 'kapping.webp',
    'Soft gel' => 'soft.webp', 'Esculpidas en polygel' => 'esculpidas.webp',
    'Diseños personalizados' => 'disenos.webp',
];
$catalogCount = 0;
foreach ($catalogDemo as $svcName => $img) {
    $svc = one('SELECT id FROM services WHERE tenant_id=? AND name=?', [$tid, $svcName]);
    $src = $root . '/public/uploads/centro-venus/' . $img;
    if (!$svc || !is_file($src)) continue;
    $storage = 'centro-venus-demo-' . $img;
    $dir = catalog_photo_dir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    if (!is_file($dir . '/' . $storage)) copy($src, $dir . '/' . $storage);
    @chmod($dir . '/' . $storage, 0600);
    if (!one('SELECT id FROM service_catalog_photos WHERE storage_name=?', [$storage])) {
        q("INSERT INTO service_catalog_photos
           (tenant_id,service_id,storage_name,mime,source,caption,owner_status,created_at)
           VALUES (?,?,?,'image/webp','demo_public',?,'approved',?)",
            [$tid, (int)$svc['id'], $storage,
             'Foto pública de Instagram · demo sin consentimiento', now_str()]);
    }
    $catalogCount++;
}
audit($tid, null, 'demo_tenant_seeded', 'tenant', $tid, ['slug' => $slug, 'services' => count($services)]);
echo json_encode(['ok' => true, 'tenant_id' => $tid, 'slug' => $slug,
    'categories' => count($cats), 'services' => count($services), 'catalog_demo_photos' => $catalogCount,
    'tenants_total' => (int)one('SELECT COUNT(*) c FROM tenants')['c']],
    JSON_UNESCAPED_UNICODE) . PHP_EOL;
