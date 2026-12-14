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

Próxima rebanada (pantallas honestas, no simuladas): caja/cobrar con link,
equipo con acuerdos y liquidaciones, MercadoPago del salón, WhatsApp oficial,
Panel Gestor, backup/restore probado.

## Correr local

```bash
php bin/migrate.php
LASHITA_SEED_PASSWORD=una-clave-de-test php bin/seed.php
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

El docroot web es `public/`. Nada más del repo se sirve.

## Tests

```bash
php tests/run.php      # integración HTTP por roles, fugas y concurrencia
php tests/booking.php  # motor: ventana, preferencia, multi-servicio, camillas
```

Ambos usan SQLite temporal y no tocan datos reales.
