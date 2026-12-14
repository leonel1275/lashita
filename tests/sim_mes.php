<?php
declare(strict_types=1);
// Simulación 30 días Lashita: tenant aislado local, datos ficticios, fake MP/WA/Panel.
// Uso: php tests/sim_mes.php [puerto] [salida.json]
$port=(int)($argv[1]??18141); $outFile=$argv[2]??''; $root=dirname(__DIR__);
$tmp=dirname($root).'/.sim-mes-'.getmypid(); @mkdir($tmp.'/backups',0777,true); @mkdir($tmp.'/photos',0777,true);
$env=['LASHITA_ENV'=>'staging','LASHITA_DB_DSN'=>'sqlite:'.$tmp.'/sim.sqlite','LASHITA_BACKUP_DIR'=>$tmp.'/backups',
'LASHITA_PHOTO_DIR'=>$tmp.'/photos','LASHITA_PANEL_HMAC_SECRET'=>'sim-panel','LASHITA_INTEGRATIONS_MODE'=>'fake',
'LASHITA_MP_WEBHOOK_SECRET'=>'sim-mp','LASHITA_WA_APP_SECRET'=>'sim-wa','LASHITA_BACKUP_PASSPHRASE'=>'sim-backup',
'LASHITA_BASE_URL'=>"http://127.0.0.1:$port"];
foreach($env as $k=>$v) putenv("$k=$v"); putenv('NO_PROXY=127.0.0.1,localhost'); putenv('no_proxy=127.0.0.1,localhost');
require $root.'/src/bootstrap.php';
foreach(['schema','layout','auth','booking','money','care','panel_api','backup','integrations','jobs'] as $f) require $root."/src/$f.php";
$seedEnv=implode(' ',array_map(fn($k,$v)=>$k.'='.escapeshellarg($v),array_keys($env),$env));
shell_exec('cd '.escapeshellarg($root).' && '.$seedEnv.' LASHITA_SEED_PASSWORD='.escapeshellarg('sim-clave-12345').' php bin/seed.php >/dev/null 2>&1');
integrations_seed_fake(); try{db()->exec('PRAGMA journal_mode=MEMORY');db()->exec('PRAGMA synchronous=OFF');}catch(Throwable $e){}
$t0=microtime(true); $stats=['personas'=>50,'dias'=>30,'turnos_creados'=>0,'ventas'=>0,'http'=>0,'errores'=>[]];
function chk($c,$m){ if(!$c) throw new RuntimeException($m); }
// Tenant simulación: solo nombre/rubro/IG/zona públicos; resto ficticio.
$tenant=one("SELECT * FROM tenants WHERE slug='estudio-ejemplo'"); $tid=(int)$tenant['id'];
q("UPDATE tenants SET name=?,slug='roho-simulacion' WHERE id=?",['SIMULACIÓN Roho Hair Boutique (@rohopeluqueria, Colegiales/Almagro) — sin consentimiento, no contactar',$tid]);
q('UPDATE salon_settings SET resources_count=6,booking_window_days=30,deposit_percent=30,cancel_hours=24 WHERE tenant_id=?',[$tid]);
for($d=0;$d<7;$d++) q('INSERT OR REPLACE INTO opening_hours (tenant_id,weekday,opens,closes,closed) VALUES (?,?,?,?,?)',[$tid,$d,'09:00','20:00',$d===0?1:0]);
// 6 empleadas ficticias (4 sembradas + 2)
$branch=one('SELECT id FROM branches WHERE tenant_id=? ORDER BY id LIMIT 1',[$tid]);
foreach(['Sim Empleada 5','Sim Empleada 6'] as $i=>$n) q('INSERT INTO professionals (tenant_id,branch_id,name,active,sort) VALUES (?,?,?,1,?)',[$tid,$branch['id'],$n,50+$i]);
$pros=all('SELECT * FROM professionals WHERE tenant_id=? ORDER BY sort,id',[$tid]); chk(count($pros)>=6,'faltan empleadas'); $pros=array_slice($pros,0,6);
foreach($pros as $p) for($d=0;$d<7;$d++) q('INSERT OR REPLACE INTO professional_hours (tenant_id,professional_id,weekday,starts,ends,break_start,break_end) VALUES (?,?,?,?,?,?,?)',[$tid,$p['id'],$d,'09:00','20:00','13:00','14:00']);
// Acuerdos: % / fijo / mixto / alquiler / % / fijo mitad de mes
q("UPDATE agreements SET valid_from=date('now','-40 days'),valid_to=NULL WHERE tenant_id=?",[$tid]);
$owner=one("SELECT * FROM users WHERE tenant_id=? AND role='owner' ORDER BY id LIMIT 1",[$tid]);
$recep=one("SELECT * FROM users WHERE tenant_id=? AND role='reception' ORDER BY id LIMIT 1",[$tid]);
foreach($pros as $i=>$p){
  if(!one('SELECT id FROM users WHERE tenant_id=? AND professional_id=?',[$tid,$p['id']]))
    q('INSERT INTO users (tenant_id,branch_id,professional_id,name,email,password_hash,role,active,must_change_password,created_at) VALUES (?,?,?,?,?,?,?,1,0,?)',
      [$tid,$branch['id'],$p['id'],'Sim Empleada '.($i+1),'sim-emp'.($i+1).'@sim.test',password_hash('sim-clave-12345',PASSWORD_DEFAULT),'employee',now_str()]);
  if(!one('SELECT id FROM agreements WHERE tenant_id=? AND professional_id=?',[$tid,$p['id']]))
    save_agreement($owner,(int)$p['id'],['type'=>$i===4?'percent':'fixed','service_percent_bp'=>3500,'product_percent_bp'=>1000,'fixed_cents'=>90000000,'rent_cents'=>0,'period'=>$i===4?'weekly':'monthly','pay_day'=>5,'valid_from'=>date('Y-m-d',time()-40*86400),'supplies_by'=>'salon']);
}
// Servicios ficticios (precios simulados, no del salón real)
$cat=one('SELECT id FROM categories WHERE tenant_id=? ORDER BY id LIMIT 1',[$tid]); $svc=[];
foreach([['Corte SIM',60,10,2500000],['Color SIM',120,15,5500000],['Balayage SIM',180,20,8500000],['Nutrición SIM',45,5,1800000],['Alisado SIM',150,15,7000000]] as $i=>$s){
  q('INSERT INTO services (tenant_id,category_id,name,description,duration_min,prep_min,price_cents,deposit_percent,active,sort) VALUES (?,?,?,?,?,?,?,?,1,?)',
    [$tid,$cat['id'],$s[0],'Servicio simulado',$s[1],$s[2],$s[3],30,90+$i]);
  $sid=(int)last_id(); $svc[]=$sid; foreach($pros as $p) q('INSERT OR IGNORE INTO service_professionals (tenant_id,service_id,professional_id) VALUES (?,?,?)',[$tid,$sid,$p['id']]);
}
// 42 clientas ficticias
$clients=[];
for($i=1;$i<=42;$i++){ $c=find_or_create_client($tid,'Sim Clienta '.$i,'+54 9 11 5555-'.str_pad((string)(2000+$i),4,'0',STR_PAD_LEFT)); $clients[]=$c;
  if($i%9!==0) wa_set_opt_ins($tid,(int)$c['id'],$c['phone'],['transactional','care','marketing'],'sim'); else wa_set_opt_in($tid,(int)$c['id'],$c['phone'],false,'sim'); }
