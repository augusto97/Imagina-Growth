<?php

use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Loyalty\Contracts\LoyaltyLedger;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Loyalty\Support\ProgramRules;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\OnsiteBanner;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Support\ReferralSwitch;
use App\Domain\Reviews\Models\Review;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\BlindIndex;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

uses(CommerceFixtures::class);

/*
 * Contrato de los endpoints públicos de la Fase 3 (api-connector.md §5.1, §5.5 y §8.3):
 * la forma exacta que leen el tracker (tracker/widgets/**) y el plugin
 * (connector/src/Onsite/**). Si una prueba de aquí cambia, cambian también el
 * tracker, el hub simulado del plugin (connector/tests/fixtures/mock-hub.php) y la
 * documentación.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->commerceSetUp();
    $this->key = $this->site->public_key;
    $this->api = "/api/w/{$this->ws->publicId()}";
    FakeMessageDispatcher::install();
    // El sitio acepta los comandos (cupones, niveles, reseñas).
    Http::fake(['tienda.co/wp-json/imagina-growth/v1/commands' => Http::response(['ok' => true, 'data' => ['coupon_id' => '991', 'comment_id' => '551', 'ok' => true]])]);

    // Una clienta con cuenta en la tienda (wc:77), puntos y saldo.
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot(['order_id' => '300', 'coupons' => []])])]);
    $this->runWorker();
    $this->contact = $this->commerceRun(fn () => Contact::query()->firstOrFail());
    $this->commerceRun(fn () => ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'type' => 'anonymous_id', 'value' => 'aid-ana-123456']));
    $this->program = $this->commerceRun(function () {
        $d = ProgramRules::defaults();
        $program = LoyaltyProgram::query()->create(['status' => 'active', 'currency_name' => 'Puntos Pintor', 'earn_rules' => $d['earn_rules'], 'redeem_rules' => $d['redeem_rules'],
            'expiry_policy' => $d['expiry_policy'], 'pending_days' => 15, 'wallet_rules' => $d['wallet_rules']]);
        app(DatabaseLoyaltyLedger::class)->forgetProgram();
        LoyaltyTier::query()->create(['program_id' => $program->id, 'name' => 'Bronce', 'rank' => 1, 'threshold_type' => 'spend_12m', 'threshold' => '0', 'benefits' => ['multiplier' => 1]]);
        LoyaltyTier::query()->create(['program_id' => $program->id, 'name' => 'Plata', 'rank' => 2, 'threshold_type' => 'spend_12m', 'threshold' => '500000', 'benefits' => ['multiplier' => 1.5, 'free_shipping' => true, 'free_shipping_confirmed' => true]]);
        $this->couponReward = LoyaltyReward::query()->create(['program_id' => $program->id, 'name' => '$20.000 de descuento', 'kind' => 'coupon_fixed', 'points_cost' => 500, 'value' => '20000.00', 'status' => 'active']);
        $this->walletReward = LoyaltyReward::query()->create(['program_id' => $program->id, 'name' => '$10.000 de saldo', 'kind' => 'wallet', 'points_cost' => 100, 'value' => '10000.00', 'status' => 'active']);

        return $program;
    });
    $this->commerceRun(function () {
        app(LoyaltyLedger::class)->earnPoints($this->contact->id, 900, 'campaign', 'contrato-bono');
        app(LoyaltyLedger::class)->creditWallet($this->contact->id, '35000', 'manual', 'contrato-regalo');
    });
    $this->token = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);

    // Referidos activos (el regalo del amigo y el del referidor en saldo).
    $this->actingAs($this->owner)->putJson("{$this->api}/referrals/program", [
        'status' => 'active',
        'friend_reward' => ['kind' => 'percent', 'amount' => 10, 'expires_days' => 30, 'minimum_amount' => null],
        'referrer_reward' => ['type' => 'wallet', 'amount' => 20000],
        'rules' => ['min_order' => 0, 'monthly_limit' => 5, 'return_days' => 10, 'qualify_on' => 'completed', 'review_suspicious' => true, 'signal_window_days' => 30],
        'share_text' => 'Te regalo {regalo} en {tienda}: {enlace}',
    ])->assertOk();

    // Catálogo con un agotado, pedidos para los más vendidos, reseñas y un banner.
    $this->commerceProduct('88', 'Pintura Tipo 1', ['12'], ['regular_price' => '12000.00', 'sale_price' => '10000.00']);
    $this->commerceProduct('91', 'Rodillo', ['12']);
    $this->commerceProduct('95', 'Brocha', ['12'], ['stock_status' => 'outofstock']);
    $this->commerceOrder($this->contact->id, ['88' => 1, '91' => 2]);
    $this->commerceRun(fn () => Review::query()->create([
        'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'contact_id' => $this->contact->id, 'source' => 'request', 'verified_buyer' => true,
        'external_product_id' => '88', 'rating' => 5, 'title' => 'Excelente', 'body' => 'Cubre con una mano', 'author_name' => 'Ana R.', 'status' => 'published',
        'published_at' => now(), 'owner_reply' => '¡Gracias, Ana!', 'media' => [['url' => 'https://cdn.judge.me/foto.jpg', 'type' => 'image', 'thumb' => 'https://cdn.judge.me/foto_t.jpg']],
    ]));
    $this->commerceRun(fn () => OnsiteBanner::query()->create(['name' => 'VIP', 'placement' => 'account', 'audience' => 'points', 'min_points' => 100, 'priority' => 10,
        'text' => '{{nombre}}, tienes {{puntos}} puntos', 'text_public' => 'Únete al programa de puntos', 'cta' => 'Ver', 'url' => 'https://tienda.co/mi-cuenta/recompensas/', 'style' => 'success']));

    // Un widget activo de cada tipo.
    $this->widgets = [];
    foreach (['popup', 'embedded_form', 'bar', 'spin_wheel', 'teaser', 'two_step', 'quiz', 'wa_widget', 'referral_welcome'] as $kind) {
        $id = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => "Widget {$kind}", 'kind' => $kind])->assertCreated()->json('id');
        if ($kind === 'wa_widget') {
            $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'cta' => 'Abrir', 'wa' => ['number' => '+57 300 123 4567', 'text' => 'Hola']]]]])->assertOk();
        }
        $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$id}/activate")->assertOk();
        $this->widgets[$kind] = $id;
    }
});

/** POST público con cuerpo JSON en text/plain, como lo manda el tracker. */
function contractPost($test, string $path, array $body, string $ip = '181.50.1.2'): TestResponse
{
    return $test->call('POST', "/p/{$test->key}/{$path}", [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode($body));
}

/** @param array<string, mixed> $row */
function contractKeys(array $row): array
{
    $keys = array_keys($row);
    sort($keys);

    return $keys;
}

const CONTRACT_CARD = ['currency', 'id', 'image', 'name', 'plus_tax', 'price', 'quick_add', 'rating_avg', 'rating_count', 'regular_price', 'sale_price', 'url'];

it('widgets.json: la forma de cada widget, las casillas con texto legal y nada secreto', function () {
    $res = $this->call('GET', "/p/{$this->key}/widgets.json?page_type=home&path=/", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect($res->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co')
        ->and(contractKeys($res->json()))->toBe(['consents', 'widgets']);
    foreach ($res->json('consents') as $c) {
        expect(contractKeys($c))->toBe(['channel', 'label', 'version']);
    }
    $byKind = collect($res->json('widgets'))->keyBy('kind');
    expect($byKind->keys()->sort()->values()->all())->toBe(['bar', 'embedded_form', 'popup', 'quiz', 'referral_welcome', 'spin_wheel', 'teaser', 'two_step', 'wa_widget']);

    foreach ($byKind as $kind => $w) {
        expect(array_slice(contractKeys($w), 0))->toContain('content', 'design', 'gives_coupon', 'id', 'kind', 'priority', 'slot', 'targeting', 'variants')
            ->and($w['id'])->toMatch('/^wg_[0-9A-Z]{26}$/')
            ->and(contractKeys($w['design']))->toBe(['accent', 'accent_text', 'bg', 'display', 'image', 'image_layout', 'layout', 'position', 'text'])
            ->and($w['targeting'])->toHaveKeys(['trigger', 'pages', 'page_types', 'devices', 'new_visitors', 'utm', 'referral', 'countries', 'segments', 'cart_value_min', 'hide_for_subscribers', 'frequency'])
            ->and($w['targeting']['trigger'])->toHaveKeys(['type', 'value'])
            ->and($w['targeting']['pages'])->toHaveKeys(['include', 'exclude'])
            ->and($w['content'])->toHaveKeys(['title', 'body', 'fields', 'consents', 'cta', 'success'])
            ->and($w['content'])->not->toHaveKey('wa')->not->toHaveKey('step2');
        foreach ($w['variants'] as $v) {
            expect(contractKeys($v))->toBe(['content', 'design', 'key', 'weight']);
        }
        foreach ($w['content']['fields'] as $f) {
            expect($f)->toHaveKeys(['key', 'type', 'required', 'label']);
        }
        foreach ($w['content']['consents'] as $c) {
            expect(contractKeys($c))->toBe(['channel', 'label', 'version']);
        }
    }
    // Incrustados en un slot; flotantes sin slot.
    expect($byKind['embedded_form']['slot'])->toBe('form')->and($byKind['popup']['slot'])->toBeNull()->and($byKind['quiz']['slot'])->toBeNull()
        ->and($byKind['popup']['design']['layout'])->toBe('center')->and($byKind['bar']['design']['position'])->toBe('top')
        ->and($byKind['quiz']['design']['display'])->toBe('popup')
        ->and($byKind['teaser']['content'])->toHaveKey('teaser')
        ->and($byKind['referral_welcome']['targeting']['referral'])->toBeTrue()
        ->and($byKind['popup']['targeting']['referral'])->toBeFalse();
    // Popup al nivel de Privy (0.30.0, W4): «No, gracias» en los diálogos; sin WhatsApp conectado, sin «Recíbelo por
    // WhatsApp» (y nunca la configuración interna `whatsapp_claim`).
    foreach (['popup', 'two_step', 'referral_welcome', 'spin_wheel', 'teaser'] as $kind) {
        expect($byKind[$kind]['content']['decline'])->toBe('No, gracias');
    }
    foreach ($byKind as $w) {
        expect($w['content'])->not->toHaveKey('whatsapp_claim')->not->toHaveKey('claim');
    }
    expect($byKind['bar']['content'])->not->toHaveKey('decline');
    // Dos pasos: cada paso con sus casillas y «No, gracias» solo en el segundo.
    $steps = $byKind['two_step']['content']['steps'];
    expect($steps)->toHaveCount(2)
        ->and(array_column($steps[0]['fields'], 'key'))->toBe(['email'])->and(array_column($steps[0]['consents'], 'channel'))->toBe(['email'])
        ->and(array_column($steps[1]['fields'], 'key'))->toBe(['phone'])->and(array_column($steps[1]['consents'], 'channel'))->toBe(['whatsapp'])
        ->and($steps[0])->not->toHaveKey('no')->and($steps[1]['no'])->toBe('No, gracias');
    // Ruleta sin probabilidades, quiz con ramas y WhatsApp con número.
    expect(contractKeys($byKind['spin_wheel']['content']['slices'][0]))->toBe(['key', 'label'])
        ->and($byKind['spin_wheel']['content'])->toHaveKey('lose')
        ->and(contractKeys($byKind['quiz']['quiz']['questions'][0]))->toBe(['id', 'options', 'text'])
        ->and($byKind['quiz']['quiz']['questions'][0]['options'][0])->toHaveKeys(['key', 'label'])
        // 0.34.0 (W12): una opción solo trae estas llaves; `image` solo si tiene foto.
        ->and(array_diff(array_keys($byKind['quiz']['quiz']['questions'][0]['options'][0]), ['image', 'key', 'label', 'next']))->toBe([])
        ->and($byKind['quiz']['content'])->toHaveKeys(['start', 'contact_optional'])
        // 0.30.0 (W9): el color ya legible y, con el saludo o el texto de la ficha encendidos, el horario y la plantilla.
        // 0.36.0: `call` ({url, label} de «Llamar por WhatsApp») solo con la opción y el número con las llamadas activas.
        ->and($byKind['wa_widget']['wa'])->toBe(['number' => '573001234567', 'text' => 'Hola', 'position' => 'right', 'bg' => '#13803A', 'fg' => '#FFFFFF', 'hours' => null, 'product' => null, 'call' => null]);
    expect($res->getContent())->not->toContain('weight":50')->not->toContain('coupon_config')->not->toContain('expires_in_days')
        ->not->toContain('ana@ejemplo.com')->not->toContain('outcomes');

    // El checkout nunca trae widgets; la página de gracias suma la encuesta.
    expect($this->getJson("/p/{$this->key}/widgets.json?page_type=checkout")->json('widgets'))->toBe([]);
    $this->getJson('/p/pk_'.str_repeat('0', 32).'/widgets.json')->assertNotFound();
});

it('widgets.json: `theme` con el color de la tienda solo si el negocio tiene color de marca (W2)', function () {
    $this->ws->forceFill(['brand_kit' => ['color' => '#7a1f1f']])->save();
    WidgetsCache::bump($this->ws->id);
    $res = $this->getJson("/p/{$this->key}/widgets.json?page_type=product&path=/p/88")->assertOk();
    expect(contractKeys($res->json()))->toBe(['consents', 'theme', 'widgets'])
        ->and(contractKeys($res->json('theme')))->toBe(['accent', 'accent_text'])
        ->and($res->json('theme'))->toBe(['accent' => '#7A1F1F', 'accent_text' => '#FFFFFF']);
});

it('widgets.json: `design.vars` solo con un estilo de diseño, y solo variables CSS (0.34.0, W11)', function () {
    $id = $this->widgets['popup'];
    $variants = $this->actingAs($this->owner)->getJson("{$this->api}/onsite/widgets/{$id}")->assertOk()->json('variants');
    $variants[0]['design']['style'] = 'square';
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$id}", ['variants' => $variants])->assertOk();
    $popup = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home")->json('widgets'))->firstWhere('kind', 'popup');
    expect(contractKeys($popup['design']))->toBe(['accent', 'accent_text', 'bg', 'display', 'image', 'image_layout', 'layout', 'position', 'text', 'vars'])
        ->and(contractKeys($popup['variants'][0]['design']))->toContain('vars');
    foreach ($popup['design']['vars'] as $name => $value) {
        expect($name)->toMatch('/^--[a-z]{1,4}$/')->and($value)->toBeString()->not->toContain(';')->not->toContain('}');
    }
});

it('quiz con el contacto opcional: los campos no son obligatorios', function () {
    $id = $this->widgets['quiz'];
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$id}", ['variants' => [['content' => ['title' => 'Tu producto ideal', 'cta' => 'Ver', 'fields' => [['key' => 'email', 'type' => 'email', 'required' => true, 'label' => 'Tu correo']], 'contact_optional' => true]]]])->assertOk();
    $quiz = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home")->json('widgets'))->firstWhere('kind', 'quiz');
    expect(array_unique(array_column($quiz['content']['fields'], 'required')))->toBe([false]);
});

it('visitor.json: misma forma con o sin anonymous_id, privada y sin datos personales', function () {
    foreach (['', '?aid=aid-ana-123456'] as $q) {
        $res = $this->call('GET', "/p/{$this->key}/visitor.json{$q}", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'HTTP_CF_IPCOUNTRY' => 'CO'])->assertOk();
        // `buyer` (0.78.0): solo si un widget publicado es para quien no ha comprado, como el popup de fábrica.
        expect(contractKeys($res->json()))->toBe(['buyer', 'country', 'known', 'returning', 'segments', 'subscribed'])
            ->and($res->json('buyer'))->toBeBool()
            ->and(contractKeys($res->json('subscribed')))->toBe(['email', 'whatsapp'])
            ->and($res->json('country'))->toBe('CO')
            ->and($res->headers->get('Cache-Control'))->toContain('no-store')
            ->and($res->getContent())->not->toContain('ana@')->not->toContain('Ana');
    }
    expect($this->getJson("/p/{$this->key}/visitor.json")->json('known'))->toBeFalse()
        ->and($this->getJson("/p/{$this->key}/visitor.json?aid=aid-ana-123456")->json('known'))->toBeTrue();
});

