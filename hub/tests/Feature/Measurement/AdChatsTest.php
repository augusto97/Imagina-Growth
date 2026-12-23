<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Queries\AdChatsReport;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Del anuncio al chat y a la venta (0.29.0, revisión de módulos R4): el chat que llega de un anuncio queda contado con
 * su anuncio, y la pantalla de anuncios da por campaña y por anuncio el gasto, los chats, las ventas de esos chats (la
 * regla de MoneyGenerated, dentro de la ventana de atribución) y el retorno.
 */

uses(MessagingFixtures::class, MeasurementFixtures::class);

function adChatsWebhook($test, array $referral, string $id): void
{
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [array_filter(['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text',
            'text' => ['body' => 'Hola, vi el anuncio'], 'referral' => $referral ?: null])],
    ]]]]]];
    $body = (string) json_encode($payload);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

it('cuenta el chat que llega de un anuncio de WhatsApp con su anuncio, una sola vez', function () {
    $this->setUpMessaging();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OK']]])]);

    adChatsWebhook($this, ['source_type' => 'ad', 'source_id' => '120208', 'ctwa_clid' => 'ARAkLkA8'], 'wamid.AD1');
    adChatsWebhook($this, ['source_type' => 'ad', 'source_id' => '120208', 'ctwa_clid' => 'ARAkLkA8'], 'wamid.AD1');
    adChatsWebhook($this, [], 'wamid.PLAIN');

    app(CurrentWorkspace::class)->run($this->ws, function () {
        $rows = AdChatArrival::query()->get();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->ad_id)->toBe('120208')
            ->and($rows[0]->has_click_id)->toBeTrue()
            ->and($rows[0]->channel)->toBe('whatsapp')
            ->and($rows[0]->conversation_id)->not->toBeNull()
            ->and($rows[0]->contact_id)->toBe($this->contact->id);
        $message = Message::query()->where('provider_message_id', 'wamid.AD1')->firstOrFail();
        expect($message->payload['referral_id'])->toBe('120208');
    });
});

it('cuenta los chats de anuncios de antes con el comando, sin repetir', function () {
    $this->setUpMessaging();
    $old = app(CurrentWorkspace::class)->run($this->ws, function () {
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => 'Hola', 'ctwa_clid' => 'ARAk', 'referral_source' => 'ad'], 'queued_at' => now()->subDays(3)])->save();

        return $m;
    });

    Artisan::call('igr:ads:chat-arrivals', ['--days' => 30]);
    Artisan::call('igr:ads:chat-arrivals', ['--days' => 30]);

    app(CurrentWorkspace::class)->run($this->ws, function () use ($old) {
        expect(AdChatArrival::query()->count())->toBe(1)
            ->and(AdChatArrival::query()->value('message_id'))->toBe($old->id)
            ->and(AdChatArrival::query()->value('ad_id'))->toBeNull();
    });
});

it('la primera noche cuenta solos los chats de antes de cada negocio y después no repite el trabajo', function () {
    $this->setUpMessaging();
    $this->ws->forceFill(['settings' => ['otro' => 'se queda']])->save();
    $message = fn (string $clid) => app(CurrentWorkspace::class)->run($this->ws, fn () => (new Message)->forceFill(['workspace_id' => $this->ws->id,
        'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'in',
        'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola', 'ctwa_clid' => $clid, 'referral_source' => 'ad']])->save());
    $message('ARA1');

    Artisan::call('igr:ads:chat-arrivals', ['--pending' => true]);
    $this->ws->refresh();
    expect($this->ws->setting('ad_chats_counted_at'))->not->toBeNull()->and($this->ws->setting('otro'))->toBe('se queda');

    // Un mensaje viejo que no pasó por el registro en vivo ya no se cuenta en la noche siguiente: el trabajo se hizo una vez.
    $message('ARA2');
    Artisan::call('igr:ads:chat-arrivals', ['--pending' => true]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => expect(AdChatArrival::query()->count())->toBe(1));

    // El programador lo corre cada noche.
    $events = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);
    expect($events->contains(fn (string $c) => str_contains($c, 'igr:ads:chat-arrivals --pending')))->toBeTrue();
});

