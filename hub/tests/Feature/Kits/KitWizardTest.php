<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * El oficio dentro de la primera vez (0.89.0, docs/diseno/se-mantiene-solo.md §5.1): lo que dejó está en el borrador, así que «Tu
 * agente aprende» lo muestra, «Pruébalo» practica con él y «Dejarlo atendiendo» lo publica, diciéndolo antes.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->kitWorld();
    $this->api = "/api/w/{$this->ws->publicId()}/onboarding";
    $this->step = fn (string $key): array => collect($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('steps'))->firstWhere('key', $key);
});

it('con un oficio aplicado se practica con sus preguntas, y sin él todo sigue como antes', function () {
    expect(($this->step)('try'))->toMatchArray(['kit' => null, 'draft' => 0])->and(($this->step)('agent')['kit'])->toBeNull();

    $this->applyKit(self::DENTAL);
    $try = ($this->step)('try');
    expect($try['kit'])->toBe(['key' => 'clinica_dental', 'name' => 'Clínica dental', 'icon' => 'toothbrush'])
        ->and($try['practice'])->toBe($this->kit()->practice())->and($try['draft'])->toBeGreaterThan(5)
        ->and(($this->step)('agent')['kit']['key'])->toBe('clinica_dental');

    $this->undoKit();
    expect(($this->step)('try'))->toMatchArray(['kit' => null, 'draft' => 0])->and(($this->step)('try')['practice'])->not->toBe($this->kit()->practice());
});

it('«Dejarlo atendiendo» publica lo que se revisó solo si se pide, y manda cuándo atiende', function () {
    $this->applyKit(self::DENTAL);
    // Alguien probó otra forma de atender en el estudio y no la publicó.
    $this->inWs(function () {
        $live = AgentSettings::current($this->ws->id);
        $edited = AgentConfig::overlay($live);
        $edited->attention = ['when' => 'out_of_hours'] + $edited->attentionRules();
        AgentConfig::storeDraft($live, $edited, $this->owner->id);
        $live->save();
    });

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always', 'follow_up' => false])->assertOk();
    expect($this->agentLive()->enabled)->toBeTrue()->and($this->agentLive()->instructionSections())->toBe([])
        ->and($this->inWs(fn () => AgentProcedure::query()->whereNotNull('published')->count()))->toBe(0);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always', 'follow_up' => true, 'publish' => true])->assertOk()
        ->assertJsonPath('agent.when', 'always')->assertJsonPath('agent.follow_up', true);
    $live = $this->agentLive();
    expect($live->instructionSections())->toHaveCount(count($this->kit()->agent['sections']))->and($live->profileTexts()['payment_methods'])->toBe(self::DENTAL['pagos'])->and($live->attentionRules()['when'])->toBe('always')
        ->and($this->inWs(fn () => AgentProcedure::query()->whereNull('published')->count()))->toBe(0)
        ->and($this->inWs(fn () => AgentConfig::changes($this->ws->id)))->toBe([])
        ->and($this->inWs(fn () => AgentVersion::latestFor($this->ws->id)?->number))->toBe(1);
});

it('lo que se corrige en «Tu agente aprende» reemplaza lo del oficio, no se le suma', function () {
    $this->applyKit(self::DENTAL);
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe('Efectivo, tarjeta y transferencia');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", ['profile' => ['payment_methods' => 'Efectivo, tarjeta, transferencia y cuotas', 'about' => 'Clínica dental familiar.']])->assertOk();
    $draft = $this->agentDraft()->profileTexts();
    expect($draft['payment_methods'])->toBe('Efectivo, tarjeta, transferencia y cuotas')->and($draft['about'])->toBe('Clínica dental familiar.')
        // Lo que no se tocó sigue esperando a publicarse.
        ->and($draft['contact'])->toBe(self::DENTAL['direccion'])->and($this->agentLive()->profileTexts())->toHaveKeys(['payment_methods', 'about'])->not->toHaveKey('contact');
    // Volver a como estaba publicado también se respeta: el borrador no se queda con lo de antes.
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/agent/knowledge/profile", ['draft' => true, 'profile' => ['about' => 'Clínica dental familiar y de urgencias.'], 'base' => ['profile' => ['about' => 'Clínica dental familiar.']]])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", ['profile' => ['about' => 'Clínica dental familiar.']])->assertOk();
    expect($this->agentDraft()->profileTexts()['about'])->toBe('Clínica dental familiar.');
});
