<?php

/*
 * Qué proceso web atiende cada dirección pública (infra/caddy/Caddyfile, docs/despliegue.md §7). A las réplicas de ingesta van
 * los eventos de los sitios, lo liviano de `/p` y los avisos de los proveedores; al panel, las páginas públicas y todo lo que
 * puede quedarse esperando a otro sistema (la tienda de un cliente, una pasarela): así un tercero lento no deja a los avisos
 * de WhatsApp ni a los eventos sin hilos (0.84.0).
 */

/** Las reglas de `@ingest` como función: dirección → ¿va a las réplicas? */
function ingestLane(?string $file = null): Closure
{
    $file ??= dirname(base_path()).'/infra/caddy/Caddyfile';
    if (! is_file($file)) {
        test()->markTestSkipped('Sin el monorepo (infra/caddy/Caddyfile).');
    }
    preg_match('/@ingest \{(.*?)\n\t\}/s', (string) file_get_contents($file), $m);
    expect($m)->not->toBe([]);
    $glob = fn (string $p) => '#^'.str_replace('\*', '[^/]*', preg_quote(preg_replace('/\*$/', "\1", $p) ?? $p, '#')).'$#i';
    $yes = $no = [];
    foreach (array_filter(array_map('trim', explode("\n", $m[1]))) as $line) {
        if (str_starts_with($line, 'not path_regexp ')) {
            $no[] = '#'.substr($line, 16).'#';
        } elseif (str_starts_with($line, 'not path ')) {
            $no = [...$no, ...array_map($glob, explode(' ', substr($line, 9)))];
        } elseif (str_starts_with($line, 'path ')) {
            $yes = [...$yes, ...array_map($glob, explode(' ', substr($line, 5)))];
        }
    }
    // Un `*` al final cubre también lo que sigue después de una barra, como en Caddy.
    $final = fn (string $re) => str_replace("\1", '.*', $re);
    $hit = fn (array $rules, string $uri) => array_filter($rules, fn ($re) => preg_match($final($re), $uri) === 1) !== [];

    return fn (string $uri): bool => $hit($yes, $uri) && ! $hit($no, $uri);
}

