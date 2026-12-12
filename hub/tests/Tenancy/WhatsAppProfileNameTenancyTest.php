<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Messaging\Jobs\FillImaginaWhatsContactNames;
use App\Domain\Messaging\Jobs\FillImaginaWhatsNames;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * El nombre de WhatsApp de Imagina Whats (0.36.3; hub/CLAUDE.md §4): llenar los nombres de un número solo toca a los
 * contactos de su espacio de trabajo, aunque otro negocio tenga a la misma persona, y solo usa la clave de ese número.
 * Lo mismo con el nombre de los contactos del negocio (0.36.4).
 */

beforeEach(function () {
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        [$account, $contact] = app(CurrentWorkspace::class)->run($ws, fn () => [
            ChannelAccount::query()->create([
                'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => "Ventas {$k}", 'status' => 'active',
                'external_id' => $k === 'a' ? '7' : '8', 'config' => ['api_key' => "iw-clave-{$k}", 'wa_account_id' => '7', 'webhook_secret' => 'sec'],
            ]),
            Contact::query()->create(['workspace_id' => $ws->id, 'phone' => '+573114445566', 'phone_bidx' => BlindIndex::phone($ws->id, '+573114445566'), 'country' => 'CO']),
        ]);
        $this->{$k} = compact('ws', 'account', 'contact');
    }
    Http::fake(['whats.test/*' => fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/api/v1/contacts/lookup'
        ? Http::response(['data' => ['id' => 44, 'phone' => '+573114445566', 'name' => 'Mamá']])
        : Http::response(['data' => [['id' => 1, 'direction' => 'in', 'from' => '+573114445566', 'sender' => 'Caro Díaz']], 'meta' => ['next_cursor' => null]])]);
});

it('los nombres de un número de Imagina Whats solo llegan a los contactos de su espacio de trabajo', function () {
    FillImaginaWhatsNames::dispatchSync($this->a['ws']->id, $this->a['account']->id);

    $name = fn (array $side) => app(CurrentWorkspace::class)->run($side['ws'], fn () => Contact::query()->find($side['contact']->id)?->first_name);
    expect($name($this->a))->toBe('Caro')->and($name($this->b))->toBeNull();
    $keys = array_map(fn (array $pair) => $pair[0]->header('Authorization')[0] ?? null, Http::recorded(fn (HttpRequest $r) => true)->all());
    expect($keys)->toBe(['Bearer iw-clave-a']);
    expect(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => $this->b['account']->refresh()->config['names_filled_at'] ?? null))->toBeNull();

    // El job de un número con el espacio de trabajo de otro no hace nada.
    FillImaginaWhatsNames::dispatchSync($this->a['ws']->id, $this->b['account']->id);
    expect($name($this->b))->toBeNull()->and(Http::recorded(fn (HttpRequest $r) => true))->toHaveCount(1);
});

it('el nombre de los contactos de un negocio solo llega a sus contactos, con su clave', function () {
    Sleep::fake();
    foreach (['a', 'b'] as $k) {
        app(CurrentWorkspace::class)->run($this->{$k}['ws'], fn () => Conversation::query()->create([
            'workspace_id' => $this->{$k}['ws']->id, 'contact_id' => $this->{$k}['contact']->id, 'channel_account_id' => $this->{$k}['account']->id, 'status' => 'open', 'last_inbound_at' => now(),
        ]));
    }

    FillImaginaWhatsContactNames::dispatchSync($this->a['ws']->id, $this->a['account']->id);
    $contact = fn (array $side) => app(CurrentWorkspace::class)->run($side['ws'], fn () => Contact::query()->find($side['contact']->id));
    expect($contact($this->a)->first_name)->toBe('Mamá')->and($contact($this->a)->name_source)->toBe(ContactName::WHATSAPP_CONTACTS)
        ->and($contact($this->b)->first_name)->toBeNull();
    $keys = array_map(fn (array $pair) => $pair[0]->header('Authorization')[0] ?? null, Http::recorded(fn (HttpRequest $r) => true)->all());
    expect($keys)->toBe(['Bearer iw-clave-a']);

    // Con el espacio de trabajo de otro, el número no se encuentra; ni el contacto de otro negocio por su ID.
    FillImaginaWhatsContactNames::dispatchSync($this->a['ws']->id, $this->b['account']->id);
    FillImaginaWhatsContactNames::dispatchSync($this->a['ws']->id, $this->a['account']->id, [$this->b['contact']->id]);
    expect($contact($this->b)->first_name)->toBeNull()->and(Http::recorded(fn (HttpRequest $r) => true))->toHaveCount(1);
});