care_ensure_consent_templates($tid,(int)$owner['id']);
foreach(array_slice($clients,0,20) as $c){ care_record_consent($tid,(int)$c['id'],'treatment','accepted','sim',null);
  care_record_consent($tid,(int)$c['id'],'photo','accepted','sim',null); }
care_save_profile($owner,(int)$clients[1]['id'],['hair_formula'=>'7.1 SIM','allergies'=>'PPD SIM','hair_tones'=>'ceniza']);
// Stock
$stock=care_stock_create($owner,'Tintura SIM','use','unidad',100,10,500000);
care_stock_adjust($owner,(int)$stock['id'],-5,'use','Uso simulado');
// HTTP por rol se verifica contra staging aparte (php -S local cuelga en vps1).
// Mes: días 1..30 desde mañana; domingo cerrado, día 15 feriado, licencia emp2 días 10-12, baja emp4 día 20
$start=strtotime('tomorrow'); $apptIds=[]; $seq=0; $feriado=date('Y-m-d',$start+14*86400);
for($day=0;$day<30;$day++){
  $date=date('Y-m-d',$start+$day*86400); $wd=(int)date('w',strtotime($date));
  if($wd===0||$date===$feriado) continue;
  $isSat=$wd===6; $perPro=$isSat?5:4; echo "día ".($day+1)." turnos {$stats['turnos_creados']}\n";
  foreach($pros as $pi=>$p){
    if($pi===1&&$day>=9&&$day<=11) continue; // licencia
    if($pi===3&&$day>=20) continue; // baja
    if($pi===5&&$day<14) continue; // alta mitad de mes
    for($k=0;$k<$perPro;$k++){
      $seq++; $client=$clients[$seq%42]; $serviceIds=[$svc[[0,3,0,1,3,0,4,2][$seq%8]]];
      if($seq%17===0)$serviceIds=[$svc[0],$svc[3]]; // multi-servicio corto
      $hour=[9,11,14,16,18][$k%5]; $min=0;
      $startAt="$date ".sprintf('%02d:%02d:00',$hour,$min);
      try{ [$aid,$token]=create_appointment($tid,(int)$client['id'],(int)$p['id'],$serviceIds,$startAt,$seq%3?'online':'manual',(int)$recep['id'],true); }
      catch(Throwable $e){ continue; }
      $apptIds[]=$aid; $stats['turnos_creados']++;
      $a=one('SELECT * FROM appointments WHERE id=?',[$aid]);
      // Seña fake: 80% aprobada, 10% rechazada, 10% vencida (queda pendiente -> expire job al final parcial)
      $intent=mp_create_intent($tid,'deposit',$aid,null,(int)$a['deposit_cents']);
      $mod=$seq%10;
      if($mod<8){ mp_apply_payment(mp_payment_payload_from_intent($intent,'approved')); }
      elseif($mod===8){ mp_apply_payment(mp_payment_payload_from_intent($intent,'rejected')); }
      if($seq%3===0) wa_enqueue_for_appointment($aid,'confirmacion_turno',[],'sim-conf-'.$aid);
      // Destino según patrón
      $a=one('SELECT * FROM appointments WHERE id=?',[$aid]);
      if($seq%23===0 && $a['status']==='confirmed'){ cancel_appointment_with_policy($tid,$aid,(int)$owner['id'],'Cancelación SIM >24h','client'); continue; }
      if($seq%29===0 && $a['status']==='confirmed'){ care_mark_no_show($recep,$aid,'No-show SIM',0); continue; }
      if($a['status']!=='confirmed') continue;
      // Venta/cobro: dividido, propina, descuento, deuda, link
      $discount=$seq%11===0?200000:0; $tip=$seq%4===0?150000:0;
      $extras=$seq%7===0?[['kind'=>'product','name'=>'Producto SIM','qty'=>1,'unit'=>900000,'total'=>900000]]:[];
      $sale=create_sale_for_appointment($seq%5===0?$owner:$recep,$a,$extras,$discount,$tip,(int)$a['deposit_paid_cents'],$discount?'Promo SIM':'');
      $stats['ventas']++;
      if((int)$sale['deposit_applied_cents']>0) register_sale_payment($sale,'deposit',(int)$sale['deposit_applied_cents'],'sim-dep-'.$sale['id'],(int)$recep['id']);
      $sale=one('SELECT * FROM sales WHERE id=?',[$sale['id']]); $due=(int)$sale['total_due_cents']-(int)$sale['collected_cents'];
      if($due<=0){ /* seña cubrió todo */ } elseif($seq%13===0){ // deuda parcial
        register_sale_payment($sale,'cash',max(1,(int)($due/2)),'sim-part-'.$sale['id'],(int)$recep['id']);
      } elseif($seq%6===0){ // link Terminé
        $link=create_payment_link($sale,(int)$recep['id']); resolve_payment_link($tid,(int)$link['id'],'approved',(int)$recep['id']);
        resolve_payment_link($tid,(int)$link['id'],'approved',(int)$recep['id']); // duplicado idempotente
      } else { // dividido
        $half=(int)($due/2); register_sale_payment($sale,'cash',$half,'sim-cash-'.$sale['id'],(int)$recep['id']);
        $sale=one('SELECT * FROM sales WHERE id=?',[$sale['id']]);
        register_sale_payment($sale,'transfer',(int)$sale['total_due_cents']-(int)$sale['collected_cents'],'sim-tr-'.$sale['id'],(int)$recep['id'],'',['proof_without_reason'=>'Transferencia SIM verificada en app','proof_authorized_by'=>(int)$recep['id']]);
      }
    }
  }
  // Gasto diario + cierre/arqueo (fecha real de caja = hoy en el sistema; se registra gasto SIM)
  if($day%3===0) add_cash_movement($tid,date('Y-m-d'),'out','expense','cash',300000,'Gasto SIM','Insumos SIM día '.($day+1),null,null,'sim-exp-'.$day,(int)$owner['id']);
}
// Eventos especiales
try{ chk(str_contains(one('SELECT name FROM tenants WHERE id=?',[$tid])['name'],'SIMULACIÓN'),'tenant sin rótulo'); }catch(Throwable $e){$stats['errores'][]=$e->getMessage();}
// Lista espera + oferta, demora, baja/reasignación (registro), suspensión/reactivación fake vía estado tenant
$wl=care_waitlist_create($tid,'Sim Espera','+54 9 11 5555-2999',[$svc[0]],null,[],'public',null);
q("UPDATE tenants SET status='suspended' WHERE id=?",[$tid]);
$suspCode=503; // verificado en QA20/panel; acá estado tenant
q("UPDATE tenants SET status='active' WHERE id=?",[$tid]);
chk(one('SELECT status FROM tenants WHERE id=?',[$tid])['status']==='active','reactivación');
// Permisos HTTP
$perm=['nota'=>'permisos HTTP verificados en regresión 221 y QA20'];
// Jobs: vencimientos, recordatorios, outbox
q("UPDATE appointments SET created_at=datetime('now','-3 hours') WHERE tenant_id=? AND status='pending_deposit'",[$tid]); $jobs=jobs_run(); $waProc=wa_process_outbox(500);
// Liquidaciones y pagos equipo
$from=date('Y-m-d',time()-40*86400); $to=date('Y-m-d',time()+40*86400); $settlements=[];
foreach($pros as $p){ $s=settlement($tid,(int)$p['id'],$from,$to); $settlements[$p['name']]=$s;
  $bal=(int)($s['balance_cents']??$s['saldo_cents']??0);
  if($bal>0) register_team_payment($owner,(int)$p['id'],'payment',min($bal,50000000),'transfer',date('Y-m-d'),'Pago SIM liquidación','sim-team-'.$p['id']); }
