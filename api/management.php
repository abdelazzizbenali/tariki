<?php
declare(strict_types=1);

// Public HTTP entry point; the implementation is outside the web root.
// Use TARIQI_APP_ROOT when the implementation is outside this checkout.
$appRoot = getenv('TARIQI_APP_ROOT') ?: dirname(__DIR__);
require $appRoot . '/src/api/management.php';
