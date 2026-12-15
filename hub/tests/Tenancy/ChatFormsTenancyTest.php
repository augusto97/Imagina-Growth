<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Forms\Support\ChatFormReplies;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * Formularios de WhatsApp en el chat (0.52.0, hub/CLAUDE.md §4): nunca se manda uno en el chat de otro espacio de
 * trabajo, ni con un servicio, un cotizador o unas preguntas ajenas, cada número publica en su propia cuenta de WhatsApp
 * Business y la respuesta con el token de un envío ajeno no se aplica.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 21:30:00', 'America/Bogota'));
    $this->published = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/flows')) {
            $this->published[] = $path;

            return Http::response(['id' => (string) (900 + count($this->published)), 'success' => true]);
        }

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $service = bookingService($ws, ['name' => "Servicio {$k}"]);
        bookingHours($ws);
        [$contact, $chat] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "400{$k}",
                'config' => ['waba_id' => "waba{$k}", 'phone_number_id' => "400{$k}", 'access_token' => "token-{$k}"]]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567',
                'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567'), 'country' => 'CO']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'ai_mode' => 'off', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]);

            return [$contact, $chat];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'service', 'contact', 'chat');
    }
});

it('no manda formularios en chats ajenos ni con servicios ajenos', function () {
    $a = "/api/w/{$this->a->ws->publicId()}/inbox/conversations";
    $b = "/api/w/{$this->b->ws->publicId()}/inbox/conversations";

    // El chat de A por la ruta de B, y quien no es miembro de A.
    $this->actingAs($this->b->owner)->getJson("{$b}/{$this->a->chat->publicId()}/forms")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->a->chat->publicId()}/forms", ['kind' => 'booking', 'source_id' => $this->a->service->publicId()])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$a}/{$this->a->chat->publicId()}/forms", ['kind' => 'booking', 'source_id' => $this->a->service->publicId()])->assertNotFound();
    // El servicio de A desde el chat de B.
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->b->chat->publicId()}/forms", ['kind' => 'booking', 'source_id' => $this->a->service->publicId()])
        ->assertStatus(422)->assertJsonPath('reason', 'source');
    // Las opciones de B solo traen lo de B.
    expect($this->actingAs($this->b->owner)->getJson("{$b}/{$this->b->chat->publicId()}/forms")->json('data.kinds.0.sources'))
        ->toBe([['id' => $this->b->service->publicId(), 'name' => 'Servicio b']]);
    expect($this->published)->toBe([])->and(ChatFormSend::withoutGlobalScopes()->count())->toBe(0);

    // Cada uno publica en su propia cuenta de WhatsApp Business: el formulario de A no se reutiliza en B.
    $this->actingAs($this->a->owner)->postJson("{$a}/{$this->a->chat->publicId()}/forms", ['kind' => 'booking', 'source_id' => $this->a->service->publicId()])->assertOk();
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->b->chat->publicId()}/forms", ['kind' => 'booking', 'source_id' => $this->b->service->publicId()])->assertOk();
    expect($this->published)->toHaveCount(2)
        ->and($this->published[0])->toEndWith('/wabaa/flows')->and($this->published[1])->toEndWith('/wabab/flows')
        ->and(WaForm::withoutGlobalScopes()->where('workspace_id', $this->a->ws->id)->count())->toBe(1)
        ->and(WaForm::withoutGlobalScopes()->where('workspace_id', $this->b->ws->id)->count())->toBe(1)
        ->and(ChatFormSend::withoutGlobalScopes()->where('workspace_id', $this->b->ws->id)->sole()->source_id)->toBe($this->b->service->id);
    expect(BookingService::withoutGlobalScopes()->where('workspace_id', $this->a->ws->id)->count())->toBe(1);
});

it('la respuesta con el token de un envío de otro espacio de trabajo no se aplica', function () {
    $this->actingAs($this->a->owner)->postJson("/api/w/{$this->a->ws->publicId()}/inbox/conversations/{$this->a->chat->publicId()}/forms",
        ['kind' => 'booking', 'source_id' => $this->a->service->publicId()])->assertOk();
    $send = ChatFormSend::withoutGlobalScopes()->sole();
    $slot = (string) ((array) $send->data)['slots'][0];

    $foreign = app(CurrentWorkspace::class)->run($this->b->ws, fn () => ChatFormReplies::translate($this->b->ws, $this->b->contact, ['flow_token' => $send->publicId(), 'slot' => $slot]));
    expect($foreign['payload'])->toBeNull()->and($foreign['form'])->toBeNull();

    $own = app(CurrentWorkspace::class)->run($this->a->ws, fn () => ChatFormReplies::translate($this->a->ws, $this->a->contact, ['flow_token' => $send->publicId(), 'slot' => $slot]));
    expect($own['payload'])->not->toBeNull()->and($own['form']['send'])->toBe($send->publicId());
});
