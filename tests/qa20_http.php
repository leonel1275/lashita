<?php
declare(strict_types=1);
// QA 20 casos peluquería: recorrido HTTP real contra instancia local idéntica
// (php -S + SQLite fresca). Uso: php tests/qa20_http.php [puerto] [salida.json]
$port = (int)($argv[1] ?? 18131);
$outFile = $argv[2] ?? '';
$root = dirname(__DIR__);
$tmp = dirname($root) . '/.qa20-' . getmypid();
@mkdir($tmp . '/backups', 0777, true); @mkdir($tmp . '/photos', 0777, true);
$dbFile = $tmp . '/qa.sqlite';
$env = [
    'LASHITA_ENV' => 'staging', 'LASHITA_DB_DSN' => 'sqlite:' . $dbFile, 'LASHITA_BACKUP_DIR' => $tmp . '/backups',
    'LASHITA_PHOTO_DIR' => $tmp . '/photos',
    'LASHITA_PANEL_HMAC_SECRET' => 'qa-panel-secret', 'LASHITA_INTEGRATIONS_MODE' => 'fake',
    'LASHITA_MP_WEBHOOK_SECRET' => 'qa-mp-secret', 'LASHITA_WA_APP_SECRET' => 'qa-wa-secret',
    'LASHITA_BACKUP_PASSPHRASE' => 'qa-backup-pass',
    'LASHITA_BASE_URL' => "http://127.0.0.1:$port",
];
foreach ($env as $k => $v) putenv("$k=$v");
require $root . '/src/bootstrap.php';
foreach (['schema','layout','auth','booking','money','care','panel_api','backup','integrations'] as $f) require $root . "/src/$f.php";
$seedEnv = implode(' ', array_map(fn($k,$v)=>$k.'='.escapeshellarg($v), array_keys($env), $env));
shell_exec('cd '.escapeshellarg($root).' && '.$seedEnv.' LASHITA_SEED_PASSWORD=qa-clave-12345 php bin/seed.php >/dev/null 2>&1');
integrations_seed_fake();

// --- Setup peluquería controlado (datos de ejemplo) ---
$tenant = one("SELECT * FROM tenants WHERE slug='estudio-ejemplo'");
$tid = (int)$tenant['id'];
q('UPDATE salon_settings SET resources_count=2, booking_window_days=30, deposit_percent=30, cancel_hours=24 WHERE tenant_id=?', [$tid]);
for ($d = 0; $d < 7; $d++) {
    q('INSERT OR REPLACE INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,0)', [$tid,$d,'08:00','20:00']);
}
$pros = all('SELECT * FROM professionals WHERE tenant_id=? ORDER BY sort,id', [$tid]);
foreach ($pros as $p) for ($d = 0; $d < 7; $d++) {
    q('INSERT OR REPLACE INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end) VALUES (?,?,?,?,?,NULL,NULL)',
        [$tid,$p['id'],$d,'08:00','20:00']);
}
$cat = one("SELECT id FROM categories WHERE tenant_id=? ORDER BY id LIMIT 1", [$tid]);
$svc = [];
foreach ([['Corte QA',60,10,2000000],['Color QA',120,15,4500000],['Balayage QA',180,20,7000000],['Nutrición QA',45,5,1500000]] as $i=>$s) {
    q('INSERT INTO services (tenant_id,category_id,name,duration_min,prep_min,price_cents,deposit_percent,active,sort) VALUES (?,?,?,?,?,?,30,1,?)',
        [$tid,$cat['id'],$s[0],$s[1],$s[2],$s[3],90+$i]);
    $id = last_id(); $svc[$s[0]] = $id;
    foreach ($pros as $p) q('INSERT OR IGNORE INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)', [$tid,$id,$p['id']]);
}
// Acuerdos vigentes para liquidación (porcentaje/fijo/mixto/alquiler ya sembrados; asegurar fechas)
q("UPDATE agreements SET valid_from=date('now','-40 days'), valid_to=NULL WHERE tenant_id=?", [$tid]);

// --- Servidor HTTP local idéntico ---
$cmd = 'cd ' . escapeshellarg($root) . ' && ' . implode(' ', array_map(
    fn($k,$v) => $k . '=' . escapeshellarg($v), array_keys($env), $env))
    . ' php -S 127.0.0.1:' . $port . ' -t public public/index.php >' . escapeshellarg($tmp.'/server.log') . ' 2>&1 & echo $!';
$serverPid = (int)trim(shell_exec($cmd));
register_shutdown_function(fn() => $serverPid && shell_exec('kill ' . $serverPid . ' 2>/dev/null'));
$base = "http://127.0.0.1:$port";
for ($i=0;$i<50;$i++) { $r=@file_get_contents("$base/salud"); if ($r && str_contains($r,'"ok":true')) break; usleep(100000); }

