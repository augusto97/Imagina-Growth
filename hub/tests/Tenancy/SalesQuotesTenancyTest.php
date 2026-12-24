<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Las cotizaciones del panel (0.92.0, hub/CLAUDE.md §4): ni con el código de una cotización, un chat, un lead o una persona de otro negocio se ve, se
 * cambia, se manda ni se cobra nada suyo.
 */

beforeEach(function () {
    Http::fake();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        [$quote, $chat, $contact, $lead, $template] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $owner) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}"]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'window_expires_at' => now()->addDay(), 'last_inbound_at' => now()]);
            $lead = new Lead;
            $lead->forceFill(['workspace_id' => $ws->id, 'pipeline_id' => Pipelines::default($ws->id)->id, 'contact_id' => $contact->id, 'owner_id' => $owner->id, 'stage' => 'new', 'origin' => 'whatsapp',
                'source' => ['channel' => 'whatsapp'], 'score' => 10, 'temperature' => 'cold', 'score_reasons' => []])->save();
            $input = fn (string $title) => QuoteInput::from(['title' => $title, 'lines' => [['name' => "Secreto {$k}", 'quantity' => '1', 'price' => '100000']]]);
            $desk = app(QuoteDesk::class);

            return [$desk->sent($desk->create($input("Trabajo {$k}"), $contact, $chat, $lead, 'inbox', $owner->id), 'whatsapp', $owner->id), $chat, $contact, $lead, $desk->create($input("Plantilla {$k}"), null, template: true)];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'quote', 'chat', 'contact', 'lead', 'template');
    }
});

/** Todas las rutas del panel que llevan una cotización, con lo que se les manda. @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
function sqTenancyCalls(string $quote): array
{
    $id = (string) Str::uuid();
    $form = ['title' => 'Cambiada', 'lines' => [['name' => 'x', 'quantity' => '1', 'price' => '1']], 'taxes' => 'none', 'deposit_type' => 'none', 'valid_days' => 5, 'revision' => 0, 'client_id' => $id];
    $bodies = ['preview' => $form, 'compare' => $form, '' => $form, 'renew' => ['until' => now()->addDays(3)->toDateString()], 'decline' => ['reason' => 'price'], 'charge' => ['client_id' => $id],
        'payments' => ['amount' => 10, 'method' => 'cash', 'client_id' => $id], 'send' => ['way' => 'mail', 'client_id' => $id], 'remind' => ['way' => 'mail', 'client_id' => $id]];

    return collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'sales-quotes/{quote}'))
        ->flatMap(fn ($r) => array_map(fn (string $m) => [$m, '/sales-quotes/'.$quote.($tail = Str::after($r->uri(), 'sales-quotes/{quote}')), $bodies[ltrim($tail, '/')] ?? []], array_diff($r->methods(), ['HEAD'])))->values()->all();
}

it('ninguna puerta abre la cotización de otro negocio', function () {
    $b = "/api/w/{$this->b->ws->publicId()}";
    $calls = [...sqTenancyCalls($this->a->quote->publicId()), ...sqTenancyCalls($this->a->template->publicId())];
    expect(count($calls))->toBeGreaterThan(30);
    foreach ($calls as [$method, $path, $body]) {
        $this->actingAs($this->b->owner)->json($method, $b.$path, $body)->assertNotFound();
    }
    // Quien no es del negocio no llega ni a preguntar.
    foreach (sqTenancyCalls($this->a->quote->publicId()) as [$method, $path, $body]) {
        $this->actingAs($this->b->owner)->json($method, "/api/w/{$this->a->ws->publicId()}".$path, $body)->assertNotFound();
    }

    $now = SalesQuote::withoutWorkspaceScope()->findOrFail($this->a->quote->id);
    expect([$now->status, $now->title, $now->revision, $now->version])->toBe(['sent', 'Trabajo a', $this->a->quote->revision, 1])
        ->and(SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $this->a->quote->id)->pluck('kind')->all())->toBe(['created', 'sent'])
        ->and(PaymentLink::withoutWorkspaceScope()->count())->toBe(0)->and(ConversationEvent::withoutGlobalScopes()->where('workspace_id', $this->a->ws->id)->count())->toBe(0);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.') || str_contains($r->url(), 'mercadopago'));
});

it('no se cotiza a una persona, un chat ni un lead de otro negocio, ni se parte de su plantilla', function () {
    $b = "/api/w/{$this->b->ws->publicId()}/sales-quotes";
    $form = ['title' => 'x', 'lines' => [['name' => 'x', 'quantity' => '1', 'price' => '1']]];
    $as = $this->actingAs($this->b->owner);
    foreach (['contact' => $this->a->contact, 'chat' => $this->a->chat, 'lead' => $this->a->lead] as $key => $model) {
        $as->getJson("{$b}/start?{$key}={$model->publicId()}")->assertNotFound();
        $as->postJson($b, [$key => $model->publicId(), 'client_id' => (string) Str::uuid()] + $form)->assertNotFound();
        $as->postJson("{$b}/propose", [$key => $model->publicId()])->assertNotFound();
    }
    $as->postJson($b, ['contact' => $this->b->contact->publicId(), 'from' => $this->a->template->publicId(), 'client_id' => (string) Str::uuid()])->assertNotFound();
    $as->getJson("/api/w/{$this->b->ws->publicId()}/contacts/{$this->a->contact->publicId()}/sales-quotes")->assertNotFound();
    $as->postJson("/api/w/{$this->b->ws->publicId()}/sales-quotes/{$this->b->quote->publicId()}/charge", ['send' => true, 'chat' => $this->a->chat->publicId(), 'client_id' => (string) Str::uuid()])->assertNotFound();
    $as->postJson("/api/w/{$this->b->ws->publicId()}/leads/{$this->b->lead->publicId()}/payments", ['amount' => 10, 'method' => 'cash', 'quote_id' => $this->a->quote->publicId(), 'client_id' => (string) Str::uuid()])->assertNotFound();
    expect(SalesQuote::withoutWorkspaceScope()->count())->toBe(4);
});

it('la lista, las plantillas, los ajustes, la franja del chat y los resultados son de cada negocio', function () {
    $b = "/api/w/{$this->b->ws->publicId()}";
    $as = $this->actingAs($this->b->owner);
    foreach (['/sales-quotes?state=all&period=all', '/sales-quotes/templates', '/sales-quotes?state=all&q=100000', '/sales-quotes/start?contact='.$this->b->contact->publicId(), '/contacts/'.$this->b->contact->publicId().'/sales-quotes',
        '/inbox/conversations/'.$this->b->chat->publicId()] as $path) {
        expect($as->getJson($b.$path)->assertOk()->getContent())->not->toContain($this->a->quote->publicId())->not->toContain($this->a->template->publicId())->not->toContain('Trabajo a')->not->toContain('Plantilla a');
    }
    expect($as->getJson($b.'/sales-quotes?state=all')->json('totals.all.count'))->toBe(1)->and($as->getJson($b.'/services/results?days=30')->json('quotes.made'))->toBe(1);
    $as->putJson($b.'/sales-quotes/settings', ['taxes' => 'added', 'tax_rate' => 16, 'terms' => 'Las de B'])->assertOk();
    expect($this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/sales-quotes/settings")->json('settings.taxes'))->toBe('none');
});
