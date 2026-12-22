<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Desconectar un canal (0.78.0): antes se ve qué deja de enviar, y después cada automatización que se quedó sin él lo dice.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->channels = "/api/w/{$this->ws->publicId()}/channels";
    $this->account = fn (string $channel) => ($this->in)(fn () => ChannelAccount::query()->where('channel', $channel)->firstOrFail());
    $this->live = function (string $name, array $steps): string {
        $nodes = [['id' => 'trigger', 'type' => 'trigger', 'config' => []]];
        $edges = [];
        foreach ($steps as $i => $step) {
            $nodes[] = ['id' => "s{$i}"] + $step;
            $edges[] = ['from' => $i === 0 ? 'trigger' : 's'.($i - 1), 'to' => "s{$i}"];
        }
        $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => $name])->assertCreated()->json('id');
        $this->actingAs($this->owner)->patchJson($this->api("/{$id}"), ['trigger' => ['type' => 'event', 'event' => 'order.paid'], 'graph' => ['nodes' => $nodes, 'edges' => $edges]])->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/publish"))->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$id}/activate"))->assertOk();

        return $id;
    };
    $this->whatsapp = ['type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_birthday']];
    $this->missing = fn () => collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->pluck('missing_channels', 'name')->all();
});

it('antes de desconectar dice qué automatizaciones y campañas dejan de enviar, y después las marca', function () {
    ($this->live)('Cumpleaños', [$this->whatsapp]);
    ($this->live)('Aviso al equipo', [['type' => 'notify_team', 'config' => ['channel' => 'email', 'message' => 'Venta nueva']]]);
    ($this->in)(function () {
        foreach (['Viernes de ofertas' => 'scheduled', 'La del mes pasado' => 'sent'] as $name => $status) {
            Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => $name, 'channel' => 'whatsapp', 'status' => $status, 'created_by' => $this->owner->id]);
        }
    });
    $wa = ($this->account)('whatsapp');

    $usage = $this->actingAs($this->owner)->getJson("{$this->channels}/{$wa->publicId()}/usage")->assertOk();
    expect(array_column($usage->json('flows'), 'name'))->toBe(['Cumpleaños'])->and(array_column($usage->json('campaigns'), 'name'))->toBe(['Viernes de ofertas'])
        ->and(($this->missing)())->toBe(['Aviso al equipo' => [], 'Cumpleaños' => []]);

    $this->actingAs($this->owner)->deleteJson("{$this->channels}/{$wa->publicId()}")->assertOk();
    expect(($this->missing)())->toBe(['Aviso al equipo' => [], 'Cumpleaños' => ['whatsapp']]);
});

it('con otro número que pueda enviar no se detiene nada, salvo lo que tiene elegido el que se va', function () {
    $second = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Soporte', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => false]));
    $main = ($this->account)('whatsapp');
    ($this->live)('Cumpleaños', [$this->whatsapp]);
    ($this->in)(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Desde Soporte', 'channel' => 'whatsapp', 'channel_account_id' => $second->id, 'status' => 'scheduled', 'created_by' => $this->owner->id]));

    expect($this->actingAs($this->owner)->getJson("{$this->channels}/{$main->publicId()}/usage")->assertOk()->json())->toBe(['flows' => [], 'campaigns' => []]);
    expect($this->actingAs($this->owner)->getJson("{$this->channels}/{$second->publicId()}/usage")->assertOk()->json('campaigns.0.name'))->toBe('Desde Soporte');
});

it('solo lo ve quien administra el negocio, y no el canal de otro', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro');
    $foreign = app(CurrentWorkspace::class)->run($other, fn () => ChannelAccount::query()->create(['workspace_id' => $other->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ajeno', 'status' => 'active']));
    $this->actingAs($this->owner)->getJson("{$this->channels}/{$foreign->publicId()}/usage")->assertNotFound();
});