it('submit: 200, 409, 422 y 404 con la forma que lee el tracker', function () {
    $popup = $this->widgets['popup'];
    $ok = contractPost($this, "widgets/{$popup}/submit", ['anonymous_id' => 'aid-nuevo-1', 'variant' => 'a', 'page_url' => 'https://tienda.co/', 'step' => 1,
        'fields' => ['phone' => '300 765 4321', 'first_name' => 'Marta'], 'consents' => ['whatsapp' => true]])->assertOk();
    expect(array_diff(array_keys($ok->json()), ['ok', 'message', 'coupon', 'referral_coupon', 'prize', 'products', 'double_opt_in', 'next_step']))->toBe([])
        ->and($ok->json('ok'))->toBeTrue()->and($ok->json('double_opt_in'))->toBeFalse()->and($ok->json('message'))->toBeString()
        ->and(contractKeys($ok->json('coupon')))->toBe(['code', 'description', 'expires_at', 'expires_in'])
        ->and($ok->json('coupon.expires_at'))->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($ok->json('coupon.expires_in'))->toBeInt()->toBeGreaterThan(0)
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($ok->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');

    // Pedirlo otra vez muestra el mismo código (0.78.0); el 409 queda para uno que ya se usó o venció.
    $repeat = ['anonymous_id' => 'aid-nuevo-1', 'variant' => 'a', 'step' => 1, 'fields' => ['phone' => '300 765 4321'], 'consents' => []];
    expect(contractPost($this, "widgets/{$popup}/submit", $repeat)->assertOk()->json('coupon.code'))->toBe($ok->json('coupon.code'));
    DB::table('coupons_issued')->where('code', $ok->json('coupon.code'))->update(['status' => 'redeemed']);
    $again = contractPost($this, "widgets/{$popup}/submit", $repeat)->assertStatus(409);
    expect($again->json('ok'))->toBeFalse()->and($again->json('error'))->toBeString()->and($again->json('message'))->toBeString();

    $bad = contractPost($this, "widgets/{$popup}/submit", ['anonymous_id' => 'aid-nuevo-2', 'step' => 1, 'fields' => ['phone' => '12'], 'consents' => []], '181.50.1.3')->assertStatus(422);
    expect($bad->json('ok'))->toBeFalse()->and($bad->json('message'))->toBeString()->and($bad->json('errors'))->toBeArray()->toHaveKey('phone');

    contractPost($this, 'widgets/wg_01JD3QG7Y2V8K6N4M5P9R0S1T2/submit', ['step' => 1, 'fields' => ['phone' => '3001234567']])->assertNotFound()->assertJsonPath('ok', false);

    // Dos pasos: el primero pide el segundo; la ruleta da su premio; el quiz, productos con la forma de las tarjetas.
    $two = contractPost($this, "widgets/{$this->widgets['two_step']}/submit", ['anonymous_id' => 'aid-dos-1', 'step' => 1, 'fields' => ['email' => 'pao@ejemplo.com'], 'consents' => ['email' => true]], '181.50.1.4')->assertOk();
    expect($two->json('next_step'))->toBe(2);
    $wheel = contractPost($this, "widgets/{$this->widgets['spin_wheel']}/submit", ['anonymous_id' => 'aid-rueda-1', 'step' => 1, 'fields' => ['phone' => '3157654321'], 'consents' => ['whatsapp' => true]], '181.50.1.5')->assertOk();
    expect(contractKeys($wheel->json('prize')))->toBe(['key', 'label']);
    $quiz = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home")->json('widgets'))->firstWhere('kind', 'quiz');
    $answers = [];
    foreach ($quiz['quiz']['questions'] as $q) {
        $answers[$q['id']] = $q['options'][0]['key'];
    }
    $res = contractPost($this, "widgets/{$this->widgets['quiz']}/submit", ['anonymous_id' => 'aid-quiz-1', 'step' => 1, 'fields' => ['email' => 'quiz@ejemplo.com'], 'consents' => [], 'answers' => $answers], '181.50.1.6')->assertOk();
    foreach ($res->json('products') ?? [] as $p) {
        expect(contractKeys($p))->toBe(CONTRACT_CARD);
    }
});

it('submit con la tienda sin responder (0.84.0): `pending` en lugar de `coupon`, y `coupons/{id}` para preguntar por él', function () {
    $down = true;
    Http::swap(new HttpFactory);
    Http::fake(['tienda.co/wp-json/imagina-growth/v1/commands' => function () use (&$down) {
        return $down ? throw new ConnectionException('cURL error 28') : Http::response(['ok' => true, 'data' => ['coupon_id' => '992']]);
    }]);
    Queue::fake([FinishCoupon::class]);
    $res = contractPost($this, "widgets/{$this->widgets['popup']}/submit", ['anonymous_id' => 'aid-lento-1', 'step' => 1, 'fields' => ['phone' => '3007651111'], 'consents' => []], '181.50.1.20')->assertOk();
    expect($res->json())->not->toHaveKey('coupon')->and(contractKeys($res->json('pending')))->toBe(['coupon', 'sent_by'])
        ->and($res->json('pending.coupon'))->toMatch('/^cpn_[0-9A-Z]{26}$/')->and($res->json('pending.sent_by'))->toBeNull()
        ->and($res->json('message'))->toBeString()->not->toBe('');

    $check = fn () => $this->call('GET', "/p/{$this->key}/coupons/{$res->json('pending.coupon')}", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co']);
    $wait = $check()->assertOk();
    expect($wait->json())->toBe(['status' => 'pending'])->and($wait->headers->get('Cache-Control'))->toContain('no-store')
        ->and($wait->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    $down = false;
    $this->travel(1)->minutes();
    $this->commerceRun(fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']));
    $ready = $check()->assertOk();
    expect(contractKeys($ready->json()))->toBe(['coupon', 'message', 'status'])->and($ready->json('status'))->toBe('ready')
        ->and(contractKeys($ready->json('coupon')))->toBe(['code', 'description', 'expires_at', 'expires_in']);
    $this->commerceRun(fn () => DB::table('coupons_issued')->where('code', $ready->json('coupon.code'))->update(['status' => 'failed']));
    expect($check()->assertOk()->json())->toBe(['status' => 'failed'])
        ->and($this->getJson("/p/{$this->key}/coupons/cpn_01JD3QG7Y2V8K6N4M5P9R0S1T2")->assertNotFound()->json())->toBe(['error' => 'unknown_coupon']);
});

it('«Recíbelo por WhatsApp» (0.30.0, W3): `content.claim` en widgets.json y el aviso del toque con 202, 409, 422 y 404', function () {
    $this->commerceRun(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'status' => 'active',
        'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'x'],
    ]));
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$this->widgets['popup']}", ['name' => 'Popup'])->assertOk(); // renueva la caché
    $byKind = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json('widgets'))->keyBy('kind');
    foreach (['popup', 'spin_wheel', 'teaser'] as $kind) {
        expect(contractKeys($byKind[$kind]['content']['claim']))->toBe(['label', 'number', 'text'])
            ->and($byKind[$kind]['content']['claim']['number'])->toBe('573000000000');
    }
    expect($byKind['two_step']['content'])->not->toHaveKey('claim')->and($byKind['referral_welcome']['content'])->not->toHaveKey('claim');

    $ok = contractPost($this, "widgets/{$this->widgets['popup']}/whatsapp", ['code' => 'WACDEF34', 'anonymous_id' => 'aid-wa-1', 'variant' => 'a',
        'page_url' => 'https://tienda.co/', 'referral_code' => null])->assertStatus(202);
    expect($ok->json())->toBe(['ok' => true])->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($ok->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    expect(contractPost($this, "widgets/{$this->widgets['spin_wheel']}/whatsapp", ['code' => 'WACDEF34'])->assertStatus(409)->json())->toBe(['ok' => false, 'error' => 'code_taken'])
        ->and(contractPost($this, "widgets/{$this->widgets['popup']}/whatsapp", ['code' => 'nope'])->assertStatus(422)->json())->toBe(['ok' => false, 'error' => 'invalid_code'])
        ->and(contractPost($this, "widgets/{$this->widgets['bar']}/whatsapp", ['code' => 'WACDEF39'])->assertNotFound()->json())->toBe(['ok' => false, 'error' => 'unknown_widget']);
});

it('reco: tarjetas de producto, fallback y caché según el tipo', function () {
    $public = $this->call('GET', "/p/{$this->key}/reco?kind=best_sellers_category&category_id=12&limit=4", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect(contractKeys($public->json()))->toBe(['fallback', 'kind', 'products'])
        ->and($public->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=60')
        ->and(array_column($public->json('products'), 'id'))->not->toContain('95');
    foreach ($public->json('products') as $p) {
        expect(contractKeys($p))->toBe(CONTRACT_CARD);
    }
    $personal = $this->getJson("/p/{$this->key}/reco?kind=complete_cart&cart=88&aid=aid-ana-123456")->assertOk();
    expect($personal->headers->get('Cache-Control'))->toContain('private')->and(contractKeys($personal->json()))->toBe(['fallback', 'kind', 'products']);
    $this->getJson("/p/{$this->key}/reco?kind=nada")->assertStatus(422);
});

it('popularity (0.55.0): las tres cifras (enteros o null), públicas en caché y 422 sin producto', function () {
    $r = $this->call('GET', "/p/{$this->key}/popularity?product_id=88", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect(contractKeys($r->json()))->toBe(['sold_30d', 'sold_7d', 'views_30d'])
        ->and($r->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=600');
    foreach ($r->json() as $n) {
        expect($n === null || (is_int($n) && $n >= 3))->toBeTrue();
    }
    expect($this->getJson("/p/{$this->key}/popularity?product_id=no-existe")->assertOk()->json())->toBe(['sold_7d' => null, 'sold_30d' => null, 'views_30d' => null]);
    $this->getJson("/p/{$this->key}/popularity")->assertStatus(422)->assertJson(['error' => 'invalid_product']);
});

it('watch: 200 con o sin disponibilidad y 422 con message y errors', function () {
    $ok = contractPost($this, 'watch', ['anonymous_id' => 'aid-w-1', 'product_id' => '95', 'kind' => 'back_in_stock', 'email' => 'w@ejemplo.com', 'consents' => ['email' => true], 'consent_version' => 'v1'])->assertOk();
    expect(contractKeys($ok->json()))->toBe(['message', 'ok']);
    $available = contractPost($this, 'watch', ['anonymous_id' => 'aid-w-2', 'product_id' => '88', 'kind' => 'back_in_stock', 'email' => 'w2@ejemplo.com', 'consents' => []], '181.50.1.7')->assertOk();
    expect(contractKeys($available->json()))->toBe(['available', 'message', 'ok']);
    $bad = contractPost($this, 'watch', ['product_id' => '95', 'kind' => 'back_in_stock'], '181.50.1.8')->assertStatus(422);
    expect(contractKeys($bad->json()))->toBe(['error', 'errors', 'message'])->and($bad->json('message'))->toBe('Escribe un correo o un WhatsApp válido.');
});

it('chat de la web (docs/diseno/chat-web.md §4): widgets.json, envío, consulta y contacto con la forma que lee el navegador', function () {
    $this->site->forceFill(['plugin_version' => '0.1.6'])->save();
    $chat = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$chat}/activate")->assertOk();

    // widgets.json: el chat con su bloque `chat` (§3.5) y el color de la marca en `design`.
    $entry = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json('widgets'))->firstWhere('kind', 'web_chat');
    expect($entry['id'])->toBe($chat)->and($entry['slot'])->toBeNull()
        ->and(contractKeys($entry['design']))->toBe(['accent', 'accent_text', 'avatar', 'bg', 'color', 'display', 'image', 'image_layout', 'launcher', 'layout', 'mode',
            'offset_bottom', 'offset_side', 'position', 'text'])
        ->and($entry['content'])->toHaveKeys(['title', 'subtitle', 'greeting', 'placeholder', 'whatsapp', 'proactive', 'launcher_text', 'suggestions', 'contact', 'rating', 'sound'])
        ->and($entry['design']['mode'])->toBe('light')->and($entry['design']['launcher'])->toBe('icon')->and($entry['design']['avatar'])->toBeNull()
        ->and($entry['content']['suggestions'])->toBeArray()->and($entry['content']['contact'])->toBe('handoff')->and($entry['content']['rating'])->toBeTrue()
        ->and(contractKeys($entry['content']['proactive']))->toBe(['delay', 'enabled', 'page_types', 'text'])
        // 0.36.0: `whatsapp_call` (el enlace `wa.me/call/…` o null).
        ->and(contractKeys($entry['chat']))->toBe(['agent_name', 'consent', 'privacy_url', 'whatsapp_call', 'whatsapp_number'])
        ->and(contractKeys($entry['chat']['consent']))->toBe(['email', 'whatsapp']);
    foreach ($entry['chat']['consent'] as $consent) {
        expect($consent === null || contractKeys($consent) === ['label', 'version'])->toBeTrue();
    }

    // §4.2 enviar.
    $sent = contractPost($this, 'chat/messages', ['aid' => 'aid-chat-000001', 'widget_id' => $chat, 'chat_token' => null, 'user_token' => null, 'client_id' => 'c0a8-0001-chat',
        'text' => 'Hola, ¿tienen envío a Cali?', 'page' => ['url' => 'https://tienda.co/producto/x', 'title' => 'Producto X', 'type' => 'product', 'product_id' => '88']])->assertCreated();
    expect(contractKeys($sent->json()))->toBe(['chat_token', 'cursor', 'message'])
        ->and(contractKeys($sent->json('message')))->toBe(['at', 'client_id', 'from', 'id', 'text'])
        ->and($sent->json('message.id'))->toMatch('/^msg_[0-9A-Z]{26}$/')
        ->and($sent->json('message.from'))->toBe('visitor')->and($sent->json('message.client_id'))->toBe('c0a8-0001-chat')
        ->and($sent->headers->get('Cache-Control'))->toContain('no-store')
        ->and($sent->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    $token = $sent->json('chat_token');

    // §4.3 consultar.
    $poll = $this->call('GET', "/p/{$this->key}/chat/messages?t={$token}&seen=1", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect(contractKeys($poll->json()))->toBe(['agent', 'cursor', 'known', 'messages', 'poll_ms', 'rated', 'status', 'typing'])
        ->and(contractKeys($poll->json('messages.0')))->toBe(['at', 'from', 'id', 'name', 'text'])
        ->and(contractKeys($poll->json('agent')))->toBe(['kind', 'name'])
        ->and($poll->json('cursor'))->toBe($sent->json('cursor'))
        ->and($poll->json('status'))->toBe('open')->and($poll->json('typing'))->toBeFalse()->and($poll->json('poll_ms'))->toBeInt()
        ->and($poll->json('rated'))->toBeFalse()->and($poll->json('known'))->toBeFalse()
        ->and($poll->headers->get('Cache-Control'))->toContain('no-store');
    $this->getJson("/p/{$this->key}/chat/messages?t=basura")->assertStatus(401)->assertExactJson(['error' => 'chat_expired']);

    // §4.3 con `v=3` (0.32.0, C9): la foto o el PDF que mandó el negocio va aparte, en `media`.
    $first = Message::query()->withoutGlobalScopes()->findOrFail(PrefixedId::decode(Message::ID_PREFIX, $sent->json('message.id')));
    $this->commerceRun(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $first->contact_id, 'channel_account_id' => $first->channel_account_id, 'conversation_id' => $first->conversation_id,
        'channel' => 'web', 'provider' => 'web', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'sent_at' => now(),
        'payload' => ['type' => 'document', 'text' => 'Te comparto la lista', 'media' => ['type' => 'document', 'url' => 'https://tienda.co/lista.pdf', 'filename' => 'lista.pdf']],
    ]));
    $withMedia = collect($this->call('GET', "/p/{$this->key}/chat/messages?t={$token}&v=3", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk()->json('messages'))->last();
    expect(contractKeys($withMedia))->toBe(['at', 'from', 'id', 'media', 'name', 'text'])
        ->and($withMedia['media'])->toBe(['type' => 'document', 'url' => 'https://tienda.co/lista.pdf', 'name' => 'lista.pdf']);

    // §4.4 dejar WhatsApp o correo.
    $ok = contractPost($this, 'chat/contact', ['chat_token' => $token, 'aid' => 'aid-chat-000001', 'name' => 'Paola', 'email' => 'paola.chat@correo.co', 'phone' => '+573001112233',
        'consents' => ['email' => true, 'whatsapp' => false]], '181.50.1.9')->assertOk();
    expect($ok->json())->toBe(['ok' => true]);
    $bad = contractPost($this, 'chat/contact', ['chat_token' => $token], '181.50.1.10')->assertStatus(422);
    expect(contractKeys($bad->json()))->toBe(['error', 'message', 'ok']);

    // §7.4 calificar (0.26.0): solo con el chat cerrado, de 1 a 5.
    expect(contractPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 5], '181.50.1.14')->assertStatus(409)->json())->toBe(['ok' => false, 'error' => 'not_closed']);
    $inbound = Message::query()->withoutGlobalScopes()->findOrFail(PrefixedId::decode(Message::ID_PREFIX, $sent->json('message.id')));
    $conversation = Conversation::query()->withoutGlobalScopes()->findOrFail($inbound->conversation_id);
    $conversation->forceFill(['status' => 'closed', 'resolved_at' => now()->subMinute()])->save();
    expect(contractPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 5], '181.50.1.15')->assertOk()->json())->toBe(['ok' => true]);
    expect(contractKeys(contractPost($this, 'chat/rating', ['chat_token' => $token, 'score' => 9], '181.50.1.16')->assertStatus(422)->json()))->toBe(['error', 'message', 'ok']);
    contractPost($this, 'chat/rating', ['chat_token' => 'basura', 'score' => 4], '181.50.1.17')->assertStatus(401)->assertExactJson(['ok' => false, 'error' => 'chat_expired']);
    $closed = $this->call('GET', "/p/{$this->key}/chat/messages?t={$token}", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect($closed->json('status'))->toBe('closed')->and($closed->json('rated'))->toBeTrue()->and($closed->json('known'))->toBeTrue();

    // Errores: widget desconocido, cuerpo inválido y token vencido.
    contractPost($this, 'chat/messages', ['aid' => 'aid-chat-000001', 'widget_id' => 'wg_01JD3QG7Y2V8K6N4M5P9R0S1T2', 'client_id' => 'c0a8-0002-chat', 'text' => 'Hola'], '181.50.1.11')
        ->assertNotFound()->assertExactJson(['error' => 'unknown_widget']);
    expect(contractKeys(contractPost($this, 'chat/messages', ['widget_id' => $chat, 'client_id' => 'c0a8-0003-chat', 'text' => ''], '181.50.1.12')->assertStatus(422)->json()))
        ->toBe(['error', 'message']);
    contractPost($this, 'chat/messages', ['widget_id' => $chat, 'chat_token' => $token.'0', 'client_id' => 'c0a8-0004-chat', 'text' => 'Hola'], '181.50.1.13')
        ->assertStatus(401)->assertExactJson(['error' => 'chat_expired']);
});

it('chat de la web con `v: 5` (0.90.0, chat-web.md §10): `check` en el envío y la consulta, y los tres pasos con la misma respuesta exista o no ese correo', function () {
    $this->freezeSecond();
    config(['mail.default' => 'array', 'mail.from.address' => 'avisos@growth.test']);
    $this->site->forceFill(['plugin_version' => '0.1.31'])->save();
    $created = $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated();
    [$chat, $variants] = [$created->json('id'), $created->json('variants')];
    $variants[0]['content']['verify'] = true;
    $this->actingAs($this->owner)->patchJson("{$this->api}/onsite/widgets/{$chat}", ['variants' => $variants])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/onsite/widgets/{$chat}/activate")->assertOk();
    $this->commerceRun(fn () => $this->contact->forceFill(['email' => 'ana@ejemplo.com', 'email_bidx' => BlindIndex::email($this->ws->id, 'ana@ejemplo.com')])->save());

    // El sitio no se entera por la configuración: la tarjeta llega con el chat.
    $entry = collect($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json('widgets'))->firstWhere('kind', 'web_chat');
    expect($entry['content'])->not->toHaveKeys(['verify'])->not->toHaveKeys(['verify_actions']);

    $say = fn (string $aid, string $ip) => contractPost($this, 'chat/messages', ['aid' => $aid, 'widget_id' => $chat, 'chat_token' => null, 'client_id' => 'c0a8-'.$aid, 'text' => '¿Dónde va mi pedido 300?', 'v' => 5], $ip)->assertCreated();
    $ask = function (string $token): void {
        $cnv = PrefixedId::decode(Conversation::ID_PREFIX, ChatToken::verify($this->site->refresh(), $token)['cnv']);
        $this->commerceRun(fn () => app(ChatChecks::class)->ask($this->ws->fresh(), Conversation::query()->findOrFail($cnv)));
    };
    $poll = fn (string $token, int $v) => $this->call('GET', "/p/{$this->key}/chat/messages?t={$token}&v={$v}", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();

    // Sin nada que comprobar, `check` va en null; con la versión de antes no va.
    $sent = $say('aid-check-01', '181.50.3.1');
    expect(contractKeys($sent->json()))->toBe(['chat_token', 'check', 'cursor', 'message'])->and($sent->json('check'))->toBeNull();
    $token = $sent->json('chat_token');
    expect($poll($token, 4)->json())->not->toHaveKey('check')->and(array_key_exists('check', $poll($token, 5)->json()))->toBeTrue();
    contractPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@ejemplo.com'], '181.50.3.1')->assertStatus(409)->assertJsonPath('error', 'not_asked')->assertJsonPath('check', null);

    // 1. Que escriba su correo.
    $ask($token);
    expect($poll($token, 5)->json('check'))->toBe(['step' => 'to', 'via' => ['email']]);
    $bad = contractPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana'], '181.50.3.1')->assertStatus(422);
    expect(contractKeys($bad->json()))->toBe(['error', 'message', 'ok'])->and($bad->json('error'))->toBe('invalid_address');

    // 2. El código: lo mismo para el correo de una clienta y para uno que no es de nadie.
    $known = contractPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@ejemplo.com'], '181.50.3.1')->assertOk();
    $other = $say('aid-check-02', '181.50.3.2')->json('chat_token');
    $ask($other);
    $nobody = contractPost($this, 'chat/check', ['chat_token' => $other, 'to' => 'nadie@ejemplo.com'], '181.50.3.2')->assertOk();
    expect($known->json())->toMatchArray(['ok' => true, 'check' => ['step' => 'code', 'channel' => 'email', 'to' => 'a•••@ejemplo.com', 'left' => 5, 'expires_in' => 600, 'resend_in' => 30, 'via' => ['email']]])
        ->and(array_replace($nobody->json('check'), ['to' => 'a•••@ejemplo.com']))->toBe($known->json('check'))
        ->and($known->headers->get('Cache-Control'))->toContain('no-store')->and($known->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    $wrong = contractPost($this, 'chat/check/code', ['chat_token' => $other, 'code' => '000000', 'client_id' => 'c0a8-0005-chat'], '181.50.3.2')->assertStatus(422);
    expect(contractKeys($wrong->json()))->toBe(['check', 'error', 'message', 'ok'])->and($wrong->json('error'))->toBe('wrong_code')->and($wrong->json('check.left'))->toBe(4);
    expect(contractPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => '12'], '181.50.3.1')->assertStatus(422)->json('error'))->toBe('invalid_code');

    // 3. Comprobado: sigue con otro `chat_token`, y el de antes ya no abre ese chat.
    $mails = array_values(array_filter(app(MessageDispatcher::class)->dispatched, fn (OutboundMessage $m) => $m->secret !== null));
    expect($mails)->toHaveCount(1);
    $done = contractPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => $mails[0]->secret, 'client_id' => 'c0a8-0006-chat'], '181.50.3.1')->assertOk();
    expect(contractKeys($done->json()))->toBe(['chat_token', 'check', 'ok'])->and(contractKeys($done->json('check')))->toBe(['channel', 'step', 'to', 'until'])->and($done->json('check.step'))->toBe('done');
    $this->call('GET', "/p/{$this->key}/chat/messages?t={$token}&v=5", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertStatus(401)->assertExactJson(['error' => 'chat_expired']);

    // Un día después: bloqueado en ese navegador hasta que lo compruebe otra vez.
    $this->travel(25)->hours();
    expect($poll($done->json('chat_token'), 5)->json())->toMatchArray(['messages' => [], 'check' => ['step' => 'locked', 'channel' => 'email', 'to' => 'a•••@ejemplo.com', 'via' => ['email'], 'locked' => true]]);

    // «Ahora no» y «Salir de este chat».
    $this->assertSame(['ok' => true, 'check' => null], contractPost($this, 'chat/check/end', ['chat_token' => $other], '181.50.3.2')->assertOk()->json());
    $this->assertSame(['ok' => true, 'check' => null], contractPost($this, 'chat/check/end', ['chat_token' => $done->json('chat_token'), 'leave' => true], '181.50.3.1')->assertOk()->json());
    foreach (['chat/check', 'chat/check/code', 'chat/check/end'] as $path) {
        contractPost($this, $path, ['chat_token' => 'basura', 'to' => 'ana@ejemplo.com', 'code' => '123456'], '181.50.3.3')->assertStatus(401)->assertExactJson(['ok' => false, 'error' => 'chat_expired']);
    }
});

