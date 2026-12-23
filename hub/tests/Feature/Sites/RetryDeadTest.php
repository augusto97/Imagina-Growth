<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// S22 de la auditoría 0.84: «N datos no se pudieron enviar» aconsejaba reimportar el historial, que no recupera los
// formularios ni las suscripciones. Siguen guardados en el sitio: lo que sirve es volver a enviarlos, desde aquí (plugin
// 0.1.30) o desde su WordPress.
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->url = '/api/w/'.$this->ws->publicId().'/sites/'.$this->site->publicId();
    $this->commands = [];
    Http::fake(function ($request) {
        if (! str_contains($request->url(), '/wp-json/')) {
            return null;
        }
        $this->commands[] = $request['command'];

        return Http::response(['ok' => true, 'data' => ['retried' => 3, 'pending' => 3, 'dead' => 1]]);
    });
    $this->set = fn (string $plugin) => $this->site->forceFill(['plugin_version' => $plugin, 'last_seen_at' => now(), 'last_event_at' => now(),
        'health' => ['heartbeat_at' => now()->toIso8601String(), 'outbox_pending' => 0, 'outbox_dead' => 4]])->save();
    $this->cause = fn () => collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('site.health_status.causes'))->firstWhere('key', 'outbox_dead');
});

it('con el plugin 0.1.30 se vuelven a enviar desde el panel, y el aviso baja al momento', function () {
    ($this->set)('0.1.30');
    expect(($this->cause)()['params'])->toBe(['count' => 4, 'reason' => 'button']);

    $this->actingAs($this->owner)->postJson($this->url.'/commands/outbox.retry')->assertOk()->assertJsonPath('data.retried', 3);

    expect($this->commands)->toBe(['outbox.retry'])
        ->and(($this->cause)()['params']['count'])->toBe(1)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'site.command')->count())->toBe(1);
});

it('con un plugin anterior dice dónde está el botón en WordPress y no manda una orden que no entiende', function () {
    ($this->set)('0.1.29');
    expect(($this->cause)()['params'])->toBe(['count' => 4, 'reason' => 'wordpress']);

    $this->actingAs($this->owner)->postJson($this->url.'/commands/outbox.retry')->assertUnprocessable()
        ->assertJsonPath('message', fn (string $m) => str_contains($m, '0.1.30') && str_contains($m, 'Volver a intentar los que fallaron'));
    expect($this->commands)->toBe([]);
});

it('solo lo puede hacer quien administra los sitios, y solo en su negocio', function () {
    ($this->set)('0.1.30');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, twoFactor: true);
    $this->actingAs($viewer)->postJson($this->url.'/commands/outbox.retry')->assertForbidden();

    $other = $this->userWith2fa();
    $theirs = $this->workspaceFor($other, 'Otra');
    $this->actingAs($other)->postJson('/api/w/'.$theirs->publicId().'/sites/'.$this->site->publicId().'/commands/outbox.retry')->assertNotFound();
    expect($this->commands)->toBe([]);
});