it('sin la cuenta de anuncios conectada, el anuncio se llama con el título que la persona vio (0.80.0)', function () {
    $this->setUpMessaging();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OK']]])]);
    adChatsWebhook($this, ['source_type' => 'ad', 'source_id' => '120208', 'ctwa_clid' => 'A1', 'headline' => 'Consulta sin costo', 'body' => 'Escríbenos'], 'wamid.T1');
    adChatsWebhook($this, ['source_type' => 'ad', 'source_id' => '120209', 'ctwa_clid' => 'A2'], 'wamid.T2');

    $report = app(CurrentWorkspace::class)->run($this->ws, fn () => app(AdChatsReport::class)->handle($this->ws, CarbonImmutable::now()->subDays(7), CarbonImmutable::now()->addHour()));
    $names = collect($report['campaigns'][0]['ads'])->pluck('name', 'id')->all();
    expect($names['120208'])->toBe('Consulta sin costo')->and($names['120209'])->toBeNull();

    // El nombre que da la cuenta publicitaria manda.
    app(CurrentWorkspace::class)->run($this->ws, fn () => DB::table('ad_spend_daily')->insert(['workspace_id' => $this->ws->id, 'platform' => 'meta', 'date' => now()->toDateString(),
        'campaign_id' => 'c1', 'campaign_name' => 'Campaña', 'ad_id' => '120208', 'ad_name' => 'Video 1', 'currency' => 'COP', 'spend' => 1000]));
    $report = app(CurrentWorkspace::class)->run($this->ws, fn () => app(AdChatsReport::class)->handle($this->ws, CarbonImmutable::now()->subDays(7), CarbonImmutable::now()->addHour()));
    expect(collect($report['campaigns'])->flatMap(fn ($c) => $c['ads'])->pluck('name', 'id')->all()['120208'])->toBe('Video 1');
});

