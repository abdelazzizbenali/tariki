<?php
declare(strict_types=1);

// Public HTTP entry point; the implementation is outside the web root.
// Local checkouts use the repository root; Docker sets TARIQI_APP_ROOT.
$appRoot = getenv('TARIQI_APP_ROOT') ?: dirname(__DIR__);
require $appRoot . '/src/api/management.php';