it('banner: sin token, el texto público; con token, el personal', function () {
    $anon = $this->getJson("/p/{$this->key}/banner?placement=account")->assertOk();
    expect(contractKeys($anon->json()))->toBe(['banner']);
    $mine = $this->getJson("/p/{$this->key}/banner?placement=account&token={$this->token}")->assertOk();
    expect(contractKeys($mine->json('banner')))->toBe(['cta', 'id', 'style', 'text', 'url'])
        ->and($mine->json('banner.text'))->toContain('puntos')
        ->and($mine->headers->get('Cache-Control'))->toContain('no-store');
    expect(json_encode($anon->json()))->not->toContain('Ana');
});

it('me: 401 sin token válido; con token, la forma completa con la sección de referidos', function () {
    foreach (['', 'basura', $this->token.'x'] as $bad) {
        $res = $this->getJson("/p/{$this->key}/me?token=".urlencode($bad))->assertStatus(401);
        expect($res->json())->toBe(['ok' => false, 'error' => ['code' => 'invalid_token']]);
    }
    $me = $this->getJson("/p/{$this->key}/me?token={$this->token}")->assertOk();
    expect(contractKeys($me->json()))->toBe(['coupons', 'history', 'points', 'program', 'referral', 'rewards', 'tier', 'wallet', 'ways_to_earn'])
        ->and($me->json('coupons'))->toBe([])
        ->and($me->json('ways_to_earn'))->each->toBeString()
        ->and(array_map(contractKeys(...), $me->json('history')))->each->toBe(['date', 'label', 'points', 'state'])
        ->and(contractKeys($me->json('program')))->toBe(['active', 'currency_name', 'currency_singular'])
        ->and(contractKeys($me->json('points')))->toBe(['balance', 'currency_name', 'currency_singular', 'expiring', 'pending'])
        // 0.59.0: el singular de «Puntos Pintor» para «1 Punto Pintor».
        ->and($me->json('points.currency_singular'))->toBe('Punto Pintor')
        ->and($me->json('points.balance'))->toBeInt()
        ->and(contractKeys($me->json('tier')))->toBe(['benefits', 'missing', 'name', 'next_name', 'progress_pct'])
        ->and($me->json('wallet'))->toBe(['balance' => '35000.00', 'currency' => 'COP'])
        // 0.56.0 (C3): `label` (lo que da, en palabras) y `min_order` (compra mínima en texto o null) para el pago.
        ->and(contractKeys($me->json('rewards.0')))->toBe(['affordable', 'id', 'kind', 'label', 'min_order', 'name', 'needed', 'points'])
        ->and($me->json('rewards'))->each(fn ($r) => $r->label->toBeString())
        ->and(contractKeys($me->json('referral')))->toBe(['code', 'friend_reward', 'link', 'referrer_reward', 'share_text'])
        ->and($me->json('referral.link'))->toStartWith('https://tienda.co/?ref=')
        ->and($me->json('referral.share_text'))->toContain($me->json('referral.link'))
        ->and($me->headers->get('Cache-Control'))->toContain('no-store');
});

