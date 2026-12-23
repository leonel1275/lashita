# Hostintiva Belleza (Lashita) — backend

SaaS central multi-tenant para lashistas/peluquerías. PHP 8.3 + MySQL/MariaDB,
frontend liviano server-rendered, identidad de la maqueta aprobada (Gate 1,
2026-12-13). Producto y permisos: `../PRODUCTO.md`, `../PERMISOS-POR-ROL.md`.

## Rebanada 1 (staging)

- Tenants/salones aislados, sucursal, usuarias por rol (dueña, recepción,
  empleada), sesiones en DB revocables, CSRF, claves con hash y cambio
  obligatorio de clave temporal, baja que corta sesiones al instante, auditoría.
- Permisos enforced en servidor por rol + tenant + propiedad en cada ruta.
- Configuración del salón: apertura/cierre por día, ventana de reserva
  (3/7/14/30, defecto 7), seña/cancelación, camillas/sillones.
- Categorías/servicios CRUD de la dueña con duración + preparación, precio,
  seña, foto segura y profesionales que lo hacen.
- Profesionales con horarios, descansos y bloqueos; agenda individual.
- Agenda anti-solapamiento con transacción y bloqueo, capacidad de camillas,
  crear/mover/cancelar según rol.
- Reserva pública `/r/{slug}` sin cuenta: categorías/servicios, preferencia o
  primera disponible, multi-servicio, calendario en ventana visible, horario
  más cercano, política aceptada registrada, turno pendiente de seña simulada
  y link seguro `/t/{token}` para ver/cancelar solo ese turno.
- Clientas e historial según rol; empleada solo sus clientas de turno.
- Exportación de clientas solo dueña, registrada en auditoría.

## Rebanada 2 (staging, 2026-12-13)

- Cobrar desde Hoy/Agenda y pantalla Cobrar: extras/productos, seña aplicada
  una sola vez, descuento solo dueña/recepción con autorización registrada,
  propina separada fuera de comisión, pagos divididos efectivo/transferencia,
  saldo/deuda en ficha, anulación con motivo y reversas. Venta cerrada no se
  edita.
- Empleada “Terminé” desde Mi día: resumen, link simulado con estados
  esperando/aprobado/rechazado/vencido en staging, aviso a caja/dueña/empleada
  al aprobar, turno cerrado, caja y comisión una sola vez aunque la
  confirmación se repita (idempotencia por clave, lista para webhook real).
- Caja diaria: apertura, ingresos por método, gastos con categoría/motivo
  (dueña), egresos por pagos/adelantos, neto, cierre/arqueo con diferencia y
  motivo (dueña). Recepción opera caja del día sin gastos ni cierre.
- Equipo: acuerdos porcentaje/fijo/mixto/alquiler de camilla con vigencia,
  período/día de pago e insumos; prorrateo por días programados y ausencias;
  cambio a mitad de período en tramos; período cerrado con candado y ajustes.
- Devengado/pagado/saldo separados: comisión congelada al cobrar sobre lo
  efectivamente cobrado (seña incluida, descuento aplicado, propina fuera);
  la caja descuenta recién al pagar/adelantar. Liquidaciones, adelantos,
  bonos/descuentos, registrar pago, compromisos y cuánto tener listo.
- Mi pago de la empleada según su forma, solo lo suyo. Reporte simple
  semana/mes de la dueña con margen por empleada.
- Seed con 4 formas comparables: Valentina porcentaje, Julieta fijo desde
  mitad de mes, Camila mixto, Renata alquiler de camilla.

## Rebanada 3 (staging, 2026-12-13)

- Ficha lash completa + peluquería básica, historial por visita ligado a
  turno/servicio/profesional, notas internas solo dueña vs visibles, banner
  de alergia solo roles autorizados.
- Consentimiento digital versionado (tratamiento, prueba de parche, foto):
  snapshot de texto/versión, fecha/hora, IP/canal, aceptación/rechazo/
  revocación desde el link seguro de la clienta, empleada solo parche de su
  clienta, versiones nuevas sin tocar aceptaciones anteriores.
- Fotos privadas fuera del docroot (`storage/client-photos`), solo con
  permiso vigente y auditoría; sin permiso se bloquea.
