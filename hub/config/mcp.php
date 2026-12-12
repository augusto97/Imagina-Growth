<?php

/*
 * Servidor MCP con OAuth (0.34.0, A14; docs/api-publica.md §11). Las demás claves vienen del paquete laravel/mcp.
 * `redirect_domains`: a dónde puede volver un cliente que se registra solo (registro dinámico de clientes); por
 * defecto, Claude (claude.ai y claude.com) y los clientes locales (Claude Code, Claude Desktop).
 */
return [
    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('IGR_MCP_REDIRECT_DOMAINS', 'https://claude.ai,https://claude.com,http://localhost,http://127.0.0.1'))))),

    'custom_schemes' => [],

    'authorization_server' => null,
];
