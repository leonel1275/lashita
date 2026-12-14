<?php
declare(strict_types=1);
// Seed idempotente rebanada 5 (fake). No conecta cuentas ni envía mensajes.
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/care.php';
require $root . '/src/integrations.php';
require $root . '/src/mp_gateway.php';
require $root . '/src/seed_slice5.php';
migrate();
seed_slice5();
echo "Seed rebanada 5 aplicado (fake, sin cuentas reales).\n";