it('me/redeem: cupón o saldo, 401 y 422 con error.code y error.message', function () {
    $coupon = contractPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->couponReward->publicId()])->assertOk();
    // `again` (0.84.0): ya tenía ese cupón sin usar y no se gastaron más puntos. Los suyos vienen en `coupons` de `me`.
    expect(contractKeys($coupon->json()))->toBe(['again', 'balance', 'coupon', 'ok'])->and($coupon->json('again'))->toBeFalse()
        ->and(contractKeys($coupon->json('coupon')))->toBe(['code', 'description', 'expires_at'])
        ->and($coupon->json('coupon.expires_at'))->toMatch('/^\d{4}-\d{2}-\d{2}$/');
    $mine = $this->getJson("/p/{$this->key}/me?token={$this->token}")->assertOk()->json('coupons');
    expect($mine)->toHaveCount(1)->and(contractKeys($mine[0]))->toBe(['code', 'description', 'expires_at', 'id', 'reward_id', 'status'])
        ->and($mine[0]['code'])->toBe($coupon->json('coupon.code'))->and($mine[0]['status'])->toBe('ready')->and($mine[0]['reward_id'])->toBe($this->couponReward->publicId());
    $wallet = contractPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->walletReward->publicId()], '181.50.1.9')->assertOk();
    expect(contractKeys($wallet->json()))->toBe(['again', 'balance', 'ok', 'wallet'])->and(contractKeys($wallet->json('wallet')))->toBe(['balance', 'currency']);
    contractPost($this, 'me/redeem', ['token' => 'x', 'reward_id' => $this->couponReward->publicId()], '181.50.1.10')->assertStatus(401)->assertExactJson(['ok' => false, 'error' => ['code' => 'invalid_token']]);
    $bad = contractPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => 'rw_01JD3QG7Y2V8K6N4M5P9R0S1T2'], '181.50.1.11')->assertStatus(422);
    expect($bad->json('ok'))->toBeFalse()->and(contractKeys($bad->json('error')))->toBe(['code', 'message']);

    // Si la tienda no alcanza a crearlo (0.84.0): `pending` y `message` en lugar del cupón, que después sale en `coupons` de `me`.
    DB::table('coupons_issued')->where('workspace_id', $this->ws->id)->update(['status' => 'redeemed']);
    $this->commerceRun(fn () => app(LoyaltyLedger::class)->earnPoints($this->contact->id, 900, 'campaign', 'contrato-bono-2'));
    Http::swap(new HttpFactory);
    Http::fake(['tienda.co/wp-json/imagina-growth/v1/commands' => fn () => throw new ConnectionException('cURL error 28')]);
    Queue::fake([FinishCoupon::class]);
    $late = contractPost($this, 'me/redeem', ['token' => $this->token, 'reward_id' => $this->couponReward->publicId()], '181.50.1.21')->assertOk();
    expect(contractKeys($late->json()))->toBe(['again', 'balance', 'message', 'ok', 'pending'])->and(contractKeys($late->json('pending')))->toBe(['coupon']);
    $waiting = $this->getJson("/p/{$this->key}/me?token={$this->token}")->assertOk()->json('coupons');
    expect($waiting[0]['status'])->toBe('pending')->and($waiting[0]['code'])->toBeNull()->and($waiting[0]['id'])->toBe($late->json('pending.coupon'));
});

