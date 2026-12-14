# Integración Panel Gestor ↔ Lashita

Contrato probado en staging (`https://staging.lash.hostintiva.com`).
**No está conectado al Panel Gestor en producción** (`clientes.hostintiva.com`):
eso requiere aprobación de Leonel, secreto compartido cargado en ambos
servidores y alta del servicio en el panel. No se encontró copia local del
Panel Gestor en el workspace, así que no hay parche de panel: queda el
adaptador `LashitaPanelClient.php` listo para copiar.

## Autenticación

Cada pedido lleva:

- `X-Lashita-Timestamp`: epoch, ventana ±5 minutos.
- `X-Lashita-Nonce`: aleatorio de un uso (repetirlo → `409 replay`).
- `X-Lashita-Signature`: `hash_hmac('sha256', "$ts.$nonce.$METHOD.$path.$body", secreto)`.
- Mutaciones: `X-Lashita-Idempotency-Key` estable por operación comercial
  (ej. `alta-cliente-123`, `suspension-factura-456`). Reintentar con la misma
  clave y el mismo cuerpo devuelve la respuesta guardada con
  `idempotent_replay: true`; misma clave con otro cuerpo → `409`.

El secreto vive en la config de cada servidor fuera del docroot:
Lashita lo lee de `LASHITA_PANEL_HMAC_SECRET` o `panel_hmac_secret` en su
`config.php`. Sin secreto configurado, la API responde `503 panel_not_configured`.

## Endpoints

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/api/panel/health` | ok, entorno, versión, salones por estado, último backup/jobs |
| POST | `/api/panel/tenants` | Alta de salón + dueña inicial (clave temporal solo en la 1ª respuesta) |
| GET | `/api/panel/tenants/{external_id}` | Estado comercial + uso agregado (sin clientas ni fichas) |
| POST | `/api/panel/tenants/{external_id}/suspend` | Suspende: bloquea login/reserva/cobros, conserva datos |
| POST | `/api/panel/tenants/{external_id}/reactivate` | Reactiva completo |
| POST | `/api/panel/tenants/{external_id}/archive` | Archiva: dueña en solo lectura + exportación |
| POST | `/api/panel/tenants/{external_id}/plan` | Cambia el plan comercial |

Alta (payload):

```json
{
  "external_id": "cliente-123",
  "slug": "estudio-ana",
  "name": "Estudio Ana",
  "plan": "belleza-mensual",
  "owner": {"name": "Ana", "email": "ana@ejemplo.com"}
}
```

Respuesta `201`: `tenant` (external_id, slug, name, plan, status, booking_url),
`owner.email`, `owner.must_change_password` y, **solo la primera vez**,
`owner_temp_password` para entregar a la dueña por canal seguro. La respuesta
guardada para reintentos idempotentes nunca contiene la clave.

Errores: `401 bad_signature|stale_timestamp|bad_nonce`, `409 replay|
idempotency_conflict|tenant_exists|slug_taken|owner_email_taken`,
`404 tenant_not_found`, `422 bad_payload|bad_slug|missing_idempotency_key`,
`503 panel_not_configured`. Siempre `{ok:false, error, message}`.

## Privacidad

La API nunca devuelve clientas, fichas, alergias, fotos, notas ni ventas
detalladas: solo estado, plan y conteos agregados. Toda operación queda en
`audit_log` del salón.

## Uso desde el panel

```php
require 'LashitaPanelClient.php';
$lashita = new LashitaPanelClient('https://lash.hostintiva.com', $secretoDeConfig);
[$code, $res] = $lashita->createTenant('alta-cliente-123', 'cliente-123',
    'estudio-ana', 'Estudio Ana', 'belleza-mensual', 'Ana', 'ana@ejemplo.com');
[$code, $res] = $lashita->suspend('suspension-factura-456', 'cliente-123', 'Falta de pago');
[$code, $res] = $lashita->reactivate('reactivacion-pago-789', 'cliente-123');
```

## Para conectar el Panel Gestor real (con aprobación)

1. Generar secreto HMAC y cargarlo fuera del docroot en ambos servidores.
2. Copiar `LashitaPanelClient.php` al panel y dar de alta el servicio Lashita
   con su URL de producción.
3. Mapear cliente/servicio del panel → `external_id` estable y slug.
4. Enganchar alta, suspensión por falta de pago y reactivación al pagar,
   con claves de idempotencia derivadas de la factura/operación.
5. Probar primero contra staging con un salón de prueba, después producción.
