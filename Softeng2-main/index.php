<?php
$scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$applicationRoot = rtrim(dirname($scriptPath), '/');

header('Location: ' . $applicationRoot . '/src/portals/admin/login.php');
exit;