it('me/share: 202 con token y 401 sin él', function () {
    contractPost($this, 'me/share', ['token' => $this->token, 'channel' => 'whatsapp'])->assertStatus(202)->assertExactJson(['ok' => true]);
    contractPost($this, 'me/share', ['token' => 'x', 'channel' => 'whatsapp'], '181.50.1.12')->assertStatus(401)->assertJsonPath('error', 'invalid_token');
});

it('affiliate/code (0.56.0, C4): 200 con el código de la visita, 404 y 422 con error.code (el 502, en AffiliateCodesTest)', function () {
    $this->commerceRun(fn () => Affiliate::query()->create(['name' => 'Ana Creadora', 'kind' => 'influencer', 'link_code' => 'ANA', 'status' => 'active',
        'commission' => ['type' => 'percent', 'value' => '10.00', 'basis' => 'net'],
        'unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10.00', 'expires_in_days' => 7]]));
    ReferralSwitch::forget($this->ws->id);
    $ok = contractPost($this, 'affiliate/code', ['ref' => 'ana', 'aid' => 'aid-ana-123456'])->assertOk();
    expect(contractKeys($ok->json()))->toBe(['code', 'expires_at', 'label', 'name'])
        ->and($ok->json('code'))->toStartWith('ANA-')
        ->and($ok->json('label'))->toBe('10 % de descuento')
        ->and($ok->json('name'))->toBe('Ana')
        ->and($ok->json('expires_at'))->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store');
    expect(contractPost($this, 'affiliate/code', ['ref' => 'ana', 'aid' => 'aid-ana-123456'])->json('code'))->toBe($ok->json('code'));
    contractPost($this, 'affiliate/code', ['ref' => 'nadie', 'aid' => 'aid-ana-123456'], '181.50.1.14')->assertNotFound()->assertExactJson(['ok' => false, 'error' => ['code' => 'not_available']]);
    contractPost($this, 'affiliate/code', ['ref' => 'ana'], '181.50.1.15')->assertStatus(422)->assertExactJson(['ok' => false, 'error' => ['code' => 'invalid_request']]);
});