- Privacidad: acceso sensible auditado, empleada solo sus clientas,
  recepción sin datos sensibles, anonimización dueña conservando ventas.
- Lista de espera con preferencias, orden justo, oferta automática simulada
  al liberarse hueco (cancelación/seña vencida 2 h), vencimiento 30 min,
  pase a la siguiente, aceptación crea turno pendiente de seña, hueco
  ofrecido bloquea profesional y camillas, links seguros de espera/oferta.
- No-show con motivo e historial, deuda y seña reforzada configurable
  (defecto 100%) sin revelar datos internos en público.
- Seguimiento 48 h, garantía y próximo turno sugerido como tareas simuladas
  al cerrar venta. Stock simple uso/venta con alerta y ajuste con motivo.
- Migración `003_ficha_consentimiento_espera.sql`, seed `bin/seed_slice3.php`.

## Rebanada 4 (staging, 2026-12-13): Panel Gestor + backup probado

- API interna firmada HMAC para Panel Gestor (`/api/panel/*`): health,
  alta de salón con dueña inicial, estado/uso agregado sin datos sensibles,
  suspender/reactivar/archivar y plan. Timestamp ±5 min, nonce anti-replay,
  idempotencia por operación, auditoría. Secreto solo en config del servidor
  (`LASHITA_PANEL_HMAC_SECRET`), nunca en el repo.
- Enforcement: suspendido bloquea login/reserva/cobros y corta sesiones,
  conserva datos; reactivado recupera todo; archivado deja a la dueña en
  solo lectura + exportación. Hostintiva no ve clientas ni fichas por API.
- Adaptador listo para el panel en `integrations/panel-gestor/`
  (`LashitaPanelClient.php` + contrato). **No conectado a producción**:
  falta aprobación, secreto en ambos servidores y alta en el panel.
- Backup (`bin/backup.php`): código + base + fotos privadas fuera del
  docroot, 0600, manifest con checksum SHA-256 y conteo/hash por tabla,
  cifrado AES-256-GCM con `LASHITA_BACKUP_PASSPHRASE`, retención 14,
  registro en `job_runs` y alerta simulada ante fallo. Sin secretos adentro.
- Restauración (`bin/restore.php`) solo a destino aislado: rechaza la base
  y la carpeta vivas, verifica checksums y compara conteos/hashes.
  Probada en staging contra MariaDB separada + instancia restaurada.
- Jobs (`bin/jobs.php`): señas vencidas, ofertas de espera y recordatorios
  24 h/2 h simulados, con lock anti-doble corrida y registro.
  Cron en staging: jobs cada 10 min, backup diario 03:15.
- Migración `004_panel_backup_jobs.sql`.

Pendiente: MercadoPago real del salón (seña/link/webhook), WhatsApp oficial,
conectar Panel Gestor real con aprobación, Gate 2 con Leonel.

## Correr local

```bash
php bin/migrate.php
LASHITA_SEED_PASSWORD=una-clave-de-test php bin/seed.php
php bin/seed_slice2.php  # idempotente, no toca claves
php bin/seed_slice3.php  # idempotente, ficha/espera/stock de ejemplo
php bin/seed_slice5.php  # idempotente, plantillas WA + conexiones fake
php -S 127.0.0.1:8790 -t public public/index.php
```

Sin `LASHITA_SEED_PASSWORD`, el seed genera claves temporales por usuaria, las
imprime una vez y obliga a cambiarlas al ingresar. Nunca commitear claves.

## Configuración

Variables de entorno o `config.php` fuera del docroot (ver `.gitignore`):

- `LASHITA_DB_DSN` — ej. `mysql:host=localhost;dbname=lashstg_lashita;charset=utf8mb4`
- `LASHITA_DB_USER`, `LASHITA_DB_PASS`
- `LASHITA_ENV` (o `APP_ENV` como fallback) — `staging` muestra la barra
  “datos de ejemplo” y habilita en `/login` los botones POST con CSRF
  “Entrar como dueña/recepción/empleada (staging)” sobre usuarias seed
  `@estudio-ejemplo.test`, sin pedir ni exponer claves. Fuera de staging esos
  botones no se renderizan y `POST /login/staging` responde 404. El login
  normal con correo/clave sigue disponible en todos los entornos.