/** Todas las rutas públicas de `/p`, `/v1` y `/webhooks`, con un ejemplo en cada parámetro. @return array<string, string> */
function publicMachineRoutes(): array
{
    $sample = ['publicKey' => 'pk_live_AbC123', 'slug' => 'promo-de-enero', 'provider' => 'mercadopago', 'account' => 'acc_01ABC', 'token' => 'tok.firma', 'widgetId' => 'wdg_01ABC', 'code' => 'AbC123'];

    return collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => preg_match('#^(p|v1|webhooks)/#', $r->uri()) === 1 && $r->methods() !== ['OPTIONS'])
        ->mapWithKeys(fn ($r) => [$r->uri() => '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $sample[$m[1]] ?? 'x1', $r->uri())])
        ->all();
}

it('lo que espera a otro sistema va al panel, y los avisos y eventos, a las réplicas', function () {
    $lane = ingestLane();
    $panel = array_keys(array_filter(publicMachineRoutes(), fn (string $uri) => ! $lane($uri)));
    sort($panel);

    expect($panel)->toBe([
        'p/_google/calendar/callback',
        // Puede crear un cupón en la tienda del cliente.
        'p/{publicKey}/affiliate/code',
        // Páginas públicas.
        'p/{publicKey}/aprobar/{token}',
        'p/{publicKey}/aprobar/{token}/correo/{item}/{version}',
        'p/{publicKey}/ayuda',
        'p/{publicKey}/ayuda/tema/{topic}',
        'p/{publicKey}/ayuda/{slug}',
        'p/{publicKey}/ayuda/{slug}/sirvio',
        'p/{publicKey}/caso/{token}',
        'p/{publicKey}/caso/{token}/archivo',
        'p/{publicKey}/caso/{token}/archivo/{file}',
        'p/{publicKey}/caso/{token}/{action}',
        'p/{publicKey}/cita/paquete/{purchase}',
        'p/{publicKey}/cita/paquete/{purchase}/estado',
        'p/{publicKey}/cita/{token}',
        'p/{publicKey}/cita/{token}/calendario.ics',
        'p/{publicKey}/cita/{token}/estado',
        'p/{publicKey}/cita/{token}/hora',
        'p/{publicKey}/cita/{token}/saldo',
        'p/{publicKey}/cita/{token}/soltar',
        'p/{publicKey}/cita/{token}/{action}',
        'p/{publicKey}/confirmar/{token}',
        'p/{publicKey}/cotizacion/{token}',
        'p/{publicKey}/cotizacion/{token}/abierta',
        'p/{publicKey}/cotizacion/{token}/aceptar',
        'p/{publicKey}/cotizacion/{token}/actualizar',
        'p/{publicKey}/cotizacion/{token}/ahora-no',
        'p/{publicKey}/cotizacion/{token}/codigo',
        'p/{publicKey}/cotizacion/{token}/estado',
        'p/{publicKey}/cotizacion/{token}/pagar',
        'p/{publicKey}/cotizacion/{token}/pdf',
        'p/{publicKey}/cotizacion/{token}/pregunta',
        'p/{publicKey}/cotizacion/{token}/total',
        'p/{publicKey}/cotizar/{calculator}',
        'p/{publicKey}/cotizar/{calculator}/r/{quote}/{signature}',
        'p/{publicKey}/instalar/{token}',
        'p/{publicKey}/me/redeem',
        'p/{publicKey}/pqr',
        'p/{publicKey}/pqr/archivo',
        'p/{publicKey}/pqr/ejemplo',
        'p/{publicKey}/pqr/mi-caso',
        'p/{publicKey}/reservar',
        'p/{publicKey}/reservar/i/{name}',
        'p/{publicKey}/reservar/mi-enlace',
        'p/{publicKey}/reservar/mi/{token}',
        'p/{publicKey}/reservar/mi/{token}/paquete/{package}',
        'p/{publicKey}/reservar/mi/{token}/{slug}',
        'p/{publicKey}/reservar/paquete/{package}',
        'p/{publicKey}/reservar/{slug}',
        'p/{publicKey}/widgets/{widgetId}/submit',
        'p/{slug}',
        'p/{slug}/gracias',
        'p/{slug}/i/{name}',
        'v1/s/wallet/redeem',
        // Confirman el pago con la pasarela.
        'webhooks/cobros/{provider}',
        // El correo que entra (0.96.0): llega entero con sus archivos o se trae de Amazon.
        'webhooks/mail/{key}',
        'webhooks/pagos/{provider}/{account}',
        'webhooks/ses/inbound',
    ]);
});

it('ninguna dirección pública que crea un cupón en la tienda espera en las réplicas', function () {
    $lane = ingestLane();
    // Quien lo pide en la misma petición: si aparece otro, agrega su dirección al Caddyfile y aquí.
    $waits = ['App\Domain\Onsite\Actions\SubmitWidget', 'App\Domain\Loyalty\Actions\RedeemReward', 'App\Domain\Loyalty\Actions\RedeemWallet', 'App\Domain\Referrals\Actions\IssueAffiliateCode'];
    $found = [];
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (preg_match('#^(p|v1|webhooks)/#', $route->uri()) !== 1 || ! str_contains($route->getActionName(), 'App\\')) {
            continue;
        }
        [$class, $method] = [...explode('@', $route->getActionName()), '__invoke'];
        $params = array_map(fn ($p) => (string) $p->getType(), (new ReflectionMethod($class, $method))->getParameters());
        if (array_intersect($params, $waits) !== []) {
            $found[] = $route->uri();
            expect($lane(publicMachineRoutes()[$route->uri()]))->toBeFalse("{$route->uri()} espera a la tienda en un hilo de la ingesta");
        }
    }
    expect($found)->toContain('p/{publicKey}/widgets/{widgetId}/submit', 'p/{publicKey}/me/redeem', 'v1/s/wallet/redeem', 'p/{publicKey}/affiliate/code');
});

it('la línea de código de una web y los archivos que carga los atienden las réplicas, no el panel', function () {
    $lane = ingestLane();

    // Los pide cada visita de cada web sin nuestro plugin (0.95.0): desde el dominio de la agencia también, porque el borde es el mismo.
    expect(collect(['/p/pk_0a1b2c/web.js', '/p/js/0123456789ab/igr-web.js', '/p/js/0123456789ab/igr-w-chat.js', '/v1/b'])->reject($lane)->all())->toBe([]);
    $caddyfile = (string) file_get_contents(dirname(base_path()).'/infra/caddy/Caddyfile');
    expect($caddyfile)->toMatch('#^https:// \{(?:(?!^\}).)*import routes#ms');
});

it('el panel sigue respondiendo si growth-app no está, y la conexión abierta del chat es solo suya', function () {
    $caddyfile = (string) file_get_contents(dirname(base_path()).'/infra/caddy/Caddyfile');
    preg_match('/^\(app\) \{(.*?)^\}/ms', $caddyfile, $m);

    expect($m[1])->toContain('reverse_proxy 127.0.0.1:8080 127.0.0.1:8081 127.0.0.1:8082 {')
        ->toContain('lb_policy first')
        ->toMatch('#@live path /\.well-known/mercure\s+handle @live \{\s+reverse_proxy 127\.0\.0\.1:8080 \{#');
});