describe('la tabla del anuncio a la venta', function () {
    beforeEach(function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner);
        $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        $ws = $this->ws;
        $this->meta = $this->coveredMeta($ws);
        [$this->account, $people] = app(CurrentWorkspace::class)->run($ws, fn () => [
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]),
            collect(['ana', 'beto', 'caro', 'dani', 'eva'])->mapWithKeys(fn ($n) => [$n => Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => ucfirst($n)])]),
        ]);
        $this->people = $people;
        $arrive = fn (string $who, ?string $ad, string $at) => DB::table('ad_chat_arrivals')->insert(['workspace_id' => $ws->id, 'contact_id' => $people[$who]->id,
            'conversation_id' => 'CV'.strtoupper($who), 'message_id' => strtoupper((string) Str::ulid()), 'channel' => 'whatsapp', 'platform' => 'meta',
            'source_type' => 'ad', 'ad_id' => $ad, 'has_click_id' => true, 'arrived_at' => $at]);
        // Ana y Beto del anuncio 1, Caro del 2, Dani de uno que no se sabe y Eva del 1, pero hace más de la ventana.
        $arrive('ana', 'AD1', '2026-12-10 14:00:00');
        $arrive('beto', 'AD1', '2026-12-11 14:00:00');
        $arrive('caro', 'AD2', '2026-12-12 14:00:00');
        $arrive('dani', null, '2026-12-12 15:00:00');
        $arrive('eva', 'AD1', '2026-11-10 14:00:00');

        $spend = fn (string $campaign, string $name, string $ad, ?string $adName, string $date, float $amount, string $currency = 'COP', string $platform = 'meta') => DB::table('ad_spend_daily')->insert([
            'workspace_id' => $ws->id, 'platform' => $platform, 'date' => $date, 'campaign_id' => $campaign, 'campaign_name' => $name, 'adset_id' => 'S',
            'ad_id' => $ad, 'ad_name' => $adName, 'spend' => $amount, 'currency' => $currency, 'impressions' => 100, 'clicks' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $spend('C1', 'Navidad', 'AD1', 'Video del sofá', '2026-12-10', 100000);
        $spend('C1', 'Navidad', 'AD1', 'Video del sofá', '2026-12-11', 50000);
        $spend('C1', 'Navidad', 'AD2', 'Foto de la mesa', '2026-12-12', 80000);
        $spend('C2', 'Remarketing', 'AD3', null, '2026-12-12', 10, 'USD');
        $spend('G1', 'Búsqueda', 'GAD', null, '2026-12-12', 999999, 'COP', 'google');
        ExchangeRates::store('2026-12-01', ['COP' => 4000.0], 'test');

        $team = function (string $who, string $at) use ($ws, $people): string {
            $id = strtoupper((string) Str::ulid());
            DB::table('messages')->insert(['id' => $id, 'workspace_id' => $ws->id, 'contact_id' => $people[$who]->id, 'channel_account_id' => $this->account->id,
                'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered',
                'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

            return $id;
        };
        $order = fn (string $who, float $total, string $paidAt, array $cols) => DB::table('orders')->insert($cols + ['id' => strtoupper((string) Str::ulid()),
            'workspace_id' => $ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999), 'contact_id' => $people[$who]->id,
            'status' => 'processing', 'is_paid' => true, 'paid_at' => $paidAt, 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
            'created_at' => $paidAt, 'updated_at' => $paidAt]);
        $order('ana', 300000, '2026-12-11 16:00:00', ['attributed_message_id' => $team('ana', '2026-12-11 15:00:00')]);
        $order('ana', 70000, '2026-12-09 16:00:00', ['attributed_message_id' => $team('ana', '2026-12-09 15:00:00')]); // antes del anuncio
        $order('caro', 90000, '2026-12-13 16:00:00', ['attributed_message_id' => $team('caro', '2026-12-13 15:00:00')]);
        $order('beto', 120000, '2026-12-12 16:00:00', ['attributed_campaign_id' => 'CMPX']); // no es del chat
        $order('dani', 50000, '2026-12-13 16:00:00', ['attributed_message_id' => $team('dani', '2026-12-13 15:00:00')]);
        $order('eva', 60000, '2026-12-12 16:00:00', ['attributed_message_id' => $team('eva', '2026-12-12 15:00:00')]); // fuera de la ventana
    });

    afterEach(fn () => CarbonImmutable::setTestNow());

    it('da por campaña y por anuncio el gasto, los chats, las ventas y el retorno', function () {
        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();

        expect($res->json('currency'))->toBe('COP')
            ->and($res->json('window_days'))->toBe(5)
            ->and($res->json('has_spend'))->toBeTrue()
            ->and($res->json('missing_rate'))->toBeFalse()
            // Un gasto venía en dólares: la nota cita la tasa y la fuente (revisión 2026-12).
            ->and($res->json('fx.currency'))->toBe('COP')->and($res->json('fx.fx.rate'))->toEqual(4000)
            ->and($res->json('fx.attribution_url'))->toBe(config('igr.fx.attribution_url'))
            ->and($res->json('totals'))->toBe(['spend' => '270000.00', 'chats' => 4, 'sales' => ['revenue' => '440000.00', 'orders' => 3], 'return' => 1.63])
            ->and($res->json('unidentified'))->toBe(['chats' => 1, 'sales' => ['revenue' => '50000.00', 'orders' => 1]]);

        $campaigns = $res->json('campaigns');
        expect($campaigns)->toHaveCount(2)
            ->and($campaigns[0])->toMatchArray(['id' => 'C1', 'name' => 'Navidad', 'spend' => '230000.00', 'chats' => 3, 'sales' => ['revenue' => '390000.00', 'orders' => 2], 'return' => 1.7])
            ->and($campaigns[0]['ads'])->toBe([
                ['id' => 'AD1', 'name' => 'Video del sofá', 'spend' => '150000.00', 'chats' => 2, 'sales' => ['revenue' => '300000.00', 'orders' => 1], 'return' => 2],
                ['id' => 'AD2', 'name' => 'Foto de la mesa', 'spend' => '80000.00', 'chats' => 1, 'sales' => ['revenue' => '90000.00', 'orders' => 1], 'return' => 1.13],
            ])
            // El gasto en dólares pasa a pesos con la tasa del día; la campaña de Google no está (no trae chats).
            ->and($campaigns[1])->toMatchArray(['id' => 'C2', 'name' => 'Remarketing', 'spend' => '40000.00', 'chats' => 0, 'return' => 0.0]);
    });

    it('quien llegó por dos anuncios cuenta una vez en su campaña y en el total (0.84.0)', function () {
        // Ana, que ya llegó por el anuncio 1, vuelve a escribir en el mismo chat desde el anuncio 2 y desde el 3, de otra campaña.
        foreach (['AD2', 'AD3'] as $ad) {
            DB::table('ad_chat_arrivals')->insert(['workspace_id' => $this->ws->id, 'contact_id' => $this->people['ana']->id, 'conversation_id' => 'CVANA',
                'message_id' => strtoupper((string) Str::ulid()), 'channel' => 'whatsapp', 'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => $ad,
                'has_click_id' => true, 'arrived_at' => '2026-12-13 14:00:00']);
        }
        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();
        $navidad = collect($res->json('campaigns'))->firstWhere('id', 'C1');

        // Los chats son cuatro (Ana, Beto, Caro y Dani), aunque en las filas de los anuncios Ana salga tres veces.
        expect($res->json('totals.chats'))->toBe(4)->and($navidad['chats'])->toBe(3)
            ->and(collect($navidad['ads'])->pluck('chats', 'id')->all())->toEqual(['AD1' => 2, 'AD2' => 2])
            ->and(collect($res->json('campaigns'))->firstWhere('id', 'C2')['chats'])->toBe(1);
    });

    it('dice cuántas campañas hay si no caben todas (0.84.0)', function () {
        $rows = [];
        for ($i = 1; $i <= AdChatsReport::MAX_CAMPAIGNS; $i++) {
            $rows[] = ['workspace_id' => $this->ws->id, 'platform' => 'meta', 'date' => '2026-12-12', 'campaign_id' => 'X'.$i, 'campaign_name' => 'Campaña '.$i, 'adset_id' => 'S',
                'ad_id' => 'XA'.$i, 'spend' => 1000, 'currency' => 'COP', 'impressions' => 1, 'clicks' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('ad_spend_daily')->insert($rows);
        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();

        expect($res->json('campaigns'))->toHaveCount(AdChatsReport::MAX_CAMPAIGNS)->and($res->json('campaigns.0.id'))->toBe('C1')
            ->and($res->json('campaigns_total'))->toBe(AdChatsReport::MAX_CAMPAIGNS + 2);
    });

    it('cada venta de la tabla es una venta desde conversaciones de MoneyGenerated', function () {
        $tz = 'America/Bogota';
        $to = CarbonImmutable::now($tz)->startOfDay()->addDay();
        $from = $to->subDays(30);
        $all = app(MoneyGenerated::class)->fromConversations($this->ws, $from, $to);
        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();

        // 570.000 en conversaciones: la tabla toma solo las de quienes llegaron de un anuncio dentro de la ventana.
        expect($all['total'])->toBe('570000.00')
            ->and((float) $res->json('totals.sales.revenue'))->toBeLessThan((float) $all['total']);
    });

    it('un anuncio con chats sin gasto en el periodo toma su campaña de lo importado antes', function () {
        DB::table('ad_spend_daily')->where('workspace_id', $this->ws->id)->where('ad_id', 'AD2')->update(['date' => '2026-10-01']);

        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();
        $ad2 = collect($res->json('campaigns.0.ads'))->firstWhere('id', 'AD2');

        expect($ad2)->toMatchArray(['name' => 'Foto de la mesa', 'spend' => '0.00', 'chats' => 1, 'return' => null]);
    });

    it('sin gasto en otra moneda no hay nota de la tasa (revisión 2026-12)', function () {
        DB::table('ad_spend_daily')->where('workspace_id', $this->ws->id)->where('currency', 'USD')->delete();

        $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertOk();
        expect($res->json('has_spend'))->toBeTrue()->and($res->json('fx'))->toBeNull();
    });

    it('pide ver los tableros', function () {
        $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
        $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/measurement/ad-chats")->assertForbidden();
    });
});