it('referral/order (0.34.0, W7): `referral` en widgets.json de la página de gracias, 200, 202, 401 y 404 con la forma que lee el navegador', function () {
    $thanks = $this->getJson("/p/{$this->key}/widgets.json?page_type=thankyou&path=/pedido-recibido/300/")->assertOk();
    expect($thanks->json('referral'))->toBe(['friend_reward' => '10% en su primera compra', 'referrer_reward' => '$20.000 de saldo a favor'])
        ->and($this->getJson("/p/{$this->key}/widgets.json?page_type=home&path=/")->json())->not->toHaveKey('referral');

    $order = fn (string $id) => SiteToken::sign($this->secret, ['site' => $this->site->publicId(), 'order' => $id, 'exp' => time() + 3600]);
    $ok = $this->getJson("/p/{$this->key}/referral/order?t=".urlencode($order('300')))->assertOk();
    expect(contractKeys($ok->json()))->toBe(['code', 'friend_reward', 'link', 'referrer_reward', 'share_text'])
        ->and($ok->json('link'))->toStartWith('https://tienda.co/?ref=')
        ->and($ok->json('share_text'))->toContain($ok->json('link'))
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store');
    $this->getJson("/p/{$this->key}/referral/order?t=".urlencode($order('999999')))->assertStatus(202)->assertExactJson(['pending' => true]);
    $this->getJson("/p/{$this->key}/referral/order?t=x")->assertStatus(401)->assertExactJson(['error' => 'invalid_token']);
    contractPost($this, 'referral/order', ['t' => $order('300'), 'channel' => 'whatsapp'])->assertStatus(202)->assertExactJson(['ok' => true]);
    contractPost($this, 'referral/order', ['t' => 'x', 'channel' => 'copy'], '181.50.1.13')->assertStatus(401);
});

