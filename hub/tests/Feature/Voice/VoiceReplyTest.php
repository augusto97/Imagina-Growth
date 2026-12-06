<?php

declare(strict_types=1);

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * La respuesta del agente en nota de voz (0.24.0, docs/diseno/voz.md §2 «Bandeja» y §3.3): la bandeja la muestra con lo
 * que dijo y cuánto dura, o dice por qué salió por escrito.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 15:00:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->chat = "{$this->api}/inbox/conversations/{$this->conversation->publicId()}";
});

/** @param array<string, mixed> $payload */
function voiceMessage($test, string $direction, array $payload): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => $payload, 'conversation_id' => $test->conversation->id,
    ]));
}

it('la bandeja muestra lo que dijo la voz y por qué una respuesta salió por escrito', function () {
    voiceMessage($this, 'in', ['type' => 'audio', 'voice' => ['spoken' => 'no se muestra en un entrante']]);
    $spoken = voiceMessage($this, 'out', ['type' => 'audio', 'voice' => ['text' => 'Claro, cuesta $85.000.', 'spoken' => 'Claro, cuesta ochenta y cinco mil pesos.', 'voice' => 'aldo', 'seconds' => 2.437]]);
    $written = voiceMessage($this, 'out', ['type' => 'text', 'text' => 'Claro, cuesta $85.000.', 'voice_failed' => 'timeout']);
    $plain = voiceMessage($this, 'out', ['type' => 'text', 'text' => 'Hola']);

    $messages = collect($this->actingAs($this->owner)->getJson($this->chat)->assertOk()->json('messages'))->keyBy('id');

    expect($messages[$spoken->publicId()]['voice'])->toBe(['spoken' => 'Claro, cuesta ochenta y cinco mil pesos.', 'voice' => 'aldo', 'seconds' => 2.4])
        ->and($messages[$spoken->publicId()]['voice_failed'])->toBeNull()
        ->and($messages[$written->publicId()]['voice'])->toBeNull()
        ->and($messages[$written->publicId()]['voice_failed'])->toBe('timeout')
        ->and($messages[$plain->publicId()]['voice'])->toBeNull()
        ->and($messages[$plain->publicId()]['voice_failed'])->toBeNull()
        ->and($messages->firstWhere('direction', 'in')['voice'])->toBeNull();
});
