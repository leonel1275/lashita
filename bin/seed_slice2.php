<?php
declare(strict_types=1);
// Seed idempotente rebanada 2. No toca contraseñas existentes.
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
require $root . '/src/booking.php';
require $root . '/src/auth.php';
require $root . '/src/money.php';
require $root . '/src/seed_slice2.php';
seed_slice2();
echo "Seed rebanada 2 aplicado.\n";
