<?php
require_once __DIR__ . '/backend/bootstrap.php';
ErpAuth::logout();

header("Location: login.php?logged_out=1");
exit;