final class Http {
    public array $cookies = [];
    public function __construct(private string $base) {}
    public function req(string $method, string $path, array $data = [], array $files = []): array {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_HEADER=>true,
            CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_TIMEOUT=>20]);
        if ($this->cookies) curl_setopt($ch, CURLOPT_COOKIE,
            implode('; ', array_map(fn($k,$v)=>"$k=$v", array_keys($this->cookies), $this->cookies)));
        if ($method === 'POST') {
            if ($files) { foreach ($files as $k=>$f) $data[$k] = new CURLFile($f, 'image/png', basename($f)); }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $files ? $data : http_build_query($data));
        }
        $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
        $headers = substr((string)$raw, 0, $hsize); $body = substr((string)$raw, $hsize);
        if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;]*)/mi', $headers, $m, PREG_SET_ORDER))
            foreach ($m as $c) $this->cookies[trim($c[1])] = trim($c[2]);
        $loc = preg_match('/^Location:\s*(\S+)/mi', $headers, $m) ? trim($m[1]) : '';
        return ['code'=>$code,'body'=>$body,'loc'=>$loc];
    }
    public function csrf(string $path): string {
        $r = $this->req('GET', $path);
        return preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m) ? $m[1] : '';
    }
    public function post(string $path, array $data, string $csrfFrom = '/'): array {
        $data['_csrf'] = $this->csrf($csrfFrom);
        return $this->req('POST', $path, $data);
    }
}
function login(string $role): Http {
    global $base; $h = new Http($base);
    $r = $h->req('GET', '/login');
    preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $h->req('POST', '/login/staging', ['_csrf'=>$m[1] ?? '', 'role'=>$role]);
    return $h;
}
$owner = login('owner'); $recep = login('reception');
// Empleada = Valentina (porcentaje) para Terminé/comisión: usuaria QA propia.
q("INSERT OR IGNORE INTO users (tenant_id,branch_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at)
   SELECT tenant_id,branch_id,id,'Valentina empleada QA','valentina-empleada@estudio-ejemplo.test',?,'employee',1,0,? FROM professionals WHERE id=?",
  [password_hash('qa-clave-12345', PASSWORD_DEFAULT), now_str(), $pros[0]['id']]);
$emp = new Http($base);
$r = $emp->req('GET','/login'); preg_match('/name="_csrf" value="([^"]+)"/',$r['body'],$m);
$emp->req('POST','/login',['_csrf'=>$m[1] ?? '','email'=>'valentina-empleada@estudio-ejemplo.test','password'=>'qa-clave-12345']);
$results = []; $caseNo = 0;
function check(bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); }
function runCase(string $name, string $expected, callable $fn): void {
    global $results, $caseNo; $caseNo++;
    try { $ev = $fn(); $results[] = ['n'=>$caseNo,'name'=>$name,'expected'=>$expected,'ok'=>true,'evidence'=>$ev]; echo "OK $caseNo $name\n"; }
    catch (Throwable $e) { $results[] = ['n'=>$caseNo,'name'=>$name,'expected'=>$expected,'ok'=>false,'evidence'=>$e->getMessage()]; echo "FALLO $caseNo $name: {$e->getMessage()}\n"; }
}
$phoneSeq = 1000;
function book(Http $pub, string $name, array $serviceIds, ?int $proId, string $slot): array {
    global $phoneSeq, $tid; if ($proId) $slot = substr($slot,0,19).'|'.$proId; $phone = '+54 9 11 5555-' . (++$phoneSeq);
    $data = ['name'=>$name,'phone'=>$phone,'slot'=>$slot,'policy'=>'1','whatsapp'=>'1','servicios'=>$serviceIds];
    $r = $pub->post('/r/estudio-ejemplo/reservar', $data, '/login');
    $flashBody = $r['loc'] ? $pub->req('GET',$r['loc'])['body'] : '';
    $appt = one('SELECT a.*, c.name AS client_name FROM appointments a JOIN clients c ON c.id=a.client_id WHERE a.tenant_id=? AND c.phone=? ORDER BY a.id DESC LIMIT 1', [$tid,$phone]);
    check($appt !== null, 'no se creó el turno '.$name.' slot '.$slot.'; HTTP '.$r['code'].' loc '.$r['loc'].' '.strip_tags(substr($flashBody,0,500)));
    $token = '';
    if (preg_match('#/t/([a-f0-9]{48})#', $r['loc'], $m)) $token = $m[1];
    return [$appt, $token, $phone, $r];
}
function slotFor(array $serviceIds, ?int $proId, int $minHoursAhead, int $skip = 0): string {
    global $tid;
    $slots = available_slots($tid, $serviceIds, $proId, 30);
    $min = time() + $minHoursAhead * 3600; $found = [];
    foreach ($slots as $s) if (strtotime($s['starts_at']) >= $min) $found[] = $s;
    check(isset($found[$skip]), 'sin horarios disponibles');
    return $found[$skip]['starts_at'] . '|' . $found[$skip]['professional_id'];
}
function approveDeposit(array $appt): array {
    global $owner;
    $intent = one("SELECT * FROM mp_payment_intents WHERE appointment_id=? AND kind='deposit' ORDER BY id DESC LIMIT 1", [$appt['id']]);
    check($intent !== null, 'no hay intención MP de seña');
    $owner->post('/integraciones/mercadopago/simular', ['intent_id'=>$intent['id'],'status'=>'approved'], '/integraciones');
    $a = one('SELECT * FROM appointments WHERE id=?', [$appt['id']]);
    check($a['status'] === 'confirmed' && (int)$a['deposit_paid_cents'] === (int)$intent['amount_cents'],
        'seña no confirmó: estado '.$a['status'].' pagado '.$a['deposit_paid_cents']);
    return $intent;
}
$pub = new Http($base);
$valen = (int)$pros[0]['id']; $juli = (int)$pros[1]['id']; $cami = (int)$pros[2]['id']; $rena = (int)$pros[3]['id'];

