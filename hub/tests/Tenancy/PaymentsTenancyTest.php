<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Cobros (0.51.0, hub/CLAUDE.md §4): un negocio nunca ve ni usa las cuentas de Mercado Pago o Wompi de otro, no cobra en
 * sus chats ni en sus leads, no anula sus enlaces, y el aviso de pago de una cuenta solo puede pagar enlaces de esa cuenta,
 * consultados con su propia llave.
 */

beforeEach(function () {
    $this->mpCalls = [];
    $this->mpPayments = [];
    Http::fake(function (HttpRequest $r) {
        if (! str_starts_with($r->url(), 'https://api.mercadopago.com/')) {
            return str_starts_with($r->url(), 'http://127.0.0.1') ? null : Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]]);
        }
        $this->mpCalls[] = ['url' => $r->url(), 'auth' => $r->header('Authorization')[0] ?? null];
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/v1/payments/search') {
            return Http::response(['results' => []]);
        }
        if (str_starts_with($path, '/v1/payments/')) {
            $id = substr($path, 13);

            return isset($this->mpPayments[$id]) ? Http::response($this->mpPayments[$id]) : Http::response([], 404);
        }

        return Http::response(['id' => 'pref-'.count($this->mpCalls), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=x'], 201);
    });
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Estudio {$k}");
        [$account, $contact, $chat, $lead, $link] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = PaymentAccount::query()->create(['workspace_id' => $ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
                'is_default' => true, 'status' => 'active', 'config' => ['access_token' => "APP_USR-token-del-negocio-{$k}-1234567890"]]);
            $wa = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $wa->id, 'status' => 'open']);
            $pipeline = Pipelines::default($ws->id);
            $lead = Lead::query()->create(['workspace_id' => $ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $contact->id, 'stage' => 'new',
                'origin' => 'whatsapp', 'score' => 10, 'temperature' => 'warm', 'score_reasons' => [], 'source' => [], 'last_activity_at' => now()]);
            $link = PaymentLink::query()->create(['workspace_id' => $ws->id, 'payment_account_id' => $account->id, 'provider' => 'mercadopago',
                'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'lead_id' => $lead->id, 'kind' => 'payment', 'concept' => "Servicio {$k}",
                'amount' => '100000', 'currency' => 'COP', 'status' => 'pending', 'url' => "https://mp.test/{$k}", 'external_id' => "pref-{$k}",
                'expires_at' => now()->addDays(3), 'created_via' => 'inbox']);

            return [$account, $contact, $chat, $lead, $link];
        });
        $this->{$k} = (object) (compact('owner', 'ws', 'account', 'contact', 'chat', 'lead', 'link') + ['api' => "/api/w/{$ws->publicId()}"]);
    }
});

it('no deja ver, cambiar ni usar las cuentas de cobro de otro negocio', function () {
    $res = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/payments/accounts")->assertOk();
    expect($res->json('data.accounts'))->toHaveCount(1)
        ->and($res->json('data.accounts.0.id'))->toBe($this->b->account->publicId())
        ->and($res->json('data.stats.pending'))->toBe(1);

    $this->actingAs($this->b->owner)->patchJson("{$this->b->api}/payments/accounts/{$this->a->account->publicId()}", ['is_default' => true])->assertNotFound();
    $this->actingAs($this->b->owner)->deleteJson("{$this->b->api}/payments/accounts/{$this->a->account->publicId()}")->assertNotFound();
    $this->actingAs($this->a->owner)->getJson("{$this->b->api}/payments/accounts")->assertNotFound();
    expect(PaymentAccount::withoutWorkspaceScope()->count())->toBe(2)
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->value('status'))->toBe('pending');

    // Cobrar en el chat propio con la cuenta del otro: no existe para B.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/inbox/conversations/{$this->b->chat->publicId()}/payment-links", [
        'concept' => 'X', 'amount' => 1000, 'client_id' => (string) Str::uuid(), 'account_id' => $this->a->account->publicId(),
    ])->assertStatus(422)->assertJsonValidationErrors('account');
    expect(collect($this->mpCalls)->filter(fn ($c) => str_contains((string) $c['auth'], 'negocio-a'))->count())->toBe(0);
});