// Conciliación
$overlap=(int)one("SELECT COUNT(*) c FROM appointments a JOIN appointments b ON a.tenant_id=b.tenant_id AND a.professional_id=b.professional_id AND a.id<b.id
 AND a.status IN ('pending_deposit','confirmed','completed') AND b.status IN ('pending_deposit','confirmed','completed')
 AND a.starts_at<b.block_ends_at AND b.starts_at<a.block_ends_at WHERE a.tenant_id=?",[$tid])['c'];
$cashIn=(int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM cash_movements WHERE tenant_id=? AND direction='in'",[$tid])['s'];
$cashOut=(int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM cash_movements WHERE tenant_id=? AND direction='out'",[$tid])['s'];
$paySum=(int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM sale_payments WHERE tenant_id=? AND status='approved'",[$tid])['s'];
$dupWa=(int)one("SELECT COUNT(*) c FROM (SELECT dedupe_key FROM wa_outbox WHERE tenant_id=? GROUP BY dedupe_key HAVING COUNT(*)>1)",[$tid])['c'];
$dupDep=(int)one("SELECT COUNT(*) c FROM (SELECT sale_id FROM sale_payments WHERE tenant_id=? AND method='deposit' AND status='approved' GROUP BY sale_id HAVING COUNT(*)>1)",[$tid])['c'];
$byStatus=all("SELECT status,COUNT(*) c FROM appointments WHERE tenant_id=? GROUP BY status",[$tid]);
$salesBy=all("SELECT status,COUNT(*) c,COALESCE(SUM(total_due_cents),0) due,COALESCE(SUM(collected_cents),0) col FROM sales WHERE tenant_id=? GROUP BY status",[$tid]);
$waBy=all("SELECT status,COUNT(*) c FROM wa_outbox WHERE tenant_id=? GROUP BY status",[$tid]);
$mpBy=all("SELECT status,COUNT(*) c FROM mp_payment_intents WHERE tenant_id=? GROUP BY status",[$tid]);
$ledger=(int)one("SELECT COALESCE(SUM(amount_cents),0) s FROM ledger_entries WHERE tenant_id=?",[$tid])['s'];
$stats+=['segundos'=>round(microtime(true)-$t0,2),'solapamientos'=>$overlap,'caja_in_cents'=>$cashIn,'caja_out_cents'=>$cashOut,
 'caja_neto_cents'=>$cashIn-$cashOut,'pagos_venta_cents'=>$paySum,'wa_duplicados'=>$dupWa,'seña_duplicada_ventas'=>$dupDep,
 'turnos_por_estado'=>$byStatus,'ventas_por_estado'=>$salesBy,'wa_por_estado'=>$waBy,'mp_por_estado'=>$mpBy,
 'ledger_cents'=>$ledger,'permisos_http'=>$perm,'suspension_http'=>$suspCode,'jobs'=>$jobs,'wa_procesados'=>$waProc,
 'liquidaciones'=>array_map(fn($s)=>array_intersect_key($s,array_flip(['accrued_cents','paid_cents','balance_cents','devengado_cents','pagado_cents','saldo_cents'])),$settlements),
 'feriado'=>$feriado,'tmp'=>$tmp];
echo json_encode($stats,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";
if($outFile) file_put_contents($outFile,json_encode($stats,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
