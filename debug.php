<?php
require __DIR__ . '/config.php';
header('Content-Type: text/plain; charset=utf-8');
echo "config.php md5: " . md5_file(__DIR__ . '/config.php') . "\n";
echo "leerEnv existe: " . (function_exists('leerEnv') ? 'sí' : 'NO') . "\n";
echo "opcache: " . (function_exists('opcache_get_status') && @opcache_get_status(false) ? 'activo' : 'no') . "\n";
$env = function_exists('leerEnv') ? leerEnv() : [];
echo "VERIFY_TOKEN en .env (largo): " . strlen($env['VERIFY_TOKEN'] ?? '') . "\n";
$sys = getenv('VERIFY_TOKEN');
echo "VERIFY_TOKEN del sistema: " . ($sys === false ? 'no definida' : 'definida, largo ' . strlen($sys)) . "\n";
$v = config()['verify_token'];
echo "config() VERIFY_TOKEN largo: " . strlen($v) . "\n";
echo "Coincide con ejemplo_verify_token: " . ($v === 'ejemplo_verify_token' ? 'sí' : 'NO') . "\n";
