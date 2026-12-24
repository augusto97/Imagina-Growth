<?php

use App\Domain\Inbox\Incidents\IncidentWords;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Intelligence\Ai\Agent\Actions\GroupAgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Tests\Feature\Agent\Support\FrictionFixtures;
use Tests\Feature\Home\Support\BriefFixtures;

uses(FrictionFixtures::class, BriefFixtures::class);

/*
 * «Muchos escriben por lo mismo» en «Para hoy» (0.93.0, docs/diseno/reglas-y-ritmo.md §4): lo de ahora va primero, y lo que «Lo que más te frena»
 * diga de lo mismo no se cuenta otra vez.
 */

beforeEach(function () {
    $this->setUpFrictions();
    $this->ai = FakeAiGateway::install();
    $this->ai->enabled = false;
    $this->incident = fn (array $with = []): ChatIncident => ($this->in)(fn () => ChatIncident::query()->create($with + ['workspace_id' => $this->ws->id, 'name' => 'el cupón NAVIDAD no funciona', 'words' => ['$falla', '$cupon', 'navid'],
        'labels' => ['cupón', 'navidad'], 'failing' => true, 'people' => 12, 'usual' => 1, 'threshold' => 6, 'round' => 1, 'started_at' => now()->subMinutes(20), 'last_at' => now()]));
});

it('sale primero, con cuántos son, desde cuándo y el enlace a esos chats', function () {
    $incident = ($this->incident)();
    $brief = $this->brief($this->ws, $this->owner);
    expect($brief->top[0]->key)->toBe('incident:'.$incident->publicId())
        ->and([$brief->top[0]->title, $brief->top[0]->why, $brief->top[0]->action, $brief->top[0]->fix['to'], $brief->top[0]->urgency])->toBe([
            '12 personas escriben porque el cupón NAVIDAD no funciona', 'Empezó a las 9:40 a. m. A esta hora lo normal es una. Respóndeles a todos desde la bandeja.',
            'Ver los chats', 'bandeja?problema='.$incident->publicId(), 'losing',
        ]);
    // Con el agente contestando, también se le puede decir qué contestar.
    ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto']));
    $this->ai->enabled = true;
    expect($this->brief($this->ws, $this->owner)->top[0]->why)->toEndWith('Respóndeles a todos o dile al agente qué contestar mientras se arregla.');
    $this->ai->enabled = false;
    // Quien ya dijo que lo sabe no lo ve; los demás, sí. Y quien no usa la bandeja, tampoco.
    ($this->in)(fn () => $incident->forceFill(['known_by' => [$this->owner->id]])->save());
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $has = fn ($user, WorkspaceRole $role): bool => $this->brief($this->ws, $user, $role)->find('incident:'.$incident->publicId()) !== null;
    expect($has($this->owner, WorkspaceRole::Owner))->toBeFalse()->and($has($admin, WorkspaceRole::Admin))->toBeTrue()->and($has($admin, WorkspaceRole::Viewer))->toBeFalse();
    // Cuando termina o se apaga, deja de salir.
    ($this->in)(fn () => $incident->forceFill(['known_by' => null, 'ended_at' => now()])->save());
    expect($has($admin, WorkspaceRole::Admin))->toBeFalse();
});

it('lo que más frena al agente no se repite si es lo mismo, y lo de otra cosa sigue', function () {
    foreach (range(1, 3) as $i) {
        $this->passed($this->chatOf(), '¿Por qué no funciona el cupón NAVIDAD?', query: 'cupón navidad no funciona');
        $this->passed($this->chatOf(), '¿Cuánto se demora el envío a Pasto?', query: 'tiempo de entrega');
    }
    ($this->in)(fn () => app(GroupAgentFrictions::class)->handle($this->ws));
    $frictions = fn (): array => array_values(array_filter($this->keys([...($b = $this->brief($this->ws, $this->owner))->top, ...$b->more]), fn (string $k): bool => str_starts_with($k, 'agent_friction')));
    expect($frictions())->toHaveCount(2);
    $incident = ($this->incident)();
    expect(IncidentWords::of('¿Por qué no funciona el cupón NAVIDAD?'))->toContain('$falla', '$cupon', 'navid')->and($frictions())->toHaveCount(1);
    // Con «Ya lo sé», ese punto se va y el freno vuelve a decirse: sigue sin respuesta.
    ($this->in)(fn () => $incident->forceFill(['known_by' => [$this->owner->id]])->save());
    expect($frictions())->toHaveCount(2);
});

it('apagado en Ajustes no sale', function () {
    ($this->incident)();
    $this->ws->forceFill(['settings' => ['inbox' => ['incidents' => false]]])->save();
    expect($this->keys($this->brief($this->ws->refresh(), $this->owner)->top))->each->not->toStartWith('incident:');
});