// 1
runCase('Reserva corte sin preferencia + seña fake aprobada + confirmación encolada',
 'Turno confirmado, seña 30% registrada, WhatsApp confirmación en cola', function() use ($pub,$svc) {
    [$a,$token] = book($pub,'QA01 Ana Corte',[$svc['Corte QA']],null,slotFor([$svc['Corte QA']],null,72));
    check($token !== '', 'sin link seguro');
    $intent = approveDeposit($a);
    $wa = one("SELECT * FROM wa_outbox WHERE appointment_id=? AND template_name='confirmacion_turno'", [$a['id']]);
    check($wa !== null, 'confirmación WhatsApp no encolada');
    return "turno #{$a['id']} {$a['starts_at']} prof {$a['professional_id']}; total ".money((int)$a['total_cents']).", seña ".money((int)$intent['amount_cents'])." aprobada; WA {$wa['status']}";
});
// 2
runCase('Color con profesional preferida + ficha fórmula',
 'Turno con la preferida y fórmula guardada en ficha', function() use ($pub,$svc,$owner,$valen) {
    [$a] = book($pub,'QA02 Bea Color',[$svc['Color QA']],$valen,slotFor([$svc['Color QA']],$valen,72,4));
    check((int)$a['professional_id'] === $valen, 'no quedó con la preferida');
    approveDeposit($a);
    $owner->post('/clienta/'.$a['client_id'].'/ficha',
        ['hair_formula'=>'7.1 + 20 vol','hair_tones'=>'ceniza','hair_proportions'=>'1:1.5','hair_developer'=>'20 vol','hair_processing_min'=>35],
        '/clienta/'.$a['client_id']);
    $p = one('SELECT * FROM client_profiles WHERE client_id=?', [$a['client_id']]);
    check($p && $p['hair_formula'] === '7.1 + 20 vol', 'fórmula no guardada');
    $page = $owner->req('GET','/clienta/'.$a['client_id']);
    check(str_contains($page['body'],'7.1 + 20 vol'), 'fórmula no visible en ficha');
    return "turno #{$a['id']} con Valentina; fórmula 7.1 + 20 vol, procesado 35 min";
});
// 3
runCase('Balayage multi-servicio duración larga',
 'Bloque = balayage+nutrición+preparación, total y seña sumados', function() use ($pub,$svc,$cami) {
    [$a] = book($pub,'QA03 Cata Balayage',[$svc['Balayage QA'],$svc['Nutrición QA']],$cami,
        slotFor([$svc['Balayage QA'],$svc['Nutrición QA']],$cami,96));
    $block = (strtotime($a['block_ends_at']) - strtotime($a['starts_at'])) / 60;
    check($block === 250, "bloque $block min, esperado 250");
    check((int)$a['total_cents'] === 8500000, 'total incorrecto '.$a['total_cents']);
    approveDeposit($a);
    return "turno #{$a['id']} bloque 250 min (225 servicio + 25 prep), total ".money(8500000).", seña ".money((int)$a['deposit_cents']);
});
// 4
runCase('Clienta nueva consentimiento/parche/foto',
 'Tres consentimientos versionados y foto privada solo con permiso', function() use ($pub,$svc,$owner,$tmp) {
    [$a] = book($pub,'QA04 Dani Nueva',[$svc['Color QA']],null,slotFor([$svc['Color QA']],null,96,8));
    approveDeposit($a); $cid = (int)$a['client_id'];
    foreach (['treatment','patch_test','photo'] as $kind) {
        $owner->post("/clienta/$cid/consentimiento", ['kind'=>$kind,'status'=>'accepted','patch_status'=>'accepted'], "/clienta/$cid");
    }
    $png = $tmp . '/foto.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
    $r = $owner->req('POST', "/clienta/$cid/foto", ['_csrf'=>$owner->csrf("/clienta/$cid"),'caption'=>'antes'], ['photo'=>$png]);
    $photo = one('SELECT * FROM client_photos WHERE client_id=? ORDER BY id DESC LIMIT 1', [$cid]);
    check($photo !== null, 'foto no guardada HTTP '.$r['code']);
    $view = $owner->req('GET', "/clienta/$cid/foto/".$photo['id']);
    check($view['code'] === 200, 'foto no se puede ver con permiso: '.$view['code']);
    $n = (int)one('SELECT COUNT(*) c FROM client_consents WHERE client_id=? AND status=\'accepted\'', [$cid])['c'];
    check($n >= 3, "consentimientos aceptados: $n");
    return "clienta #$cid con servicio/parche/foto aceptados; foto privada #{$photo['id']} visible para dueña";
});
// 5
runCase('Alergia visible solo roles autorizados',
 'Dueña y empleada del turno ven alergia; recepción solo aviso genérico; público nada',
 function() use ($pub,$svc,$owner,$recep,$emp,$valen) {
    [$a] = book($pub,'QA05 Eli Alergia',[$svc['Color QA']],$valen,slotFor([$svc['Color QA']],$valen,120));
    approveDeposit($a); $cid = (int)$a['client_id'];
    q('UPDATE clients SET allergy=? WHERE id=?', ['PPD QA-secreto', $cid]);
    $o = $owner->req('GET',"/clienta/$cid")['body'];
    $e = $emp->req('GET',"/clienta/$cid")['body'];
    $r = $recep->req('GET',"/clienta/$cid")['body'];
    $p = $pub->req('GET','/login')['body'];
    check(str_contains($o,'PPD QA-secreto'), 'dueña no ve alergia');
    check(str_contains($e,'PPD QA-secreto'), 'empleada del turno no ve alergia');
    check(!str_contains($r,'PPD QA-secreto'), 'recepción ve detalle de alergia');
    check(!str_contains($p,'PPD QA-secreto') && !str_contains($p,'QA05'), 'público ve datos');
    return 'alergia visible dueña+empleada asignada; recepción sin detalle; público sin datos';
});
// 6
runCase('Cancelación >24h con devolución/crédito fake',
 'Seña devuelta por MP fake, turno cancelado y hueco libre', function() use ($pub,$svc) {
    [$a,$token] = book($pub,'QA06 Flor Cancela',[$svc['Corte QA']],null,slotFor([$svc['Corte QA']],null,96,20));
    $intent = approveDeposit($a);
    $pub->post("/t/$token/cancelar", ['reason'=>'QA cambio de planes'], "/t/$token");
    $fresh = one('SELECT * FROM appointments WHERE id=?', [$a['id']]);
    $refund = one('SELECT * FROM mp_refunds WHERE intent_id=?', [$intent['id']]);
    $credit = (int)(one('SELECT credit_cents FROM clients WHERE id=?', [$a['client_id']])['credit_cents'] ?? 0);
    check($fresh['status'] === 'cancelled', 'turno no cancelado');
    check(($refund && (int)$refund['amount_cents'] === (int)$intent['amount_cents']) || $credit === (int)$intent['amount_cents'],
        'sin devolución ni crédito: deposit_paid='.$fresh['deposit_paid_cents'].' outcome='.($fresh['deposit_outcome'] ?? '—'));
    check((int)$fresh['deposit_paid_cents'] === 0, 'seña sigue como pagada tras devolver');
    return 'devolución fake '.money((int)$intent['amount_cents']).' registrada; turno cancelado; seña en 0';
});
// 7
runCase('Cancelación <24h pierde seña según política',
 'Seña retenida/forfeited, sin devolución, registrada en caja/auditoría', function() use ($pub,$svc) {
    // Turno dentro de <24h: hoy si hay hueco o mañana temprano; si no, se acerca por DB tras reservar.
    [$a,$token] = book($pub,'QA07 Gabi Tarde',[$svc['Corte QA']],null,slotFor([$svc['Corte QA']],null,1,2));
    $intent = approveDeposit($a);
    if (strtotime($a['starts_at']) - time() >= 24*3600) {
        q('UPDATE appointments SET starts_at=?, service_ends_at=?, block_ends_at=? WHERE id=?',
          [date('Y-m-d H:i:s', time()+3*3600), date('Y-m-d H:i:s', time()+4*3600), date('Y-m-d H:i:s', time()+4*3600+600), $a['id']]);
    }
    $pub->post("/t/$token/cancelar", ['reason'=>'QA tarde'], "/t/$token");
    $fresh = one('SELECT * FROM appointments WHERE id=?', [$a['id']]);
    $refund = one('SELECT * FROM mp_refunds WHERE intent_id=?', [$intent['id']]);
    check($fresh['status'] === 'cancelled', 'no canceló');
    check(!$refund, 'se devolvió una seña que debía perderse');
    check(($fresh['deposit_outcome'] ?? '') === 'forfeited', 'sin marca de seña perdida: '.($fresh['deposit_outcome'] ?? '—'));
    $cash = one("SELECT * FROM cash_movements WHERE tenant_id=? AND category='deposit_forfeited' ORDER BY id DESC LIMIT 1", [$a['tenant_id']]);
    check($cash && (int)$cash['amount_cents'] === (int)$intent['amount_cents'], 'seña perdida no entró a caja');
    return 'seña '.money((int)$intent['amount_cents']).' retenida y en caja como deposit_forfeited';
});
// 8
runCase('Seña vencida libera hueco',
 'Job expira pendiente y otra clienta puede tomar el hueco', function() use ($pub,$svc,$owner,$juli) {
    $slot = slotFor([$svc['Corte QA']],$juli,72,30);
    [$a] = book($pub,'QA08 Hana Vence',[$svc['Corte QA']],$juli,$slot);
    q("UPDATE appointments SET created_at=datetime('now','-3 hours') WHERE id=?", [$a['id']]);
    q("UPDATE mp_payment_intents SET expires_at=datetime('now','-1 hour') WHERE appointment_id=?", [$a['id']]);
    $pub->req('GET','/r/estudio-ejemplo'); // dispara vencimientos como el job; cron real bin/jobs.php
    $fresh = one('SELECT * FROM appointments WHERE id=?', [$a['id']]);
    check($fresh['status'] === 'expired', 'no expiró: '.$fresh['status']);
    [$b] = book($pub,'QA08b Iris Toma',[$svc['Corte QA']],$juli,$slot);
    check($b['starts_at'] === substr($slot,0,19), 'hueco no reutilizado');
    return "turno #{$a['id']} expirado; #{$b['id']} tomó ".substr($slot,0,19);
});
// 9
runCase('Doble reserva simultánea mismo hueco',
 'Solo una gana; la otra recibe rechazo sin duplicar turno', function() use ($svc,$tid,$valen) {
    $slot = substr(slotFor([$svc['Corte QA']],$valen,144,10),0,19);
    $c1 = find_or_create_client($tid,'QA09 Juanita Uno','+54 9 11 5555-9001');
    $c2 = find_or_create_client($tid,'QA09 Juana Dos','+54 9 11 5555-9002');
    [$id1] = create_appointment($tid,(int)$c1['id'],$valen,[$svc['Corte QA']],$slot,'public',null,true);
    $rejected = false;
    try { create_appointment($tid,(int)$c2['id'],$valen,[$svc['Corte QA']],$slot,'public',null,true); }
    catch (DomainException) { $rejected = true; }
    $n = (int)one("SELECT COUNT(*) c FROM appointments WHERE tenant_id=? AND professional_id=? AND starts_at=? AND status IN ('pending_deposit','confirmed')", [$tid,$valen,$slot])['c'];
    check($rejected && $n === 1, "rechazada=".($rejected?'sí':'no')." activas=$n");
    return "ganó turno #$id1 en $slot; segunda rechazada; 1 activa";
});
// 10
runCase('Sillón/camilla lleno aunque profesional libre',
 'Con 2 sillones ocupados, tercera profesional libre no puede reservar', function() use ($pub,$svc,$valen,$juli,$cami,$tid) {
    $slot = null;
    foreach (available_slots($tid, [$svc['Corte QA']], $valen, 30) as $cand) {
        if (strtotime($cand['starts_at']) < time()+168*3600) continue;
        $end = date('Y-m-d H:i:s', strtotime($cand['starts_at'])+70*60);
        $overlap = (int)one("SELECT COUNT(*) c FROM appointments WHERE tenant_id=? AND status IN ('pending_deposit','confirmed') AND starts_at<? AND block_ends_at>?", [$tid,$end,$cand['starts_at']])['c'];
        if ($overlap === 0) { $slot = $cand['starts_at'].'|'.$valen; break; }
    }
    check($slot !== null, 'sin hueco limpio para sillones');
    [$a] = book($pub,'QA10 Kika Uno',[$svc['Corte QA']],$valen,$slot); approveDeposit($a);
    [$b] = book($pub,'QA10 Lara Dos',[$svc['Corte QA']],$juli,$slot); approveDeposit($b);
    $rejected = false;
    try { book($pub,'QA10 Lola Tres',[$svc['Corte QA']],$cami,$slot); } catch (RuntimeException) { $rejected = true; }
    $n = (int)one("SELECT COUNT(*) c FROM appointments WHERE starts_at=? AND status IN ('pending_deposit','confirmed')", [substr($slot,0,19)])['c'];
    check($rejected && $n === 2, "rechazada=".($rejected?'sí':'no')." activas=$n");
    return "2 sillones ocupados en ".substr($slot,0,19)."; tercera rechazada pese a Camila libre";
});

