<?php

use Illuminate\Testing\TestResponse;

/*
 * Ayudas para conectar Claude con OAuth en las pruebas (0.34.0, A14): llaves en memoria, registro del cliente,
 * autorización con PKCE y canje del código.
 */
if (! function_exists('mcpOAuthKeys')) {
    /** Un par de llaves RSA por proceso, en la configuración (sin escribir archivos). */
    function mcpOAuthKeys(): void
    {
        static $pair = null;
        if ($pair === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);
            $pair = [(string) $private, (string) openssl_pkey_get_details($key)['key']];
        }
        config(['passport.private_key' => $pair[0], 'passport.public_key' => $pair[1]]);
    }

    define('MCP_REDIRECT', 'https://claude.ai/api/mcp/auth_callback');
    define('MCP_VERIFIER', 'verificador-de-prueba-con-mas-de-cuarenta-y-tres-caracteres-0123456789');

    function mcpRegister(mixed $test, string $redirect = MCP_REDIRECT): string
    {
        return (string) $test->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]])->assertSuccessful()->json('client_id');
    }

    function mcpAuthorizeUrl(string $clientId, string $redirect = MCP_REDIRECT): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'scope' => 'mcp:use', 'state' => 'st1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', MCP_VERIFIER, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array<string, string> */
    function mcpSpa(): array
    {
        return ['Referer' => 'http://localhost/', 'Accept' => 'application/json'];
    }

    /** Autoriza y aprueba como la persona conectada en el negocio dado; devuelve la URL de vuelta a Claude. */
    function mcpApprove(mixed $test, string $clientId, string $workspaceId): string
    {
        $test->get(mcpAuthorizeUrl($clientId))->assertRedirect('/conectar-mcp');
        $authToken = (string) $test->getJson('/api/mcp/oauth/request', mcpSpa())->assertOk()->json('auth_token');

        return (string) $test->postJson("/api/w/{$workspaceId}/mcp/oauth/approve", ['auth_token' => $authToken], mcpSpa())->assertOk()->json('redirect_url');
    }

    function mcpCode(string $redirectUrl): string
    {
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);

        return (string) ($query['code'] ?? '');
    }

    function mcpExchange(mixed $test, string $clientId, string $code): TestResponse
    {
        return $test->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => MCP_REDIRECT,
            'code_verifier' => MCP_VERIFIER, 'code' => $code,
        ], ['Accept' => 'application/json']);
    }

    /** @return array<string, mixed> */
    function mcpInit(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude', 'version' => '1']]];
    }

    /** @return array<string, mixed> */
    function mcpCall(string $tool): array
    {
        return ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) []]];
    }
}
