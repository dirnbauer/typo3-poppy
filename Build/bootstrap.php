<?php
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) { $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php'; }
require $autoload;