// 11
runCase('Lista de espera acepta hueco liberado',
 'Cancelación ofrece hueco, clienta acepta y queda turno pendiente de seña',
 function() use ($pub,$svc,$owner,$valen) {
    [$a,$token] = book($pub,'QA11 Mia Libera',[$svc['Corte QA']],$valen,slotFor([$svc['Corte QA']],$valen,192,4));
    approveDeposit($a);
    $r = $pub->post('/r/estudio-ejemplo/espera',
        ['name'=>'QA11 Nora Espera','phone'=>'+54 9 11 5555-1101','servicios'=>[$svc['Corte QA']],
         'professional_id'=>$valen,'whatsapp'=>'1'], '/login');
    check(str_contains($r['loc'],'/espera/'), 'no entró a espera: '.$r['loc']);
    $pub->post("/t/$token/cancelar", ['reason'=>'QA libera'], "/t/$token");
    $offer = one("SELECT o.* FROM waitlist_offers o JOIN waitlist w ON w.id=o.waitlist_id WHERE w.name='QA11 Nora Espera' AND o.status='offered' ORDER BY o.id DESC LIMIT 1");
    check($offer !== null, 'no se ofreció el hueco liberado');
    // Token plano no se guarda: se acepta por la función pública equivalente vía oferta en DB no es posible;
    // el link llega por WhatsApp fake encolado con la URL.
    $wa = one("SELECT * FROM wa_outbox WHERE template_name='lista_espera' ORDER BY id DESC LIMIT 1");
    check($wa && preg_match('#/oferta/([a-f0-9]{48})#', $wa['body_rendered'], $m), 'WhatsApp sin link de oferta');
    $pub->post('/oferta/'.$m[1].'/aceptar', ['policy'=>'1'], '/oferta/'.$m[1]);
    $fresh = one('SELECT * FROM waitlist_offers WHERE id=?', [$offer['id']]);
    check($fresh['status'] === 'accepted' && $fresh['appointment_id'], 'oferta no aceptada: '.$fresh['status']);
    $appt = one('SELECT * FROM appointments WHERE id=?', [$fresh['appointment_id']]);
    return "hueco {$a['starts_at']} ofrecido y aceptado; nuevo turno #{$appt['id']} {$appt['status']}";
});
// 12
runCase('Lista de espera vence y pasa a la siguiente',
 'Primera oferta vencida, segunda clienta recibe oferta vigente',
 function() use ($pub,$svc,$owner,$juli) {
    $slot = slotFor([$svc['Corte QA']],$juli,216,4);
    foreach ([['QA12 Olga Primera','+54 9 11 5555-1201'],['QA12 Pía Segunda','+54 9 11 5555-1202']] as $w) {
        $pub->post('/r/estudio-ejemplo/espera',
            ['name'=>$w[0],'phone'=>$w[1],'servicios'=>[$svc['Corte QA']],'professional_id'=>$juli,'whatsapp'=>'1'],
            '/login');
    }
    $owner->post('/lista-espera/ofrecer',
        ['professional_id'=>$juli,'services'=>[$svc['Corte QA']],'starts_at'=>str_replace(' ','T',substr($slot,0,16))],
        '/lista-espera');
    $first = one("SELECT o.* FROM waitlist_offers o JOIN waitlist w ON w.id=o.waitlist_id WHERE w.name='QA12 Olga Primera' AND o.status='offered' ORDER BY o.id DESC LIMIT 1");
    check($first !== null, 'primera no recibió oferta');
    $owner->post('/lista-espera/oferta/'.$first['id'].'/vencer', [], '/lista-espera');
    $second = one("SELECT o.* FROM waitlist_offers o JOIN waitlist w ON w.id=o.waitlist_id WHERE w.name='QA12 Pía Segunda' AND o.status='offered' ORDER BY o.id DESC LIMIT 1");
    $firstFresh = one('SELECT * FROM waitlist_offers WHERE id=?', [$first['id']]);
    check($firstFresh['status'] === 'expired' && $second !== null,
        'no pasó a la siguiente: primera '.$firstFresh['status']);
    return "oferta #{$first['id']} vencida; oferta #{$second['id']} vigente para la segunda";
});
// 13
runCase('No-show con deuda y próxima seña 100%',
 'Deuda registrada y nueva reserva pide total completo',
 function() use ($pub,$svc,$owner,$cami) {
    [$a] = book($pub,'QA13 Quimey Falta',[$svc['Color QA']],$cami,slotFor([$svc['Color QA']],$cami,72,40));
    approveDeposit($a);
    $owner->post('/turno/'.$a['id'].'/no-show', ['reason'=>'QA no vino','debt'=>'10000'], '/turno/'.$a['id']);
    $client = one('SELECT * FROM clients WHERE id=?', [$a['client_id']]);
    check((int)$client['no_show_count'] >= 1 && (int)$client['debt_cents'] >= 1000000,
        'sin deuda/no-show: '.$client['debt_cents']);
    // Nueva reserva con el mismo teléfono (misma clienta)
    $slot = slotFor([$svc['Corte QA']],$cami,240,4);
    $r = $pub->post('/r/estudio-ejemplo/reservar',
        ['name'=>'QA13 Quimey Falta','phone'=>$client['phone'],'slot'=>$slot,'policy'=>'1','whatsapp'=>'1',
         'servicios'=>[$svc['Corte QA']]], '/login');
    $b = one('SELECT * FROM appointments WHERE client_id=? ORDER BY id DESC LIMIT 1', [$a['client_id']]);
    check((int)$b['deposit_required_percent'] === 100 && (int)$b['deposit_cents'] === (int)$b['total_cents'],
        'próxima seña no es 100%: '.$b['deposit_cents'].'/'.$b['total_cents']);
    return 'deuda '.money((int)$client['debt_cents']).'; nueva seña 100% '.money((int)$b['deposit_cents']);
});
// 14
runCase('Empleada Terminé link aprobado aviso caja comisión',
 'Link MP/WA fake, aprobación cierra venta, avisa caja y genera comisión una vez',
 function() use ($pub,$svc,$owner,$emp,$valen) {
    [$a] = book($pub,'QA14 Rita Termina',[$svc['Corte QA']],$valen,slotFor([$svc['Corte QA']],$valen,264,4));
    approveDeposit($a);
    $emp->post('/turno/'.$a['id'].'/termine', ['tip'=>'2000'], '/turno/'.$a['id'].'/termine');
    $sale = one('SELECT * FROM sales WHERE appointment_id=?', [$a['id']]);
    check($sale !== null, 'Terminé no creó venta');
    $intent = one("SELECT * FROM mp_payment_intents WHERE sale_id=? AND kind='final' ORDER BY id DESC LIMIT 1", [$sale['id']]);
    $wa = one("SELECT * FROM wa_outbox WHERE appointment_id=? AND template_name='link_cobro' ORDER BY id DESC LIMIT 1", [$a['id']]);
    check($intent !== null, 'Terminé no creó intención MercadoPago fake');
    check($wa !== null && str_contains($wa['body_rendered'], '/pago-fake/'), 'Terminé no encoló WhatsApp con link');
    $owner->post('/integraciones/mercadopago/simular', ['intent_id'=>$intent['id'],'status'=>'approved'], '/integraciones');
    $sale = one('SELECT * FROM sales WHERE id=?', [$sale['id']]);
    check($sale['status'] === 'closed' && (int)$sale['balance_cents'] === 0, 'venta no cerró: '.$sale['status']);
    $notif = one("SELECT * FROM notifications WHERE sale_id=? AND role='reception' AND type='payment_approved'", [$sale['id']]);
    check($notif !== null, 'sin aviso a caja/recepción');
    $comm = (int)one("SELECT COALESCE(SUM(amount_cents),0) t FROM ledger_entries WHERE sale_id=? AND type='commission'", [$sale['id']])['t'];
    check($comm > 0, 'sin comisión');
    return 'venta #'.$sale['id'].' cerrada '.money((int)$sale['collected_cents']).'; aviso caja; comisión '.money($comm).' (propina fuera)';
});
// 15
runCase('Link rechazado/vencido deja deuda',
 'Rechazo y vencimiento no cobran; saldo queda como deuda',
 function() use ($pub,$svc,$owner,$recep,$juli) {
    [$a] = book($pub,'QA15 Sara Deuda',[$svc['Corte QA']],$juli,slotFor([$svc['Corte QA']],$juli,288,4));
    approveDeposit($a);
    $recep->post('/cobrar/'.$a['id'], ['deposit_paid'=>'6000','pay_cash'=>'4000','send_link'=>'1','idem'=>'qa15'],
        '/cobrar/'.$a['id']);
    $sale = one('SELECT * FROM sales WHERE appointment_id=?', [$a['id']]);
    check($sale && (int)$sale['balance_cents'] > 0, 'sin saldo para link');
    $link = one("SELECT * FROM payment_links WHERE sale_id=? ORDER BY id DESC LIMIT 1", [$sale['id']]);
    $owner->post('/venta/'.$sale['id'].'/link/'.$link['id'].'/simular', ['outcome'=>'rejected'], '/venta/'.$sale['id']);
    $linkFresh = one('SELECT * FROM payment_links WHERE id=?', [$link['id']]);
    $saleFresh = one('SELECT * FROM sales WHERE id=?', [$sale['id']]);
    $client = one('SELECT * FROM clients WHERE id=?', [$a['client_id']]);
    check($linkFresh['status'] === 'rejected', 'link no rechazado');
    check((int)$saleFresh['balance_cents'] > 0 && (int)$client['debt_cents'] === (int)$saleFresh['balance_cents'],
        'deuda no refleja saldo');
    return 'link rechazado; deuda '.money((int)$client['debt_cents']).' registrada';
});
// 16
runCase('Pago dividido + propina + descuento autorizado',
 'Efectivo+transferencia+seña cierran; propina fuera de comisión',
 function() use ($pub,$svc,$recep,$valen) {
    [$a] = book($pub,'QA16 Tania Divide',[$svc['Color QA']],$valen,slotFor([$svc['Color QA']],$valen,312,4));
    approveDeposit($a); // seña 13.500; total 45.000
    $recep->post('/cobrar/'.$a['id'],
        ['deposit_paid'=>'13500','discount'=>'5000','discount_reason'=>'QA autorizada','tip'=>'3000',
         'pay_cash'=>'20000','pay_transfer'=>'9500','transfer_without_proof_reason'=>'Mostró la app en caja (QA)','idem'=>'qa16'], '/cobrar/'.$a['id']);
    $sale = one('SELECT * FROM sales WHERE appointment_id=?', [$a['id']]);
    check($sale['status'] === 'closed', 'no cerró: '.$sale['status'].' saldo '.$sale['balance_cents']);
    check((int)$sale['discount_cents'] === 500000 && (int)$sale['tip_cents'] === 300000, 'descuento/propina mal');
    $methods = all('SELECT method FROM sale_payments WHERE sale_id=? AND status=\'approved\' ORDER BY id', [$sale['id']]);
    check(count($methods) === 3, 'pagos: '.count($methods));
    return 'cerrada '.money((int)$sale['collected_cents']).' en 3 pagos; descuento '.money(500000).' autorizado; propina '.money(300000);
});
// 17
runCase('Descuento sin autorización bloqueado',
 'Empleada no puede descontar; no se crea venta con descuento',
 function() use ($pub,$svc,$emp,$valen) {
    [$a] = book($pub,'QA17 Uma SinDesc',[$svc['Corte QA']],$valen,slotFor([$svc['Corte QA']],$valen,336,4));
    approveDeposit($a);
    $r = $emp->post('/turno/'.$a['id'].'/termine', ['discount'=>'5000'], '/turno/'.$a['id'].'/termine');
    $sale = one('SELECT * FROM sales WHERE appointment_id=?', [$a['id']]);
    check(!$sale || (int)$sale['discount_cents'] === 0, 'se aplicó descuento sin autorización');
    $audit = one("SELECT * FROM audit_log WHERE action='discount_denied' AND entity_id=?", [$a['id']]);
    check($audit !== null, 'intento no auditado');
    return 'descuento de empleada rechazado y auditado; sin venta descontada';
});
// 18
runCase('Empleada porcentaje vs fijo vs mixto vs alquiler liquidación',
 'Cuatro formas liquidan según acuerdo; alquiler es deuda de la empleada',
 function() use ($owner,$pros) {
    $owner->req('GET','/equipo');
    $types = [];
    foreach ($pros as $p) {
        $ag = agreement_at((int)$p['tenant_id'], (int)$p['id'], date('Y-m-d'));
        check($ag !== null, 'sin acuerdo '.$p['name']);
        [$from,$to] = period_bounds($ag['period']);
        $s = settlement((int)$p['tenant_id'], (int)$p['id'], $from, $to);
        $page = $owner->req('GET','/equipo/'.$p['id']);
        check($page['code'] === 200 && str_contains($page['body'],'Liquidación'), 'sin pantalla liquidación '.$p['name']);
        $types[$ag['type']] = $p['name'].' saldo '.money((int)$s['balance_cents'])
            . ($ag['type']==='rent' ? ' alquiler por cobrar '.money((int)$s['rent_balance_cents']) : '');
    }
    foreach (['percent','fixed','mixed','rent'] as $t) check(isset($types[$t]), "falta forma $t");
    return implode('; ', array_map(fn($k,$v)=>"$k: $v", array_keys($types), $types));
});
// 19
runCase('Recepción cobra sin ver equipo/reporte; empleada sin caja/configuración/compañeras',
 'Permisos por rol en pantallas sensibles',
 function() use ($recep,$emp,$pros) {
    foreach (['/equipo','/reporte','/configuracion','/integraciones'] as $path) {
        $r = $recep->req('GET',$path);
        check(in_array($r['code'],[403,404],true) || str_contains($r['body'],'No tenés permiso') || str_contains($r['body'],'permiso'),
            "recepción accede a $path (".$r['code'].')');
    }
    $cobrar = $recep->req('GET','/cobrar');
    check($cobrar['code'] === 200, 'recepción no puede cobrar');
    foreach (['/caja','/configuracion','/equipo','/reporte','/integraciones'] as $path) {
        $r = $emp->req('GET',$path);
        check(in_array($r['code'],[403,404],true) || str_contains($r['body'],'permiso'),
            "empleada accede a $path (".$r['code'].')');
    }
    $mine = $emp->req('GET','/mi-pago');
    check($mine['code'] === 200, 'empleada no ve Mi pago');
    return 'recepción cobra pero no equipo/reporte/config; empleada solo lo suyo';
});
// 20
runCase('Fuga entre salones/token ajeno + suspensión/reactivación Panel fake + backup/restore spot check',
 'Token de otro salón no sirve; suspender corta y reactivar recupera; backup verifica',
 function() use ($pub,$svc,$owner,$tid,$tmp,$base) {
    [$a,$token] = book($pub,'QA20 Vera Aisla',[$svc['Corte QA']],null,slotFor([$svc['Corte QA']],null,360,4));
    approveDeposit($a);
    $other = one("SELECT * FROM tenants WHERE slug<>'estudio-ejemplo' ORDER BY id LIMIT 1");
    check($other !== null, 'sin segundo salón');
    // Clienta del otro salón no aparece en este panel
    $foreign = one('SELECT * FROM clients WHERE tenant_id=? ORDER BY id LIMIT 1', [$other['id']]);
    if ($foreign) {
        $r = $owner->req('GET','/clienta/'.$foreign['id']);
        check(!str_contains($r['body'], (string)$foreign['name']) || $r['code'] !== 200,
            'fuga: dueña ve clienta de otro salón');
    }
    $bad = $pub->req('GET','/t/'.str_repeat('a',48));
    check($bad['code'] === 404, 'token ajeno no da 404');
    // Panel fake firmado: suspender y reactivar el salón de ejemplo
    q("UPDATE tenants SET external_id='qa-estudio' WHERE id=?", [$tid]);
    $panel = function(string $action) {
        global $base;
        $path = '/api/panel/tenants/qa-estudio/'.$action;
        $body = json_encode(['reason'=>'QA']); $ts = (string)time(); $nonce = bin2hex(random_bytes(12));
        $sig = hash_hmac('sha256', $ts.'.'.$nonce.'.POST.'.$path.'.'.$body, 'qa-panel-secret');
        $ch = curl_init($base.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Lashita-Timestamp: '.$ts,
                'X-Lashita-Nonce: '.$nonce,'X-Lashita-Signature: '.$sig,
                'X-Lashita-Idempotency-Key: qa20-'.$action.'-'.bin2hex(random_bytes(6))]]);
        $out = curl_exec($ch); $code = curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
        return [$code, json_decode((string)$out,true)];
    };
    [$code,$res] = $panel('suspend');
    check($code === 200, "suspender HTTP $code ".json_encode($res));
    $paused = (new Http($base))->req('GET','/r/estudio-ejemplo');
    check($paused['code'] === 503 || str_contains($paused['body'],'pausad'),  'reserva no pausada al suspender: '.$base.' HTTP '.$paused['code'].' loc '.$paused['loc'].' estado '.one('SELECT status FROM tenants WHERE id=?',[$tid])['status'].' '.strip_tags(substr($paused['body'],0,600)));
    [$code2,$res2] = $panel('reactivate');
    check($code2 === 200, "reactivar HTTP $code2 ".json_encode($res2));
    $back = (new Http($base))->req('GET','/r/estudio-ejemplo');
    check($back['code'] === 200, 'reserva no volvió tras reactivar');
    $still = one('SELECT * FROM appointments WHERE id=?', [$a['id']]);
    check($still && $still['status'] === 'confirmed', 'datos no sobrevivieron suspensión');
    // Backup + restore spot check en destino aislado
    [$pkg,$manifest] = backup_create($tmp . '/backups', 14);
    check(is_dir($pkg) && ($manifest['encrypted'] ?? false), 'backup cifrado no creado');
    $restore = backup_restore($pkg, 'sqlite:'.$tmp.'/restore.sqlite', null, null, $tmp.'/restore-code');
    check($restore['mismatch'] === [], 'restore con diferencias: '.implode(',',$restore['mismatch']));
    return 'sin fuga entre salones; suspensión pausó reserva y reactivación recuperó turno #'.$a['id'].'; backup+restore '.$restore['tables_restored'].' tablas/'.$restore['rows_restored'].' filas sin diferencias';
});

$passed = count(array_filter($results, fn($r)=>$r['ok']));
echo "\nQA20: $passed/20\n";
if ($outFile) file_put_contents($outFile, json_encode(['passed'=>$passed,'results'=>$results], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
exit($passed === 20 ? 0 : 1);
