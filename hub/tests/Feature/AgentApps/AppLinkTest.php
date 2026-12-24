<?php

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Support\AppLink;
use Illuminate\Validation\ValidationException;

/*
 * Lo que una persona pega para conectar una app (0.90.0): lo que sea que haya copiado, con la clave donde la app la dé.
 */

it('entiende lo que se pega', function (array $given, array $wanted) {
    $link = AppLink::read(...$given);
    foreach ($wanted as $what => $value) {
        expect($link->{$what})->toBe($value);
    }
})->with([
    'con espacios y sin https' => [['  mcp.app.test/mcp  '], ['url' => 'https://mcp.app.test/mcp', 'host' => 'mcp.app.test', 'service' => 'other', 'key' => null]],
    'en medio de un texto' => [['Tu enlace es: https://mcp.app.test/mcp/abc. Guárdalo.'], ['url' => 'https://mcp.app.test/mcp/abc']],
    'con lo que va después del #' => [['https://mcp.app.test/mcp#copiar'], ['url' => 'https://mcp.app.test/mcp']],
    'Zapier con la clave en la dirección: pasa al encabezado' => [['https://mcp.zapier.com/api/v1/connect?token=abc123=='], ['url' => 'https://mcp.zapier.com/api/v1/connect', 'key' => 'abc123==', 'service' => 'zapier']],
    'Zapier, solo la clave' => [['abc123', 'zapier'], ['url' => 'https://mcp.zapier.com/api/v1/connect', 'key' => 'abc123', 'service' => 'zapier']],
    'Zapier con la clave aparte' => [['', 'zapier', 'Bearer abc123'], ['url' => 'https://mcp.zapier.com/api/v1/connect', 'key' => 'abc123']],
    'Make y Notion no necesitan enlace' => [[null, 'notion'], ['url' => 'https://mcp.notion.com/mcp', 'key' => null, 'service' => 'notion']],
    'n8n en su propio dominio' => [['https://flujos.mitienda.co/mcp/ventas', 'n8n', 'xyz', 'X-Api-Key:'], ['url' => 'https://flujos.mitienda.co/mcp/ventas', 'service' => 'n8n', 'header' => 'X-Api-Key', 'key' => 'xyz']],
    'eligió una y pegó el de otra: manda el enlace' => [['https://mcp.notion.com/mcp', 'zapier'], ['service' => 'notion']],
    'otra app con un token en la dirección se queda como vino' => [['https://mcp.app.test/mcp?token=abc123'], ['url' => 'https://mcp.app.test/mcp?token=abc123', 'key' => null]],
    'la clave con «Authorization: Bearer»' => [['https://mcp.app.test/mcp', null, "Authorization: Bearer  abc \n"], ['key' => 'abc']],
]);

it('lo que no es un enlace, o no se puede usar', function (array $given, string $field) {
    try {
        AppLink::read(...$given);
        $failed = null;
    } catch (AppError $e) {
        $failed = $e->reason;
    } catch (ValidationException $e) {
        $failed = array_key_first($e->errors());
    }
    expect($failed)->toBe($field);
})->with([
    [[''], 'bad_link'], [['hola'], 'bad_link'], [['ftp://mcp.app.test/x'], 'bad_link'], [['https://usuario:clave@mcp.app.test/mcp'], 'bad_link'], [['https://'.str_repeat('a', 2100).'.test/'], 'bad_link'],
    [['https://mcp.app.test/mcp', null, "con\u{a0}raro ñ"], 'key'], [['https://mcp.app.test/mcp', null, 'x', 'Host'], 'header'], [['https://mcp.app.test/mcp', null, 'x', 'Mcp-Session-Id'], 'header'], [['https://mcp.app.test/mcp', null, 'x', "X\r\nY"], 'header'],
]);

it('no muestra el enlace ni la clave al imprimirse', function () {
    $link = AppLink::read('https://mcp.app.test/mcp/abc-SECRETO?token=OTRO', null, 'CLAVE');
    expect(print_r($link, true).print_r($link->access(), true))->not->toContain('SECRETO')->not->toContain('OTRO')->not->toContain('CLAVE');
});
