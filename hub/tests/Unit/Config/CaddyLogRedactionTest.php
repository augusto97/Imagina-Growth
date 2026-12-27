<?php

/*
 * El registro de Caddy nunca guarda tokens ni la consulta (CLAUDE.md §3.9, docs/despliegue.md §7): la expresión de
 * `request>uri` del Caddyfile se prueba aquí con las rutas públicas que llevan un token en el camino (0.42.0).
 * PCRE y el regexp de Go dan lo mismo con esta expresión (sin lookarounds ni referencias atrás).
 */

function caddyUriFilter(): array
{
    $caddyfile = dirname(base_path()).'/infra/caddy/Caddyfile';
    if (! is_file($caddyfile)) {
        test()->markTestSkipped('Sin el monorepo (infra/caddy/Caddyfile).');
    }
    preg_match('/request>uri regexp "((?:[^"\\\\]|\\\\.)*)" "([^"]*)"/', (string) file_get_contents($caddyfile), $m);
    expect($m)->not->toBe([]);

    // En el Caddyfile las comillas y las barras van escapadas como en una cadena de Caddy.
    return ['#'.str_replace(['\\"', '\\\\', '#'], ['"', '\\', '\\#'], $m[1]).'#', $m[2]];
}

it('borra los tokens de las rutas públicas y la consulta del registro', function (string $uri, string $logged) {
    [$pattern, $replacement] = caddyUriFilter();

    expect(preg_replace($pattern, $replacement, $uri))->toBe($logged);
})->with([
    'baja' => ['/u/eyJhbGciOi.abc', '/u/***'],
    'preferencias' => ['/preferencias/tok123?x=1', '/preferencias/***?***'],
    'reseña' => ['/r/abc_def.0123456789abcdef0123456789abcdef/gracias', '/r/***'],
    'nps' => ['/r/nps/abc.0123456789abcdef0123456789abcdef', '/r/nps/***'],
    'enlace rastreado' => ['/c/AbCd1234', '/c/***'],
    'restablecer' => ['/restablecer/t0k3n?email=ana%40ejemplo.com', '/restablecer/***?***'],
    'invitación de la API' => ['/api/invitations/inv-token/accept', '/api/invitations/***'],
    'cita' => ['/p/pk_live_abc/cita/tok.abc/calendario.ics', '/p/pk_live_abc/cita/***'],
    'acción de la cita' => ['/p/pk_live_abc/cita/tok.abc/cancelar', '/p/pk_live_abc/cita/***'],
    // 0.79.0: el enlace personal de la agenda es una credencial.
    'enlace personal de la agenda' => ['/p/pk_live_abc/reservar/mi/AbCd1234AbCd1234AbCd1234AbCd1234AbCd1234/valoracion?dia=2026-12-01', '/p/pk_live_abc/reservar/mi/***?***'],
    'página de reservas' => ['/p/pk_live_abc/reservar/mi-valoracion', '/p/pk_live_abc/reservar/mi-valoracion'],
    'confirmar el correo' => ['/p/pk_live_abc/confirmar/abc.0123456789abcdef0123456789abcdef', '/p/pk_live_abc/confirmar/***'],
    'caso' => ['/p/pk_live_abc/caso/01MB0000000000000000000000abcdef0123456789abcdef0123456789abcdef01', '/p/pk_live_abc/caso/***'],
    'archivo de un caso' => ['/p/pk_live_abc/caso/01MB0000000000000000000000abcdef0123456789abcdef0123456789abcdef01/archivo/cfi_01MB?ver=1', '/p/pk_live_abc/caso/***?***'],
    'resultado de la cotización' => ['/p/pk_live_abc/cotizar/qc_01ABC/r/qt_01XYZ/firma123', '/p/pk_live_abc/cotizar/qc_01ABC/r/***'],
    // 0.92.0: la cotización con renglones; con su dirección se ve y se acepta.
    'cotización del cliente' => ['/p/pk_live_abc/cotizacion/01MB0000000000000000000000abcdef0123/pdf?v=2', '/p/pk_live_abc/cotizacion/***?***'],
    // 0.94.0: con el enlace se ve la campaña y se aprueba.
    'aprobar una campaña' => ['/p/pk_live_abc/aprobar/01MB0000000000000000000000abcdef0123456789abcdef0123456789abcdef?hecho=si', '/p/pk_live_abc/aprobar/***?***'],
    'el correo de una campaña por aprobar' => ['/p/pk_live_abc/aprobar/01MB0000000000000000000000abcdef0123456789abcdef0123456789abcdef/correo/aqi_01MB/A', '/p/pk_live_abc/aprobar/***'],
    // 0.95.0: los pasos para poner el código en una web; quien tiene el enlace los ve sin cuenta.
    'pasos para quien maneja la web' => ['/p/pk_live_abc/instalar/0123456789abcdef0123456789abcdef0123456789abcdef?visto=1&web=wix', '/p/pk_live_abc/instalar/***?***'],
    'archivo de la bandeja' => ['/m/tokenfirmado/foto-de-ana.jpg', '/m/***'],
    'portal de creadores' => ['/creadores/tok.firma', '/creadores/***'],
    'webhook de un flujo' => ['/webhooks/flows/whk_secreto', '/webhooks/flows/***'],
    'formularios de Google' => ['/webhooks/google/lead-forms/glf_secreto', '/webhooks/google/lead-forms/***'],
    // 0.67.0: los avisos de SMS llevan el token en el camino.
    'avisos de Infobip' => ['/webhooks/infobip/acc_01ABC/tok_secreto', '/webhooks/infobip/***'],
    'avisos de BulkGate' => ['/webhooks/bulkgate/acc_01ABC/tok_secreto?status=1', '/webhooks/bulkgate/***?***'],
    // 0.96.0: la clave de la otra puerta del correo.
    'correos que entran' => ['/webhooks/mail/AbC123AbC123', '/webhooks/mail/***'],
    // 0.74.0: la página para pagar una factura de la plataforma.
    'pagar una factura' => ['/pagar/inv_01ABC/firma123/mercadopago?volver=x', '/pagar/***?***'],
    'solo la consulta' => ['/api/w/ws_1/contacts?q=ana%40ejemplo.com', '/api/w/ws_1/contacts?***'],
    'sin nada que borrar' => ['/api/w/ws_1/inbox/conversations', '/api/w/ws_1/inbox/conversations'],
]);

it('guarda la plantilla anterior del Caddyfile para reconocer los que nadie editó', function () {
    $history = dirname(base_path()).'/infra/caddy/history';
    if (! is_dir($history)) {
        test()->markTestSkipped('Sin el monorepo (infra/caddy/history).');
    }
    $strip = fn (string $file) => preg_replace('/^\s*#.*$|\s+/m', '', (string) file_get_contents($file));
    $current = $strip(dirname(base_path()).'/infra/caddy/Caddyfile');
    $previous = array_map($strip, glob($history.'/*.Caddyfile') ?: []);

    // La plantilla actual no es una de las anteriores (si no, se cambió sin guardar la de antes) y la de la 0.1.9 sigue.
    expect($previous)->not->toContain($current)
        ->and(is_file($history.'/0.1.9.Caddyfile'))->toBeTrue();
});
