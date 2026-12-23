<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\SiteToken;
use App\Domain\Loyalty\Contracts\MeSection;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/LoyaltyFixtures.php';

/*
 * «Mis recompensas» y el programa en la tienda (api-connector.md §8.3): datos
 * de la persona solo con un igrUser.token válido; canje por cupón o saldo;
 * puntos a ganar y página del programa, públicos y en caché.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    loyaltyFakeSite();
    $this->program = loyaltyProgram($this->ws);
    $this->tiers = loyaltyTiers($this->ws, $this->program);
    $this->reward = loyaltyReward($this->ws, $this->program);
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '300', 'coupons' => []])])]);
    $this->runWorker();
    $this->contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
    loyaltyIn($this->ws, function ($ledger) {
        $ledger->earnPoints($this->contact->id, 700, 'campaign', 'bono');
        $ledger->creditWallet($this->contact->id, '35000', 'manual', 'regalo');
    });
    $this->token = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);
});

function loyaltyPost($test, string $path, array $body): TestResponse
{
    return $test->call('POST', "/p/{$test->site->public_key}/{$path}", [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co'], json_encode($body));
}

it('dice cuánto falta para el siguiente nivel y, a quien no tiene ninguno, para el primero (0.81.0)', function () {
    $tier = fn () => $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}", ['Origin' => 'https://tienda.co'])->assertOk()->json('tier');
    expect($tier()['missing'])->toBe('Te faltan $218.000 en compras para llegar a Plata.');   // 282.000 de 500.000

    // Todos los niveles piden más de lo que ha comprado: todavía no tiene nivel.
    loyaltyIn($this->ws, function () {
        LoyaltyTier::query()->orderBy('rank')->firstOrFail()->forceFill(['threshold_type' => 'orders_12m', 'threshold' => 3])->save();
        $this->contact->forceFill(['tier_id' => null])->save();
    });
    expect($tier())->toMatchArray(['name' => null, 'next_name' => 'Bronce', 'missing' => 'Te faltan 2 pedidos para llegar a Bronce.', 'progress_pct' => 33]);
    loyaltyIn($this->ws, fn () => LoyaltyTier::query()->orderBy('rank')->firstOrFail()->forceFill(['threshold_type' => 'points_12m', 'threshold' => 1971])->save());
    expect($tier()['missing'])->toBe('Te faltan 1.271 Puntos Pintor para llegar a Bronce.');
});

it('responde Mis recompensas solo con un token válido', function () {
    $res = $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}", ['Origin' => 'https://tienda.co'])->assertOk();
    expect($res->json('points.balance'))->toBe(700)->and($res->json('points.pending'))->toBe(270)
        ->and($res->json('points.currency_name'))->toBe('Puntos Pintor')
        ->and($res->json('tier.name'))->toBe('Bronce')->and($res->json('tier.next_name'))->toBe('Plata')
        ->and($res->json('tier.progress_pct'))->toBe(56)                       // 282.000 de 500.000
        ->and($res->json('wallet'))->toBe(['balance' => '35000.00', 'currency' => 'COP'])
        ->and($res->json('rewards.0.name'))->toBe('$20.000 de descuento')->and($res->json('rewards.0.affordable'))->toBeTrue()
        ->and($res->json('program.active'))->toBeTrue();
    expect($res->headers->get('Cache-Control'))->toContain('no-store')->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');

    $expired = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() - 10]);
    [$other] = $this->connectedSite($this->ws, 'otra.co');
    $foreign = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $other->publicId(), 'exp' => time() + 3600]);
    foreach (['', 'basura', $expired, $foreign, $this->token.'x'] as $bad) {
        $res = $this->getJson("/p/{$this->site->public_key}/me?token=".urlencode($bad))->assertStatus(401);
        expect($res->json())->not->toHaveKey('points')->not->toHaveKey('wallet');
    }
    $this->getJson('/p/pk_'.str_repeat('0', 32).'/me?token='.$this->token)->assertNotFound();
});

it('trae los últimos movimientos en palabras y las formas de ganar (W6)', function () {
    $res = $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->assertOk();
    // La compra queda pendiente y el bono confirmado; el saldo a favor no es un movimiento de puntos.
    expect($res->json('history'))->toHaveCount(2)
        ->and($res->json('history.0'))->toMatchArray(['points' => 700, 'label' => 'Puntos extra', 'state' => 'confirmed'])
        ->and($res->json('history.1'))->toMatchArray(['points' => 270, 'label' => 'Tu compra', 'state' => 'pending'])
        ->and($res->json('history.1.date'))->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($res->json('ways_to_earn.0'))->toBe('Gana 1 Punto Pintor por cada $1.000 en tus compras.');

    // Al confirmarse, la compra sigue siendo una sola línea; si se anula, queda «reversed».
    $order = loyaltyIn($this->ws, fn () => LedgerEntry::query()->where('reason', 'order')->firstOrFail());
    loyaltyIn($this->ws, fn ($ledger) => $ledger->settle((string) $order->ref_type, (string) $order->ref_id, true));
    $res = $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->assertOk();
    expect($res->json('history'))->toHaveCount(2)->and($res->json('history.1'))->toMatchArray(['points' => 270, 'state' => 'confirmed']);

    // Con el programa en pausa no hay formas de ganar.
    $this->program->forceFill(['status' => 'paused'])->save();
    loyaltyIn($this->ws, fn () => app(DatabaseLoyaltyLedger::class)->forgetProgram());
    expect($this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->json('ways_to_earn'))->toBe([]);
});

it('una cuenta que aún no está en el hub ve el programa en cero', function () {
    $token = SiteToken::sign($this->secret, ['ref' => 'wc:555', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);
    $res = $this->getJson("/p/{$this->site->public_key}/me?token={$token}")->assertOk();
    expect($res->json('points.balance'))->toBe(0)->and($res->json('wallet.balance'))->toBe('0.00')->and($res->json('rewards.0.affordable'))->toBeFalse()
        ->and($res->json('history'))->toBe([])->and($res->json('ways_to_earn'))->not->toBe([]);
});

it('dice lo que da cada recompensa en palabras y su compra mínima (0.56.0, canje en el checkout)', function () {
    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '88',
        'type' => 'simple', 'name' => 'Camiseta', 'permalink' => 'https://tienda.co/p/88', 'price' => '30000.00', 'currency' => 'COP', 'stock_status' => 'instock',
        'status' => 'publish', 'content_hash' => md5('88'), 'created_at' => now(), 'updated_at' => now()]);
    loyaltyReward($this->ws, $this->program, ['name' => 'Diez por ciento', 'kind' => 'coupon_percent', 'points_cost' => 600, 'value' => '10.00', 'config' => ['min_order' => '50000.00']]);
    loyaltyReward($this->ws, $this->program, ['name' => 'Envío', 'kind' => 'free_shipping', 'points_cost' => 700, 'value' => '0.00']);
    loyaltyReward($this->ws, $this->program, ['name' => 'Regalo', 'kind' => 'free_product', 'points_cost' => 800, 'value' => '0.00', 'config' => ['product_id' => '88']]);
    loyaltyReward($this->ws, $this->program, ['name' => 'Saldo', 'kind' => 'wallet', 'points_cost' => 900, 'value' => '10000.00']);

    $rewards = collect($this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->assertOk()->json('rewards'))->keyBy('name');
    expect($rewards['$20.000 de descuento'])->toMatchArray(['label' => '$20.000 de descuento', 'min_order' => null])
        ->and($rewards['Diez por ciento'])->toMatchArray(['label' => '10 % de descuento', 'min_order' => '$50.000'])
        ->and($rewards['Envío'])->toMatchArray(['label' => 'Envío gratis', 'min_order' => null])
        ->and($rewards['Regalo'])->toMatchArray(['label' => 'Camiseta gratis'])
        ->and($rewards['Saldo'])->toMatchArray(['label' => '$10.000 de saldo a favor']);
});

it('la configuración del sitio enciende el canje en el checkout solo con recompensas que no son de saldo', function () {
    $config = fn () => $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk()->json('onsite.points_checkout');
    expect($config())->toBeTrue();
    loyaltyIn($this->ws, fn () => $this->reward->forceFill(['kind' => 'wallet'])->save());
    expect($config())->toBeFalse();
    loyaltyIn($this->ws, fn () => $this->reward->forceFill(['kind' => 'coupon_fixed', 'status' => 'archived'])->save());
    expect($config())->toBeFalse();
    loyaltyIn($this->ws, fn () => $this->reward->forceFill(['status' => 'active'])->save());
    loyaltyIn($this->ws, fn () => $this->program->forceFill(['status' => 'paused'])->save());
    expect($config())->toBeFalse();
});

it('otros módulos agregan su sección sin tocar el controlador', function () {
    app()->bind('test.me_section', fn () => new class implements MeSection
    {
        public function key(): string
        {
            return 'referral';
        }

        public function forContact(Site $site, ?Contact $contact): ?array
        {
            return ['code' => 'ANA7K2', 'contact' => $contact?->publicId()];
        }
    });
    app()->tag(['test.me_section'], MeSection::TAG);
    $res = $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->assertOk();
    expect($res->json('referral'))->toBe(['code' => 'ANA7K2', 'contact' => $this->contact->publicId()]);
});

it('canjea puntos por un cupón único y emite points.redeemed', function () {
    $res = loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->reward->publicId()])->assertOk();
    expect($res->json('coupon.code'))->toStartWith('PUNTOS-')->and($res->json('coupon.description'))->toBe('$20.000 de descuento')
        ->and($res->json('balance'))->toBe(200)->and($res->json('coupon.expires_at'))->not->toBeNull();
    Http::assertSent(fn (Request $r) => ($r->data()['command'] ?? null) === 'coupon.create' && $r->data()['args']['kind'] === 'fixed_cart' && $r->data()['args']['amount'] === '20000.00');
    $rows = $this->chRows($this->ws, "SELECT JSONExtractString(toJSONString(properties), 'coupon_code') AS c, JSONExtractInt(toJSONString(properties), 'points') AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'points.redeemed'");
    expect($rows)->toBe([['c' => $res->json('coupon.code'), 'p' => 500]]);

    // Con ese cupón sin usar, canjear otra vez lo devuelve (0.84.0, MyCouponsTest); usado, ya no alcanza para otro.
    DB::table('coupons_issued')->where('workspace_id', $this->ws->id)->update(['status' => 'redeemed']);
    loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->reward->publicId()])->assertStatus(422)->assertJsonPath('error.code', 'not_redeemed');
    loyaltyPost($this, 'me/redeem', ['token' => 'malo', 'reward_id' => $this->reward->publicId()])->assertStatus(401);
});

it('si la tienda no logra crear el cupón, los puntos vuelven', function () {
    loyaltySiteDown(true);
    // La cola de las pruebas corre en el momento: aquí ya se dejó de intentar.
    loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->reward->publicId()])->assertOk()->assertJsonMissingPath('coupon');
    loyaltyIn($this->ws, fn ($ledger) => expect($ledger->pointsBalance($this->contact->id))->toBe(700));
});

it('una recompensa de saldo acredita la billetera', function () {
    $wallet = loyaltyReward($this->ws, $this->program, ['name' => '$10.000 de saldo', 'kind' => 'wallet', 'points_cost' => 300, 'value' => '10000.00']);
    $res = loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $wallet->publicId()])->assertOk();
    expect($res->json('wallet.balance'))->toBe('45000.00')->and($res->json('balance'))->toBe(400)->and($res->json())->not->toHaveKey('coupon');
});

it('limita los canjes por IP', function () {
    foreach (range(1, 10) as $i) {
        loyaltyPost($this, 'me/redeem', ['token' => 'x', 'reward_id' => 'rw_x']);
    }
    loyaltyPost($this, 'me/redeem', ['token' => 'x', 'reward_id' => 'rw_x'])->assertStatus(429);
});

it('dice cuántos puntos se ganan con un producto o un carrito, en caché pública', function () {
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_upserted', ['product_id' => '88', 'type' => 'simple', 'name' => 'Pintura', 'price' => '150000.00', 'stock_status' => 'instock', 'status' => 'publish', 'category_ids' => ['12'], 'hash' => str_repeat('b', 32)])]);
    $this->runWorker();
    $res = $this->getJson("/p/{$this->site->public_key}/points?cart_total=282000")->assertOk();
    expect($res->json())->toBe(['points' => 282, 'label' => 'Gana 282 Puntos Pintor'])->and($res->headers->get('Cache-Control'))->toContain('max-age=300');

    $this->program->forceFill(['earn_rules' => array_replace($this->program->earn_rules, ['category_multipliers' => [['category_id' => '12', 'multiplier' => 2]]])])->save();
    expect($this->getJson("/p/{$this->site->public_key}/points?product_id=88")->json('points'))->toBe(300);
});

it('sirve la página explicativa del programa', function () {
    $res = $this->getJson("/p/{$this->site->public_key}/program")->assertOk();
    expect($res->json('active'))->toBeTrue()->and($res->json('explainer.title'))->toBe('Programa Puntos Pintor')
        ->and(collect($res->json('explainer.sections'))->pluck('key')->all())->toBe(['earn', 'redeem', 'tiers', 'wallet', 'conditions'])
        ->and($res->json('explainer.sections.0.items.0'))->toBe('Gana 1 Punto Pintor por cada $1.000 en tus compras.')
        ->and($res->json('tiers.1.benefits'))->toContain('Envío gratis');
});

it('con menos puntos que el mínimo para canjear dice cuántos hacen falta, y el canje lo repite', function () {
    $this->program->forceFill(['redeem_rules' => ['min_points' => 1000, 'coupon_expiry_days' => 30]])->save();
    app(DatabaseLoyaltyLedger::class)->forgetProgram();
    $me = fn () => $this->getJson("/p/{$this->site->public_key}/me?token={$this->token}")->assertOk();
    // La recompensa cuesta 500 y tiene 700, pero el programa pide 1.000 para canjear.
    expect($me()->json('rewards.0'))->toMatchArray(['points' => 500, 'needed' => 1000, 'affordable' => false]);
    loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->reward->publicId()])->assertStatus(422)
        ->assertJsonPath('error.message', 'Puedes canjear cuando tengas 1.000 Puntos Pintor o más.');
    expect(collect($this->getJson("/p/{$this->site->public_key}/program")->json('explainer.sections'))->firstWhere('key', 'conditions')['items'])
        ->toContain('Puedes canjear cuando tengas 1.000 Puntos Pintor o más.');

    loyaltyIn($this->ws, fn ($ledger) => $ledger->earnPoints($this->contact->id, 300, 'campaign', 'bono2'));
    expect($me()->json('rewards.0.affordable'))->toBeTrue();
    loyaltyPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->reward->publicId()])->assertOk()->assertJsonPath('balance', 500);
});

it('las campañas de puntos dobles se anuncian con la fecha en palabras y desaparecen cuando terminan', function () {
    $this->travelTo(now()->setDate(2026, 11, 21)->setTime(15, 0));
    $rules = $this->program->earn_rules;
    $rules['campaigns'] = [
        ['name' => 'Aniversario', 'multiplier' => 3, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-20'],
        ['name' => 'Black Friday', 'multiplier' => 2, 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-22'],
        ['name' => '', 'multiplier' => 1.5, 'starts_on' => '2026-12-08', 'ends_on' => '2026-12-08'],
    ];
    $this->program->forceFill(['earn_rules' => $rules])->save();
    $ways = $this->getJson("/p/{$this->site->public_key}/program")->json('explainer.sections.0.items');
    expect($ways)->toContain('Black Friday: puntos x2 del 20 de noviembre al 22 de noviembre.')
        ->toContain('Puntos extra: puntos x1,5 solo el 8 de diciembre.')
        ->and(implode(' ', $ways))->not->toContain('Aniversario');
    $this->travelBack();
});
