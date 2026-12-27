<?php
declare(strict_types=1);

// Public HTTP entry point; the implementation is outside the web root.
require dirname(__DIR__, 2) . '/src/api/management.php';