it('points y program: públicos, en caché y con la forma documentada', function () {
    $points = $this->getJson("/p/{$this->key}/points?product_id=88&price=100000")->assertOk();
    expect(contractKeys($points->json()))->toBe(['label', 'points'])->and($points->json('points'))->toBeInt()
        ->and($points->headers->get('Cache-Control'))->toContain('public');
    $program = $this->getJson("/p/{$this->key}/program")->assertOk();
    expect(contractKeys($program->json()))->toBe(['active', 'currency_name', 'currency_singular', 'explainer', 'rewards', 'tiers'])
        ->and(contractKeys($program->json('tiers.0')))->toBe(['benefits', 'name'])
        ->and(contractKeys($program->json('rewards.0')))->toBe(['id', 'kind', 'name', 'points']);
});

it('reviews y badges: forma de la lista, medios e insignias', function () {
    $res = $this->getJson("/p/{$this->key}/reviews?product_id=88&page=1&per_page=10")->assertOk();
    expect(contractKeys($res->json()))->toBe(['ai_summary', 'next_page', 'reviews', 'summary', 'write_url'])
        ->and(contractKeys($res->json('summary')))->toBe(['avg', 'count', 'distribution', 'with_media'])
        // «Reseñas que venden» (0.34.0, W10): sin resumen escrito todavía es null; «Escribir reseña» lleva al formulario del hub.
        ->and($res->json('ai_summary'))->toBeNull()
        ->and($res->json('write_url'))->toContain("/r/escribir/{$this->key}?p=88")
        ->and(contractKeys($res->json('reviews.0')))->toBe(['author', 'body', 'created_at', 'id', 'media', 'product_id', 'rating', 'reply', 'title', 'verified'])
        ->and(contractKeys($res->json('reviews.0.media.0')))->toBe(['thumb', 'type', 'url'])
        ->and($res->json('reviews.0.reply'))->toBeString();
    expect($this->getJson("/p/{$this->key}/reviews/badges?product_ids=88,91")->json())->toBe(['88' => ['avg' => 5, 'count' => 1]]);
});

