# WhatsApp Cloud API — preparado, sin conectar (rebanada 5)

Estado: adaptador + fake local en staging. **No envía mensajes reales, no
hay número ni credenciales.** La pantalla de la dueña (`/integraciones`,
solo dueña) muestra “Sin conectar”, plantillas y el registro simulado con
teléfonos enmascarados. Recepción/empleada no ven credenciales ni
conversaciones ajenas.

## Fuente oficial

- WhatsApp Business Platform / Cloud API (Meta):
  https://developers.facebook.com/documentation/business-messaging/whatsapp

La página devolvió 403 al consultarla el 2026-12-13; los conceptos usados
(ventana de 24 h, plantillas aprobadas fuera de ventana, estados por
webhook, verificación con challenge y firma `X-Hub-Signature-256`
HMAC-SHA256 con app secret) deben reverificarse en la documentación de
Meta antes de conectar. No se inventaron endpoints en el código: el
gateway real se enchufa recién con la app y el número aprobados.

## Modelo elegido

- **Número central dedicado de Hostintiva** (decisión Leonel 2026-12-13),
  nunca el WhatsApp personal/de ventas. Cada mensaje se presenta con el
  nombre del salón (`{{1}}` de toda plantilla).
- Solo clientas con opt-in registrado (reserva pública, lista de espera o
  alta manual). Inbound `STOP`/`BAJA` marca opt-out y cancela la cola.
- Fuera de la ventana de 24 h desde el último mensaje de la clienta solo
  salen plantillas; texto libre dentro de ventana.
- Cupo mensual por salón; al alcanzarlo no sale y queda tarea manual.
- Fallo de WhatsApp nunca pierde turno ni cobro: outbox con reintentos y
  backoff, y tarea manual para resolver por otro canal.

## Qué ya funciona en fake

- Plantillas versionadas en español: confirmación, recordatorio 24 h/2 h,
  cancelación/reprogramación, lista de espera, link de cobro, seguimiento
  48 h y baja.
- Outbox `wa_outbox` con dedupe, estados
  `queued/sent/delivered/read/failed/cancelled`, reintentos con backoff
  (1 min, 5 min, 30 min) y tarea manual al agotar intentos.
- Webhook `/webhooks/whatsapp`: verificación GET con `hub.challenge`,
  firma `sha256=` HMAC, estados de entrega e inbound básico STOP/BAJA.
- Enganches: reserva pública (opt-in + link de seña), confirmación al
  aprobarse la seña, cancelación, oferta de lista de espera, link de cobro
  final, recordatorios y seguimiento 48 h desde jobs.

## Para conectar real falta

1. Número central dedicado, cuenta WhatsApp Business (WABA) y app de Meta
   verificada, con método de pago.
2. Plantillas aprobadas por Meta (las de acá son borrador `fake_approved`
   solo en staging) y precio/cupo por mensaje definido comercialmente.
3. Credenciales solo en config del servidor (`wa_phone_number_id`,
   `wa_waba_id`, `wa_access_token`, `wa_app_secret`, `wa_verify_token`) y
   gateway real de envío por Graph API.
4. Prueba con número de prueba + Gate 2/3 de Leonel antes de escribir a
   clientas reales.
