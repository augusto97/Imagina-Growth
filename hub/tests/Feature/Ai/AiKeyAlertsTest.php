<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * La clave de IA del negocio que deja de servir (0.77.0): antes solo se veía en Ajustes → IA y los chats se quedaban sin
 * respuesta. Ahora lo saben dueños y administradores (app y correo), una vez por problema y otra al resolverse.
 */

const ALERT_KEY = 'sk-proj-propia-secreta-9876';

beforeEach(function () {
    Cache::flush();
    Mail::fake();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->admin = $this->addMember($this->ws, WorkspaceRole::Admin);
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::MIXED]);
    app()->forgetInstance(AiGateway::class);
    ($this->in)(fn () => AiProviderKey::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'openai', 'secret' => ALERT_KEY, 'hint' => '9876', 'models' => ['grande', 'chico'], 'status' => 'active', 'checked_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => AgentSettings::defaultAttention(), 'discount_rules' => ['enabled' => false]]));
    alertChoices($this, 'grande');
});

function alertChoices($test, string $main): void
{
    $ws = $test->ws->fresh();
    $settings = $ws->settings ?? [];
    data_set($settings, 'ai.models', ['main' => ['provider' => 'openai', 'model' => $main, 'effort' => null], 'fast' => ['provider' => 'openai', 'model' => 'chico', 'effort' => null], 'features' => []]);
    $ws->forceFill(['settings' => $settings])->save();
    AiRouter::forget($test->ws->id);
}

/** Una llamada de esa función, con lo que contesta el proveedor. */
function alertCall($test, string $feature, int $status, array $body = []): void
{
    Http::swap(new Factory);
    Http::fake(['api.openai.com/*' => Http::response($status === 200
        ? ['id' => 'c', 'model' => 'x', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Hola']]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1]]
        : $body, $status)]);
    try {
        app(AiGateway::class)->generate(AiRequest::ask($test->ws->id, $feature, 'Sistema.', 'Hola'));
    } catch (AiUnavailable) {
    }
    AiRouter::forget($test->ws->id);
}

const NO_CREDIT = ['error' => ['message' => 'You exceeded your current quota, please check your plan and billing details. Key '.ALERT_KEY, 'type' => 'insufficient_quota', 'code' => 'insufficient_quota']];

const NO_MODEL = ['error' => ['message' => 'The model does not exist or you do not have access to it.', 'type' => 'invalid_request_error', 'code' => 'model_not_found']];

/** @return list<string> los títulos de los avisos que tiene esa persona, en orden */
function alertTitles($test, $user): array
{
    return ($test->in)(fn () => Notice::query()->where('kind', 'connection.alert')->where('user_id', $user->id)->orderBy('id')->pluck('title')->all());
}

it('la clave sin saldo avisa una vez a dueño y administradores, y otra cuando vuelve', function () {
    foreach ([1, 2, 3] as $_) {
        alertCall($this, 'sales_agent', 429, NO_CREDIT);
    }
    expect(alertTitles($this, $this->owner))->toBe(['Tu clave de IA de OpenAI dejó de funcionar'])
        ->and(alertTitles($this, $this->admin))->toHaveCount(1)->and(alertTitles($this, $this->agent))->toBe([]);
    Mail::assertSentCount(2);
    Mail::assertSent(ConnectionAlertMail::class, function (ConnectionAlertMail $mail) {
        $html = $mail->render();

        return $mail->hasTo($this->owner->email) && str_contains($html, 'no tiene saldo') && str_ends_with($mail->url, '/ia')
            && ! str_contains($html, ALERT_KEY) && ! str_contains($html, 'insufficient_quota') && ! str_contains($html, 'Reconectar');
    });

    alertCall($this, 'sales_agent', 200);
    alertCall($this, 'sales_agent', 200);
    expect(alertTitles($this, $this->owner))->toBe(['Tu clave de IA de OpenAI dejó de funcionar', 'Tu clave de IA de OpenAI ya funciona otra vez']);
    Mail::assertSentCount(4);

    // Si vuelve a pasar, es otro problema.
    $this->travel(5)->minutes();
    alertCall($this, 'sales_agent', 429, NO_CREDIT);
    expect(alertTitles($this, $this->owner))->toHaveCount(3);
});

it('mientras no sirve, es el motivo de que la IA no responda, con su botón, y se sigue intentando', function () {
    alertCall($this, 'sales_agent', 429, NO_CREDIT);
    $availability = app(AiAvailability::class);
    expect($availability->reason($this->ws->id))->toBe('own_error')->and($availability->blocked($this->ws->id))->toBeFalse()
        ->and(app(AiGateway::class)->available($this->ws->id))->toBeTrue();
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->assertJsonPath('ai_available', false)->assertJsonPath('ai_unavailable', 'own_error');
    $home = $this->actingAs($this->owner)->getJson("{$this->api}/home")->assertOk();
    expect(collect($home->json('alerts'))->firstWhere('key', 'ai_own_error'))->toBe(['key' => 'ai_own_error', 'to' => 'ia']);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertOk()
        ->assertJsonPath('data.0.kind', 'ai')->assertJsonPath('data.0.state', 'ai_key')->assertJsonPath('data.0.name', 'OpenAI');
    expect((string) $res->json('data.0.message'))->toContain('no tiene saldo')->and($res->getContent())->not->toContain(ALERT_KEY);

    alertCall($this, 'sales_agent', 200);
    expect($availability->reason($this->ws->id))->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertOk()->assertJsonPath('data', []);
});

it('que otro modelo de la misma clave responda no lo da por resuelto ni avisa de nuevo', function () {
    alertCall($this, 'sales_agent', 404, NO_MODEL);
    alertCall($this, 'inbound_classifier', 200);
    alertCall($this, 'sales_agent', 404, NO_MODEL);
    expect(alertTitles($this, $this->owner))->toHaveCount(1)->and(app(AiAvailability::class)->reason($this->ws->id))->toBe('own_error');

    // Lo que falla en un modelo que el agente no usa no dice que el agente no responde.
    alertCall($this, 'sales_agent', 200);
    $this->travel(5)->minutes();
    alertCall($this, 'inbound_classifier', 404, NO_MODEL);
    expect(app(AiAvailability::class)->reason($this->ws->id))->toBeNull()->and(alertTitles($this, $this->owner))->toHaveCount(3);
});

it('al elegir otro modelo se quita el error y la siguiente respuesta avisa que quedó resuelto', function () {
    alertCall($this, 'sales_agent', 404, NO_MODEL);
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/models", ['main' => ['provider' => 'openai', 'model' => 'chico'], 'fast' => ['provider' => 'openai', 'model' => 'chico'], 'features' => []])
        ->assertOk()->assertJsonPath('reason', null)->assertJsonPath('providers.1.status', 'active');
    AiRouter::forget($this->ws->id);
    alertCall($this, 'sales_agent', 200);
    expect(alertTitles($this, $this->owner))->toBe(['Tu clave de IA de OpenAI dejó de funcionar', 'Tu clave de IA de OpenAI ya funciona otra vez']);
});
