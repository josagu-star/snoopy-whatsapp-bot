#!/usr/bin/env php
<?php
/**
 * Servidor MCP de Snoopy (stdio).
 *
 *   php mcp-server/server.php
 *
 * Solo escribe JSON-RPC en stdout. Si un servidor web llega a ejecutar
 * este archivo, responde 404 y no lee la entrada: por HTTP no se pueden
 * disparar envíos de WhatsApp.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(404);
    }
    exit;
}

ini_set('display_errors', '0');
ini_set('html_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/protocolo.php';

mcpBucleStdio();