it('no cobra en los chats ni en los leads de otro negocio ni anula sus enlaces', function () {
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/inbox/conversations/{$this->a->chat->publicId()}/payment-links", [
        'concept' => 'X', 'amount' => 1000, 'client_id' => (string) Str::uuid(),
    ])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/leads/{$this->a->lead->publicId()}/payment-links", ['concept' => 'X', 'amount' => 1000])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/contacts/{$this->a->contact->publicId()}/payment-links", ['concept' => 'X', 'amount' => 1000])->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("{$this->b->api}/contacts/{$this->a->contact->publicId()}/payment-links")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/payments/links/{$this->a->link->publicId()}/cancel")->assertNotFound();

    expect($this->mpCalls)->toBe([])
        ->and(PaymentLink::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->count())->toBe(1)
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->value('status'))->toBe('pending');

    // El de B usa la llave de B.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/leads/{$this->b->lead->publicId()}/payment-links", ['concept' => 'Y', 'amount' => 2000])->assertCreated();
    expect($this->mpCalls)->toHaveCount(1)
        ->and($this->mpCalls[0]['auth'])->toContain('negocio-b');
});

it('el aviso de una cuenta solo paga enlaces de esa cuenta, consultados con su propia llave', function () {
    // Un pago que dice ser del enlace de A llega a la dirección de B.
    $this->mpPayments['555'] = ['id' => 555, 'status' => 'approved', 'transaction_amount' => 100000, 'currency_id' => 'COP',
        'external_reference' => $this->a->link->publicId(), 'date_approved' => '2026-12-10T10:00:00.000-05:00'];
    $this->postJson("/webhooks/pagos/mercadopago/{$this->b->account->publicId()}?data.id=555&type=payment", [])->assertOk();

    expect($this->mpCalls[0]['auth'])->toContain('negocio-b')
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->value('status'))->toBe('pending')
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->b->link->id)->value('status'))->toBe('pending')
        ->and(Lead::withoutWorkspaceScope()->whereKey($this->a->lead->id)->value('stage'))->toBe('new');

    // En la dirección de A, con la llave de A, paga solo el de A.
    $this->postJson("/webhooks/pagos/mercadopago/{$this->a->account->publicId()}?data.id=555&type=payment", [])->assertOk();
    expect(collect($this->mpCalls)->last()['auth'])->toContain('negocio-a')
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->value('status'))->toBe('paid')
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->b->link->id)->value('status'))->toBe('pending')
        ->and(Lead::withoutWorkspaceScope()->whereKey($this->a->lead->id)->value('stage'))->toBe('won')
        ->and(Lead::withoutWorkspaceScope()->whereKey($this->b->lead->id)->value('stage'))->toBe('new');
});

it('la revisión de los pendientes consulta cada enlace con la llave de su negocio', function () {
    $this->artisan('igr:payments:check')->assertSuccessful();
    $searches = collect($this->mpCalls)->filter(fn ($c) => str_contains($c['url'], '/v1/payments/search'));

    expect($searches)->toHaveCount(2);
    foreach (['a', 'b'] as $k) {
        $call = $searches->first(fn ($c) => str_contains($c['url'], $this->{$k}->link->publicId()));
        expect($call['auth'])->toContain("negocio-{$k}");
    }
});

it('borrar a una persona solo toca los cobros de su negocio', function () {
    app(CurrentWorkspace::class)->run($this->b->ws, fn () => app(DeleteContactData::class)->handle($this->b->ws, $this->b->contact));

    // 0.69.9: el enlace pendiente se desactiva en Mercado Pago, solo el de B y con la llave de B.
    $closed = collect($this->mpCalls)->filter(fn ($c) => str_contains($c['url'], '/checkout/preferences/'))->values();
    expect(PaymentLink::withoutWorkspaceScope()->whereKey($this->b->link->id)->first()?->contact_id)->toBeNull()
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->first()?->contact_id)->toBe($this->a->contact->id)
        ->and(PaymentLink::withoutWorkspaceScope()->whereKey($this->a->link->id)->value('status'))->toBe('pending')
        ->and($closed)->toHaveCount(1)
        ->and($closed[0]['url'])->toEndWith('/checkout/preferences/pref-b')
        ->and($closed[0]['auth'])->toContain('negocio-b');
});
