<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/erp_mysqli.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/auth.php';

ErpSecurity::startSession();
