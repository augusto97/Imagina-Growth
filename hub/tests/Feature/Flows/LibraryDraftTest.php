<?php

use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * Una automatización de la biblioteca como borrador para revisar (0.89.0, «Dejar todo listo para mi oficio»): nada se manda a
 * Meta, nada se activa y no toca las que el negocio ya tiene.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->ws->forceFill(['vertical' => 'health', 'country' => 'CO'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = fn (string $channel, string $provider, array $config = []) => ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel, 'status' => 'active', 'is_default' => true,
        'external_id' => $provider.'-1', 'config' => $config,
    ]));
    $this->draft = fn (string $key) => ($this->in)(fn () => app(CreateFlowFromLibrary::class)->draft($key, $this->owner->id));
    $this->steps = fn (Flow $flow) => array_column(($this->in)(fn () => $flow->draftVersion())->graph['nodes'], 'type');
});

it('con el número oficial conectado queda en borrador y no manda nada a Meta', function () {
    ($this->account)('whatsapp', 'meta_cloud', ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba']);
    $made = ($this->draft)('quote_followup');

    expect($made['existing'])->toBeFalse()->and($made['activated'])->toBeFalse()->and($made['waiting'])->toBeFalse()
        ->and($made['flow']->status)->toBe('draft')->and($made['flow']->current_version_id)->toBeNull()
        ->and(($this->steps)($made['flow']))->toContain('send_whatsapp')
        // El texto queda guardado para revisarlo y enviarlo desde la automatización.
        ->and(($this->in)(fn () => Template::query()->where('library_key', 'wa_quote_followup_1')->sole())->status)->toBe('draft')
        ->and(($this->in)(fn () => WaTemplate::query()->count()))->toBe(0);
    Http::assertNothingSent();
});

it('sin ningún canal conectado conserva los mensajes de WhatsApp: el oficio se elige antes de conectar el número', function () {
    $made = ($this->draft)('no_show_recovery');
    expect(($this->steps)($made['flow']))->toContain('send_whatsapp')->not->toContain('send_email');
    Http::assertNothingSent();

    // La de la biblioteca de siempre no cambia: sin WhatsApp sale por correo.
    $usual = ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('appointment_confirmation', false, $this->owner->id));
    expect(($this->steps)($usual['flow']))->toContain('send_email')->not->toContain('send_whatsapp');
});

it('si solo tiene correo, sale por correo', function () {
    ($this->account)('email', 'ses');
    expect(($this->steps)(($this->draft)('no_show_recovery')['flow']))->toContain('send_email')->not->toContain('send_whatsapp');
});

it('no cambia la automatización parecida que ya tiene y la segunda vez devuelve la misma', function () {
    $lead = ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('service_lead', false, $this->owner->id))['flow'];
    $before = $lead->fresh()->getAttributes();
    $made = ($this->draft)('property_interest');

    expect($lead->fresh()->getAttributes())->toBe($before)
        ->and($made['flow']->exclusions)->toBe([$lead->id])
        ->and(($this->draft)('property_interest'))->toMatchArray(['existing' => true, 'activated' => false])
        ->and(($this->in)(fn () => Flow::query()->where('template_key', 'property_interest')->count()))->toBe(1);
});