it('/v1/s/config dice qué módulos pinta el plugin', function () {
    $config = $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk();
    // 0.56.0 (C1): `points_checkout` (hay recompensas que no son saldo) y `affiliate_codes` (algún afiliado da códigos únicos); `product_qa` (preguntas de la ficha).
    // 0.57.0: `push` (los avisos del navegador, apagados de fábrica) y, en la raíz, `push` null mientras estén apagados.
    expect($config->json('onsite'))->toBe(['loyalty' => true, 'wallet' => true, 'product_watch' => true, 'reco_product' => false, 'reco_cart' => false, 'points_checkout' => true, 'affiliate_codes' => false, 'product_qa' => true, 'push' => false])
        ->and($config->json())->toHaveKey('push')->and($config->json('push'))->toBeNull()
        // 0.78.0: los niveles VIP con envío gratis (plugin 0.1.27).
        ->and($config->json('loyalty'))->toBe(['free_shipping_tiers' => [$this->commerceRun(fn () => LoyaltyTier::query()->where('name', 'Plata')->firstOrFail()->publicId())]]);
    $this->commerceRun(fn () => LoyaltyProgram::query()->update(['status' => 'paused']));
    expect($this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->json('onsite'))->toBe(['loyalty' => false, 'wallet' => false, 'product_watch' => true, 'reco_product' => false, 'reco_cart' => false, 'points_checkout' => false, 'affiliate_codes' => false, 'product_qa' => true, 'push' => false])
        ->and($this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->json('loyalty'))->toBe(['free_shipping_tiers' => []]);

    // 0.34.0 (W8): las recomendaciones solas en la ficha y en el carrito, si el bloque de cada lugar está encendido.
    $this->commerceRun(fn () => CommerceSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], [
        'recommendations' => ['enabled' => true, 'kinds' => ['complete_cart' => false], 'auto' => ['product' => true, 'cart' => true]],
    ]));
    expect($this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->json('onsite'))->toMatchArray(['reco_product' => true, 'reco_cart' => false]);
});

it('/v1/s/wallet/redeem: cupón con el token de carrito del plugin (hex) y 409 con error.code', function () {
    $body = ['customer_ref' => 'wc:77', 'cart_total' => '20000.00', 'currency' => 'COP', 'cart_token' => 'a3f9c2e1b7d84f0e9c1a2b3c4d5e6f70'];
    $ok = $this->signedJson('POST', '/v1/s/wallet/redeem', $this->site, $this->secret, $body)->assertOk();
    expect(contractKeys($ok->json()))->toBe(['balance', 'coupon'])->and(contractKeys($ok->json('coupon')))->toBe(['amount', 'code', 'expires_at'])
        ->and($ok->json('coupon.amount'))->toBe('20000.00');
    // El mismo carrito pide otra vez: el mismo cupón.
    expect($this->signedJson('POST', '/v1/s/wallet/redeem', $this->site, $this->secret, $body)->json('coupon.code'))->toBe($ok->json('coupon.code'));
    $none = $this->signedJson('POST', '/v1/s/wallet/redeem', $this->site, $this->secret, ['customer_ref' => 'wc:999'] + $body)->assertStatus(409);
    expect($none->json())->toBe(['ok' => false, 'error' => ['code' => 'no_balance']]);
});

it('/v1/s/wallet/release: el cupón apagado devuelve el saldo y lo que falta responde con error.code (0.78.0)', function () {
    $code = $this->signedJson('POST', '/v1/s/wallet/redeem', $this->site, $this->secret, ['customer_ref' => 'wc:77', 'cart_total' => '20000.00', 'currency' => 'COP', 'cart_token' => 'a3f9c2e1b7d84f0e9c1a2b3c4d5e6f70'])->json('coupon.code');
    $release = fn (array $body) => $this->signedJson('POST', '/v1/s/wallet/release', $this->site, $this->secret, $body);
    expect($release(['code' => $code])->assertOk()->json())->toBe(['ok' => true, 'released' => true])
        ->and($release(['customer_ref' => 'wc:77', 'cart_token' => 'a3f9c2e1b7d84f0e9c1a2b3c4d5e6f70'])->assertStatus(202)->json())->toBe(['ok' => true, 'released' => false])
        ->and($release(['code' => 'SALDO-NOEXISTE'])->assertStatus(404)->json())->toBe(['ok' => false, 'error' => ['code' => 'not_found']])
        ->and($release([])->assertStatus(422)->json())->toBe(['ok' => false, 'error' => ['code' => 'invalid_args']]);
});
