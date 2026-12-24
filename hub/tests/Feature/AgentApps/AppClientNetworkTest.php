<?php

use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use Tests\Feature\AgentApps\SlowMcpServer;

/*
 * La conexión con otra app, contra un servidor de verdad (0.90.0, docs/diseno/conexiones-abiertas.md §10): un plazo total aunque gotee,
 * un tope de bytes aunque llegue por partes, sin seguir redirecciones, y sin esperar a que cierre si ya contestó. Prefijo: «acn».
 */

/** Cuánto tardó y con qué motivo falló. @return array{0: string, 1: float} */
function acnFails(string $url, float $seconds = 2.0): array
{
    $started = microtime(true);
    try {
        (new AppClient(new AppAccess($url), deadline: Deadline::in($seconds)))->tools();
    } catch (AppError $e) {
        return [$e->reason, microtime(true) - $started];
    }

    return ['ok', microtime(true) - $started];
}

beforeEach(function () {
    config(['igr.webhooks.allow_private_urls' => true]);
    $this->server = new SlowMcpServer;
});

afterEach(fn () => $this->server->stop());

it('una app que gotea señales de vida no pasa del plazo total', function () {
    [$reason, $took] = acnFails($this->server->url('/drip'));
    expect($reason)->toBe('timeout')->and($took)->toBeGreaterThan(1.5)->toBeLessThan(3.0);
});

it('una que se cuelga tampoco', function () {
    [$reason, $took] = acnFails($this->server->url('/hang'));
    expect($reason)->toBe('timeout')->and($took)->toBeLessThan(3.0);
});

it('dentro de una respuesta del agente, nunca pasa del plazo de esa respuesta', function () {
    [$reason, $took] = AiDeadline::within(1, fn (): array => acnFails($this->server->url('/drip'), 15));
    expect($reason)->toBe('timeout')->and($took)->toBeLessThan(2.5);
});

it('apenas llega la respuesta no espera a que la app cierre', function () {
    $started = microtime(true);
    $list = (new AppClient(new AppAccess($this->server->url('/open')), deadline: Deadline::in(10)))->tools();
    expect($list->tools[0]['name'])->toBe('ping')->and(microtime(true) - $started)->toBeLessThan(2.5);
});

it('entiende un mensaje que llega en pedazos', function () {
    expect((new AppClient(new AppAccess($this->server->url('/pieces'))))->tools()->tools)->toHaveCount(1);
});

it('una que manda sin parar se corta en el tope', function () {
    config(['igr-ai.apps.max_list_bytes' => 300 * 1024]);
    [$reason, $took] = acnFails($this->server->url('/flood'), 15);
    expect($reason)->toBe('too_large')->and($took)->toBeLessThan(6.0);
    usleep(300_000);
    expect($this->server->sent())->toBeLessThan(20 * 1024 * 1024);
});

it('no sigue a donde la mande', function () {
    expect(acnFails($this->server->url('/redirect'))[0])->toBe('moved')
        ->and(implode("\n", $this->server->hits()))->not->toContain('stolen');
});
