# MercadoPago — preparado, sin conectar (rebanada 5)

Estado: adaptador + fake local en staging. **No cobra, no hay cuenta ni
credenciales reales.** La pantalla de la dueña (`/integraciones`, solo
dueña) muestra “Sin conectar” y el botón deshabilitado con explicación.

## Fuentes oficiales (consultadas 2026-12-13)

- Checkout Pro, flujo general, preferencias, URLs de retorno y
  notificaciones:
  https://www.mercadopago.com.ar/developers/es/docs/checkout-pro/overview.md
- Preferencias: `POST https://api.mercadopago.com/checkout/preferences`,
  `external_reference`, `metadata`, `notification_url`; consultar el pago en
  `GET /v1/payments/{id}` con el token del vendedor:
  https://www.mercadopago.com.ar/developers/es/docs/checkout-bricks/wallet-brick/advanced-features/preferences
- Webhooks, eventos `payment` y clave secreta de firma:
  https://www.mercadopago.com.br/developers/es/docs/adobe-commerce/resources/notifications/webhooks
  https://www.mercadopago.com.ar/developers/es/news/2024/01/11/Webhooks-Notifications-Simulator-and-Secret-Signature

Reverificar contra la documentación vigente antes de conectar producción;
MercadoPago cambia guías y requisitos.

## Modelo elegido

- **OAuth / marketplace por salón**: la dueña autoriza su cuenta
  MercadoPago; la plata de señas y cobros entra a la cuenta del salón.
  Hostintiva solo cobra la mensualidad por Panel Gestor.
- Nunca se pide contraseña ni token por chat. Tokens OAuth cifrados en
  reposo (AES-256-GCM) con clave en config del servidor fuera de DB y
  docroot (`integration_encryption_key`); revocación borra tokens y deja
  estado `disconnected` sin tocar datos del salón.
- Estados de conexión: `disconnected`, `pending`, `connected`, `error`.

## Qué ya funciona en fake

- Intenciones de seña y cobro final (`mp_payment_intents`) con
  `external_reference` = tenant/tipo/turno/venta, vencimiento, back URLs,
  `notification_url`, metadata e idempotencia.
- Payload de preferencia con la forma oficial; el gateway fake devuelve
  `init_point` local `/pago-fake/{token}` que aclara que no cobra.
- Webhook `/webhooks/mercadopago` con validación de firma
  `x-signature` (`ts`, `v1` = HMAC-SHA256 del manifest
  `id:{data.id};request-id:{x-request-id};ts:{ts};`), deduplicación por
  evento, validación de tenant/importe/moneda contra la intención.
- Estados `approved/pending/rejected/expired/refunded/charged_back`;
  aprobado de seña confirma el turno una sola vez; aprobado final registra
  caja/comisión una sola vez (duplicado no duplica). Devolución/contracargo
  revierte caja/comisión o baja la seña. Importe adulterado o tenant
  equivocado no se aplica y deja tarea manual.
- Conciliación (`mp_reconcile`) y reintentos de webhook por registro de
  eventos con intentos/estado.

## Para conectar real falta

1. Cuenta MercadoPago del salón piloto y decisión comercial de seña.
2. Aplicación de Hostintiva en MercadoPago (client id/secret, redirect URI
   OAuth, webhook con clave secreta) guardada solo en config del servidor.
3. Gateway real: crear preferencia y consultar `GET /v1/payments/{id}` con
   el token OAuth del salón (el webhook avisa; el estado manda la API, no
   el redirect del navegador), refresh/rotación de tokens.
4. Prueba sandbox completa + Gate 2/3 de Leonel antes de cobrar de verdad.