- `LASHITA_CONFIG_FILE` — ruta alternativa al config.
- `LASHITA_PANEL_HMAC_SECRET` — secreto compartido con Panel Gestor.
- `LASHITA_BACKUP_DIR`, `LASHITA_BACKUP_KEEP`, `LASHITA_BACKUP_PASSPHRASE`.
- Integraciones (rebanada 5, fake en staging): `LASHITA_INTEGRATIONS_MODE`,
  `LASHITA_INTEGRATION_ENCRYPTION_KEY`, `LASHITA_MP_CLIENT_ID`,
  `LASHITA_MP_CLIENT_SECRET`, `LASHITA_MP_WEBHOOK_SECRET`,
  `LASHITA_MP_REDIRECT_URI`, `LASHITA_WA_PHONE_NUMBER_ID`, `LASHITA_WA_WABA_ID`,
  `LASHITA_WA_ACCESS_TOKEN`, `LASHITA_WA_APP_SECRET`, `LASHITA_WA_VERIFY_TOKEN`.
  Sin credenciales completas el sistema queda en fake: no cobra ni envía.
  Detalle y fuentes oficiales: `integrations/mercadopago/README.md` y
  `integrations/whatsapp/README.md`.

El docroot web es `public/`. Nada más del repo se sirve.

## Tests

```bash
php tests/run.php      # integración HTTP por roles, fugas y concurrencia
php tests/booking.php  # motor: ventana, preferencia, multi-servicio, camillas
php tests/money.php    # dinero exacto: seña, comisión, link idempotente,
                       # prorrateo, tramos, candado, alquiler, caja
php tests/care.php     # ficha, consentimiento versionado/revocado, foto,
                       # lista de espera, no-show, anonimización, stock
php tests/panel_backup.php # API Panel firmada, suspensión, backup/restore
php tests/integrations.php # MP+WhatsApp fake: firma, duplicados, monto
                           # adulterado, tenant, devolución, outbox, permisos
php tests/qa20_http.php    # 20 casos peluquería de punta a punta por HTTP
php tests/jobs_followups.php # jobs: seguimiento 48 h vs mantenimiento vs garantía
php tests/mp_gateway.php   # gateway MP sandbox: staging+Prueba, TEST- legado o APP_USR- de prueba con guarda /users/me
php tests/sim_mes_grande.php # mes grande: 30 empleadas, 1.500 clientas, conciliación
php tests/escala.php       # fricción de escala: agenda/equipo/mi pago/integraciones
php tests/mp_mcp.php       # servidor MCP MercadoPago en admin: cifrado, roles, fake 401/timeout
```

Todos usan SQLite temporal y no tocan datos reales.

## P2 simulación mes (2026-12-14)

- Crédito a favor con libro (`client_credits`): origen, vencimiento y remanente;
  visible para la clienta en su link seguro y para dueña/recepción en ficha/cobrar;
  aplicable a elección a la seña o al cobro, sin duplicar; anular devuelve el crédito.
- Transferencia: comprobante foto/PDF privado en `storage/transfer-proofs`
  (fuera del docroot) o sin comprobante con motivo/autorización; estados
  pendiente de verificar/verificado/sin comprobante distinguidos en caja.
- Liquidación mixta desglosada: fijo prorrateado + % servicios + % productos
  − adelantos/descuentos = devengado/pagado/saldo, con detalle venta por venta.
- Migración `007_p2_credito_comprobante_mixto.sql`; tests `tests/p2.php`.

## MercadoPago admin + insumos/caja visibles (2026-12-14)

- `/integraciones` (solo dueña): credenciales propias del salón — ambiente
  prueba/producción, Public Key, Access Token y secreto de webhook — con
  guardar/rotar/probar/desconectar, URL de webhook por salón para copiar
  (`/webhooks/mercadopago?salon=<slug>`), estado y última verificación, y
  guía paso a paso de MercadoPago Developers. OAuth Hostintiva queda como
  alternativa preparada/deshabilitada en staging.
