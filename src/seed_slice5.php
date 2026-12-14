<?php
declare(strict_types=1);
// Seed idempotente rebanada 5: plantillas WhatsApp, conexiones desconectadas
// y consentimiento de ejemplo solo en staging/test. Sin credenciales reales.
function seed_slice5(): void
{
    integrations_seed_fake();
}
