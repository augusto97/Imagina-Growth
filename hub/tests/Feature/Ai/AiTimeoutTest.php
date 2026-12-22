<?php

use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Intelligence\Ai\Support\AiHttpClient;
use GuzzleHttp\Psr7\Request;

/*
 * El tiempo máximo de la IA (0.77.0): el SDK no lo aplica, así que una llamada colgada esperaba para siempre y el trabajo
 * de la cola moría a mitad, sin responder ni pasar el chat. Se prueba con un servidor de verdad que nunca contesta.
 */
beforeEach(function () {
    // Acepta la conexión (el sistema la deja en su cola) y nunca responde.
    $this->server = stream_socket_server('tcp://127.0.0.1:0');
    $this->url = 'http://'.stream_socket_get_name($this->server, false);
    config(['igr-ai.api_key' => 'sk-ant-clave-de-prueba', 'igr-ai.enabled' => true, 'igr-ai.base_url' => $this->url, 'igr-ai.timeout' => 0.6, 'igr-ai.max_retries' => 1]);
    app()->forgetInstance(AiGateway::class);
    AiHealth::forget();
    $this->ws = $this->workspaceFor($this->userWith2fa());
});

afterEach(fn () => fclose($this->server));

it('una llamada que no contesta se corta, se reintenta y termina con el motivo', function () {
    $started = microtime(true);
    try {
        app(AiGateway::class)->generate(new AiRequest($this->ws->id, 'content', 's', [['role' => 'user', 'content' => 'Hola']], maxTokens: 16));
        $this->fail('Debió cortar');
    } catch (AiUnavailable $e) {
        expect($e->reason)->toBe('provider')->and($e->errorCode)->toBe('timeout')->and($e->passing())->toBeTrue();
    }
    // Dos intentos de 0,6 s y la pausa del SDK entre los dos.
    expect(microtime(true) - $started)->toBeGreaterThan(1.1)->toBeLessThan(5.0);
});

it('todas las llamadas de un trabajo caben en su plazo; al acabarse, ya no llama', function () {
    $client = new AiHttpClient(60);
    $request = new Request('POST', $this->url.'/v1/messages');
    $started = microtime(true);
    AiDeadline::within(5.5, function () use ($client, $request): void {
        foreach ([1, 2] as $_) {
            expect(fn () => $client->sendRequest($request))->toThrow('imed out');
        }
    });
    expect(microtime(true) - $started)->toBeLessThan(7.0)
        // Fuera del plazo, cada llamada espera lo suyo; una respuesta larga, más.
        ->and(AiDeadline::clamp(60))->toBe(60.0)
        ->and(AiDeadline::forTokens(12000))->toBe(300.0);
});

it('el plazo del agente deja tiempo para pasar el chat antes de que la cola corte el trabajo', function () {
    $class = new ReflectionClass(RunConversationAgent::class);
    expect($class->getConstant('AI_SECONDS'))->toBeLessThan($class->getDefaultProperties()['timeout'] - 10);
});
