<?php
declare(strict_types=1);
// Solo staging: imagen representativa en todos los servicios de los tenants demo.
// Foto real ya cargada no se pisa; donde no hay, ilustrativa rotulada en el front
// (ruta /uploads/ilustrativas/), nunca como trabajo real ni en el catálogo.
$root = getenv('LASHITA_APP_ROOT') ?: dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
if (!is_staging()) { fwrite(STDERR, "Solo staging\n"); exit(1); }

$map = [
    'Laminado y perfilado de cejas' => 'laminado-cejas',
    'Perfilado de cejas' => 'perfilado-cejas',
    'Lifting de pestañas' => 'lifting-pestanas',
    'Extensiones de pestañas' => 'extensiones-pestanas',
    'Set completo de pestañas' => 'extensiones-pestanas',
    'Mantenimiento' => 'mantenimiento-pestanas',
    'Liso Premium extra ácido' => 'liso-premium',
    'Alisado 4D' => 'alisado',
    'Alisado 3 en 1' => 'alisado-3en1',
    'Levanta muertos' => 'levanta-muertos',
    'Shock de keratina' => 'shock-keratina',
    'Masajes descontracturantes / combinado relajante' => 'masajes',
    'Spa de pies' => 'spa-pies',
    'Pulido corporal' => 'pulido-corporal',
    'Maderoterapia' => 'maderoterapia',
    'Cera de miel' => 'cera-miel',
    'Cera azul' => 'cera-azul',
    'Reiki' => 'reiki',
    'Terapias alternativas' => 'terapias-alternativas',
    'Limpieza energética' => 'limpieza-energetica',
];
$out = [];
foreach (['centro-venus-demo', 'estudio-ejemplo'] as $slug) {
    $tenant = one('SELECT id FROM tenants WHERE slug=?', [$slug]);
    if (!$tenant) { $out[$slug] = 'sin tenant'; continue; }
    $tid = (int)$tenant['id'];
    $real = $illus = $sin = 0;
    foreach (all('SELECT id,name,image_path FROM services WHERE tenant_id=? AND active=1', [$tid]) as $s) {
        if ($s['image_path'] && !str_contains($s['image_path'], '/ilustrativas/')) { $real++; continue; }
        $img = $map[$s['name']] ?? null;
        if (!$img) { $sin++; continue; }
        q('UPDATE services SET image_path=? WHERE id=? AND tenant_id=?',
            ['/uploads/ilustrativas/' . $img . '.webp', $s['id'], $tid]);
        $illus++;
    }
    audit($tid, null, 'demo_service_images', 'tenant', $tid,
        ['reales' => $real, 'ilustrativas' => $illus, 'sin_imagen' => $sin]);
    $out[$slug] = ['reales' => $real, 'ilustrativas' => $illus, 'sin_imagen' => $sin];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE) . PHP_EOL;
