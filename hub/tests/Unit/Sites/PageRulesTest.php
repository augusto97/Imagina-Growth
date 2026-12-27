<?php

use App\Domain\Sites\Web\PageRules;

/*
 * Lo que una web deja cargar (0.95.0): su Content-Security-Policy, en la cabecera o en la página, leída como la lee el navegador.
 */

const PR_FILE = 'https://app.growth.test/p/pk_1/web.js';
const PR_SEND = 'https://in.growth.test/v1/b';

/** @param  list<string>|string  $csp */
function prBlocked(array|string $csp, string $html = '', ?string $nonce = null): array
{
    return PageRules::blocked(is_array($csp) ? implode(', ', $csp) : $csp, $html, 'https://www.mitienda.com/', [PR_FILE], [PR_SEND, 'https://app.growth.test/p/pk_1/widgets.json'], $nonce);
}

it('sin reglas, o si no hablan de esto, deja todo', function (string $csp) {
    expect(prBlocked($csp))->toBe([]);
})->with([
    'nada' => [''],
    'solo marcos' => ["frame-ancestors 'none'; upgrade-insecure-requests"],
    'cualquiera' => ["default-src * 'unsafe-inline' data:"],
    'cualquiera con candado' => ['default-src https:'],
    'nuestro servidor' => ["script-src 'self' https://app.growth.test; connect-src 'self' https://in.growth.test https://app.growth.test"],
    'todo nuestro dominio' => ["default-src 'self' *.growth.test"],
    'sin decir https' => ['script-src app.growth.test; connect-src in.growth.test app.growth.test'],
    'la carpeta donde está' => ['script-src https://app.growth.test/p/; connect-src *'],
    'mayúsculas y espacios de más' => ['  SCRIPT-SRC   HTTPS://APP.GROWTH.TEST ;; Connect-Src *  '],
]);

it('dice qué parte no deja y a qué dirección', function (string $csp, array $blocked) {
    expect(prBlocked($csp))->toBe($blocked);
})->with([
    'solo el archivo' => ["script-src 'self'; connect-src *", ['script-src' => ['https://app.growth.test']]],
    'solo los mensajes' => ["script-src https://app.growth.test; connect-src 'self'", ['connect-src' => ['https://in.growth.test', 'https://app.growth.test']]],
    'los dos, por la regla general' => ["default-src 'self'", ['script-src' => ['https://app.growth.test'], 'connect-src' => ['https://in.growth.test', 'https://app.growth.test']]],
    'deja uno de los dos servidores' => ['script-src *; connect-src https://app.growth.test', ['connect-src' => ['https://in.growth.test']]],
    'nada de nada' => ["default-src 'none'", ['script-src' => ['https://app.growth.test'], 'connect-src' => ['https://in.growth.test', 'https://app.growth.test']]],
    'la de etiquetas manda sobre la de scripts' => ["script-src *; script-src-elem 'self'; connect-src *", ['script-src' => ['https://app.growth.test']]],
    'el dominio solo no incluye a sus subdominios' => ['script-src growth.test; connect-src *', ['script-src' => ['https://app.growth.test']]],
    'un comodín no incluye al dominio solo' => ['script-src *.app.growth.test; connect-src *', ['script-src' => ['https://app.growth.test']]],
    'otro puerto' => ['script-src https://app.growth.test:8443; connect-src *', ['script-src' => ['https://app.growth.test']]],
    'otra carpeta' => ['script-src https://app.growth.test/otra/; connect-src *', ['script-src' => ['https://app.growth.test']]],
    'solo los que tienen permiso' => ["script-src 'strict-dynamic' 'nonce-abc' https:; connect-src *", ['script-src' => ['https://app.growth.test']]],
]);

it('si hay varias reglas, todas tienen que dejar', function () {
    expect(prBlocked(['script-src *', "script-src 'self'"]))->toBe(['script-src' => ['https://app.growth.test']])
        // La que va escrita en la página también cuenta.
        ->and(prBlocked('script-src *', '<meta http-equiv="Content-Security-Policy" content="script-src &#39;self&#39;; connect-src *">'))->toBe(['script-src' => ['https://app.growth.test']])
        ->and(prBlocked('', "<meta content='connect-src self.test' http-equiv='content-security-policy'>"))->toHaveKey('connect-src');
});

it('la clave de un solo uso que la web le pone al código lo deja pasar', function () {
    expect(prBlocked("script-src 'nonce-abc' 'strict-dynamic'; connect-src *", '', 'abc'))->toBe([])
        ->and(prBlocked("script-src 'nonce-abc'; connect-src *", '', 'otra'))->toHaveKey('script-src');
});
