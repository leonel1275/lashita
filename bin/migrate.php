<?php
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require $root . '/src/schema.php';
migrate();
echo "Migraciones aplicadas.\n";