- Access Token y secreto se guardan cifrados AES-256-GCM con clave en config
  del servidor fuera de DB/docroot; en pantalla solo últimos 4, campos
  password `autocomplete=off`, CSRF y confirmación con clave de dueña
  (salvo acceso rápido de staging). Auditoría de alta/rotación/prueba/
  revocación sin valores. Recepción/empleada 403; otro salón no ve ni usa
  credenciales ajenas. El backup lleva solo los valores cifrados, sin la
  clave de cifrado ni secretos en claro.
- En staging la prueba de conexión es simulada y rotulada (no llama a
  MercadoPago ni cobra; cargar solo credenciales de prueba). En producción
  la prueba valida el token contra la cuenta del salón sin cobrar. Ninguna
  cuenta real quedó conectada.
- Más (dueña) muestra **Caja y gastos** e **Insumos y stock** sin duplicar
  pantallas: gastos dentro de `/caja` (solo dueña; recepción opera caja del
  día sin gastos/cierre) e insumos en `/stock` (dueña/recepción; empleada 403).
- Migración `008_mercadopago_admin.sql`. Tests `tests/integrations.php` 68/68;
  regresión 238/238 + P2 23/23 + QA20 20/20.


## Fricción de escala (2026-12-14)

- Hoy/Agenda salón grande: filtros profesional/estado/servicio, buscador,
  agrupado por profesional con colapso, paginación 30, reasignación en lote
  con vista previa y confirmación revalidada.
- Equipo: filtros, orden por saldo, lote pago/adelanto con vista previa y
  export CSV solo dueña registrado. Mi pago: historial, arrastre y detalle
  paginado. Integraciones: pagos/WhatsApp paginados con buscador/filtro.
- Crédito nunca por solo teléfono: link seguro o confirmación en persona.
- Disponibilidad sin N+1 + índices (migración `009_friccion_escala.sql`).
- Ficha empleada solo turno próximo/reciente. WhatsApp granular:
  transaccional / cuidado / promociones.
- Tests `tests/escala.php` 29/29. Staging `0.7.0-escala`.

## Servidor MCP de Mercado Pago (2026-12-14)

- Sección en `/integraciones` (solo dueña): Public Key, Access Token, User ID
  y N° de aplicación; claves cifradas AES-256-GCM por tenant
  (`mp_mcp_connections`, migración `010_mp_mcp_admin.sql`), últimos 4 en pantalla.
- «Probar conexión MCP»: initialize + notifications/initialized + tools/list
  contra `https://mcp.mercadopago.com/mcp` (host fijo, sin redirects).
- Tests `tests/mp_mcp.php` 26/26. Staging `0.8.0-mcp-admin`.

## Catálogo por servicio + reseñas (staging, 2026-12-22)

- Cada servicio muestra en la reserva su catálogo de resultados publicados
  y reseñas aprobadas (promedio honesto, vacío si no hay).
- Al terminar el turno, empleada/dueña sube la foto del resultado (privada
  fuera del docroot). La clienta la aprueba o rechaza y deja su reseña
  desde su link seguro; sin su aprobación nunca se publica y la revocación
  despublica. La dueña modera en `/catalogo` con auditoría.
- Una foto y una reseña por turno, idempotente, aislamiento tenant+rol.
  WhatsApp solo outbox fake (plantilla `resena_foto`). Migración 012.

## Reserva simple en 3 pasos (staging, 2026-12-23)

- Paso 1 Servicio: chips de categoría, tarjeta tocable (foto, nombre,
  precio o a consultar, duración, estrellas si hay reseñas), multi-servicio
  con total fijo abajo. «Ver trabajos» solo si hay fotos o reseñas.
- Paso 2 Día y horario: profesional solo si hay más de una (primera
  disponible preseleccionada), horario más cercano destacado, resto en
  chips por día, ventana 7 días, lista de espera sin huecos.
- Paso 3 Tus datos: resumen corto con seña y cancelación una sola vez,
  política registrada, crédito desde link seguro y opt-ins WhatsApp
  (transaccional/cuidado/promociones) sin perder ninguno.
- Links viejos `?servicios[]=` caen en el paso 2. POST de reserva y
  lista de espera sin cambios de campos.
