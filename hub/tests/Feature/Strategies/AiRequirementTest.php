<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * El requisito «La IA disponible» dice el motivo de verdad y lleva a donde se arregla (0.84.0, etapa de pulido): antes siempre
 * pedía «pídele al equipo de la plataforma que la active», también cuando bastaba con conectar la clave del negocio.
 */

beforeEach(function () {
    $this->strategyWorld(channels: ['whatsapp']);
});

/** @return array<string, mixed> */
function aiRequirement(object $t): array
{
    $catalog = $t->actingAs($t->owner)->getJson($t->strategies())->assertOk()->json();

    return collect($t->strategyIn($catalog, 'ai_reactivate')['requirements'])->firstWhere('key', 'ai');
}

it('sin la clave de la plataforma, el negocio conecta la suya; apagada, se pide; sin plan o sin cupo, al plan', function () {
    FakeAiGateway::install()->enabled = false;

    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => null]);
    expect(aiRequirement($this))->toMatchArray(['met' => false, 'to' => 'ia', 'action' => 'Conectar mi clave de IA'])
        ->and(aiRequirement($this)['hint'])->toBe('Falta conectar una clave de IA: puedes usar la de tu negocio.');

    config(['igr-ai.enabled' => false]);
    expect(aiRequirement($this))->toMatchArray(['met' => false, 'to' => 'ia', 'action' => 'Ver la IA'])
        ->and(aiRequirement($this)['hint'])->toContain('administrador de la plataforma');
});

it('con la IA disponible no pide nada', function () {
    FakeAiGateway::install();
    expect(aiRequirement($this))->toMatchArray(['met' => true, 'hint' => null, 'action' => null, 'to' => null]);
});
