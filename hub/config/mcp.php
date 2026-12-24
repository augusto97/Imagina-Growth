<?php

/*
 * Servidor MCP con OAuth (0.34.0, A14; docs/api-publica.md §11). Las demás claves vienen del paquete laravel/mcp.
 * `redirect_domains`: a dónde puede volver un cliente que se registra solo (registro dinámico de clientes); por
 * defecto, Claude (claude.ai y claude.com), ChatGPT (chatgpt.com y, para presentarlo en su directorio, platform.openai.com;
 * 0.90.0) y los clientes locales (Claude Code, Claude Desktop).
 * `openai_challenge`: el texto con el que ChatGPT comprueba que el dominio es nuestro (docs/guia-directorios.md); sale en
 * /.well-known/openai-apps-challenge y vacío no existe.
 */
return [
    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('IGR_MCP_REDIRECT_DOMAINS', 'https://claude.ai,https://claude.com,https://chatgpt.com,https://platform.openai.com,http://localhost,http://127.0.0.1'))))),

    'openai_challenge' => (string) env('IGR_MCP_OPENAI_CHALLENGE', ''),

    'custom_schemes' => [],

    'authorization_server' => null,
];
