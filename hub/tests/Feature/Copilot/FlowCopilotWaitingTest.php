<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/*
 * «Si nadie contesta en media hora, pásalo a Ventas» (0.93.0): la IA que arma automatizaciones conoce lo que se puede esperar en ese negocio, y
 * la propuesta se lee como la diría una persona.
 */

beforeEach(function () {
    $this->campaignWorkspace();
    $this->team = $this->inWs(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => []]));
    $this->instagram = $this->inWs(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => 'pinturas_la14', 'status' => 'active']));
    $this->ask = fn (string $prompt) => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/flows", ['prompt' => $prompt]);
});

/** @param  array<string, mixed>  $trigger */
function copilotWaiting(array $trigger, array ...$steps): array
{
    $nodes = [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$steps];

    return ['name' => 'Nadie contesta', 'description' => 'El chat pasa a otro equipo.', 'trigger_json' => json_encode(['type' => 'watch'] + $trigger), 'goal_event' => null, 'reentry_mode' => 'once', 'reentry_days' => null,
        'graph_json' => json_encode(['nodes' => $nodes, 'edges' => array_map(fn (int $i): array => ['from' => $nodes[$i]['id'], 'to' => $nodes[$i + 1]['id']], range(0, count($nodes) - 2))])];
}

it('propone la que espera, dicha en una frase, y al aplicarla queda en borrador para cada vez que pase', function () {
    $ai = FakeAiGateway::install()->replyJson(copilotWaiting(['moment' => 'chat_unanswered', 'for' => ['value' => 30, 'unit' => 'minutes'], 'business_hours' => true, 'settings' => ['channels' => [$this->instagram->publicId()]]],
        ['id' => 'a', 'type' => 'assign_agent', 'config' => ['mode' => 'team', 'team_id' => $this->team->publicId()]],
        ['id' => 'b', 'type' => 'chat_label', 'config' => ['add' => ['demorado']]]));

    $res = ($this->ask)('Si nadie contesta en media hora en Instagram, pásalo a Ventas y ponle la etiqueta demorado')->assertCreated();

    $sent = json_decode($ai->requests[0]['request']->messages[0]['content'], true);
    $moments = array_column($sent['momentos'], null, 'clave');
    expect($moments)->toHaveKeys(['chat_unanswered', 'customer_silent', 'chat_pending'])
        // Sin agenda, sin suscripciones y sin casos, no se le ofrecen.
        ->not->toHaveKeys(['appointment_unconfirmed', 'subscription_renews', 'case_due_soon'])
        ->and($moments['chat_unanswered'])->toMatchArray(['cuando' => 'nadie de tu equipo conteste un chat en …', 'unidades' => ['minutes', 'hours', 'days'], 'minimo' => '5 minutos', 'solo_horario' => true])
        ->and($moments['chat_unanswered']['elegir']['channels'])->toContain(['id' => $this->instagram->publicId(), 'nombre' => 'Instagram'])
        ->and($sent['equipos'])->toBe([['id' => $this->team->publicId(), 'nombre' => 'Ventas']])->and(array_column($sent['resultados'], 'clave'))->toContain('sold')
        // Nadie del equipo sale con su nombre.
        ->and($ai->requests[0]['request']->messages[0]['content'])->not->toContain($this->owner->name);
    $p = $res->json('proposal');
    expect($p['trigger_text'])->toBe('Cuando nadie de tu equipo conteste un chat en 30 minutos, contando solo tu horario, en Instagram')
        ->and(array_column($p['steps'], 'label'))->toBe(['Entra a la automatización', 'Pasa el chat a Ventas', 'Le pone al chat la etiqueta demorado'])
        ->and($p['reentry_policy'])->toBe(['mode' => 'always'])->and($p['warnings'])->toBe([]);

    $applied = $this->postJson("/api/w/{$this->ws->publicId()}/copilot/drafts/{$res->json('id')}/apply")->assertOk()->assertJsonPath('applied.0.issues', []);
    $flow = $this->inWs(fn () => Flow::findByPublicId($applied->json('applied.0.id')));
    expect($flow->status)->toBe(Flow::DRAFT)->and($flow->trigger['moment'])->toBe('chat_unanswered')->and($flow->reentry_policy)->toBe(['mode' => 'always']);
});

it('si piden a alguien por su nombre, arma lo demás y dice que falta elegirlo', function () {
    FakeAiGateway::install()->replyJson(copilotWaiting(['moment' => 'chat_unanswered', 'for' => ['value' => 1, 'unit' => 'hours']], ['id' => 'a', 'type' => 'assign_agent', 'config' => ['mode' => 'user']]));

    $p = ($this->ask)('Si nadie contesta en una hora, pásaselo a Carlos')->assertCreated()->json('proposal');

    expect($p['warnings'])->toBe(['Elige a quién le pasa el chat antes de activar la automatización.'])->and($p['steps'][1]['label'])->toBe('Pasa el chat a una persona de tu equipo');
});

it('un momento que ese negocio no puede usar se corrige una vez', function () {
    $booking = copilotWaiting(['moment' => 'appointment_unconfirmed', 'for' => ['value' => 24, 'unit' => 'hours']], ['id' => 'a', 'type' => 'chat_note', 'config' => ['text' => 'Llamar']]);
    $ai = FakeAiGateway::install()->replyJson($booking)->replyJson(copilotWaiting(['moment' => 'customer_silent', 'for' => ['value' => 1, 'unit' => 'days']], ['id' => 'a', 'type' => 'chat_close', 'config' => ['outcome' => 'no_reply']]));

    $p = ($this->ask)('Si no confirma, déjame una nota para llamar')->assertCreated()->json('proposal');

    expect($ai->requests[1]['request']->messages[2]['content'])->toContain('no puede usar ese momento')
        ->and($p['trigger_text'])->toBe('Cuando un cliente no vuelva a escribir en 1 día')->and($p['steps'][1]['label'])->toStartWith('Cierra el chat: ');
});
