<?php

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onsite\Jobs\SendWidgetCoupon;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Onsite\Support\WidgetTemplates;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Referrals\Models\ReferralProgram;
use App\Domain\Sites\Support\PluginRelease;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Flows\Support\FlowFixtures;

// El cupón de un formulario del sitio (0.78.0): uno solo por persona aunque haya un flujo de bienvenida, enviado por el
// canal que dejó y, si es de primera compra, solo para quien no ha comprado.
uses(FlowFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 09:00:00', 'America/Bogota'));
    $this->flowWorld();
    $this->fakeCoupons();
    $this->messages = FakeMessageDispatcher::install();
    $this->site->forceFill(['plugin_version' => PluginRelease::FIRST_PURCHASE])->save();
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
});

function deliveryWidget($test, string $kind, array $patch = []): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => "Widget {$kind}", 'kind' => $kind])->assertCreated()->json('id');
    if ($patch !== []) {
        $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", $patch)->assertOk();
    }
    $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$id}/activate")->assertOk();

    return $id;
}

function deliverySubmit($test, string $widgetId, array $fields, array $consents = [], int $step = 1, ?string $aid = null, array $more = []): TestResponse
{
    return $test->call('POST', "/p/{$test->site->public_key}/widgets/{$widgetId}/submit", [], [], [],
        ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.1.2', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['anonymous_id' => $aid ?? 'anon-'.md5(json_encode($fields)), 'step' => $step, 'fields' => $fields, 'consents' => $consents] + $more));
}

function deliveryInWs($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function deliveryPaidOrder($test, Contact $contact): void
{
    deliveryInWs($test, fn () => Order::query()->create(['workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) random_int(1000, 99999),
        'number' => '1', 'contact_id' => $contact->id, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => '100000.00', 'created_at' => now(), 'paid_at' => now()]));
}

it('con el flujo de bienvenida activo la persona recibe un solo cupón: el que vio en el formulario', function () {
    deliveryInWs($this, fn () => app(CreateFlowFromLibrary::class)->handle('welcome', true));
    $w = deliveryWidget($this, 'popup');

    $code = deliverySubmit($this, $w, ['phone' => '3157654321'], ['whatsapp' => true])->assertOk()->json('coupon.code');
    // El flujo arrancó con el consentimiento, antes de que la tienda creara el cupón: lo espera en vez de crear otro.
    expect(deliveryInWs($this, fn () => FlowRun::query()->sole())->status)->toBe('waiting')->and($this->messages->dispatched)->toBe([]);
    $this->travel(1)->minutes();
    $this->artisan('igr:flows:tick')->assertSuccessful();

    expect(deliveryInWs($this, fn () => CouponIssued::query()->count()))->toBe(1)
        ->and($this->messages->dispatched)->toHaveCount(1)
        ->and($this->messages->dispatched[0]->context['cupon'])->toMatchArray(['codigo' => $code, 'descuento' => '10%', 'vence' => '2026-11-24']);
});

it('si la tienda no pudo crear el cupón del formulario, el del flujo queda como el de la persona', function () {
    deliveryInWs($this, fn () => app(CreateFlowFromLibrary::class)->handle('welcome', true));
    $w = deliveryWidget($this, 'popup');
    deliverySubmit($this, $w, ['phone' => '3157654321'], ['whatsapp' => true])->assertOk();
    deliveryInWs($this, function () {
        WidgetCapture::query()->update(['coupon_id' => null]);
        CouponIssued::query()->delete();
    });
    foreach (range(1, 4) as $i) {
        $this->travel(1)->minutes();
        $this->artisan('igr:flows:tick')->assertSuccessful();
    }
    $code = $this->messages->dispatched[0]->context['cupon']['codigo'];
    expect(deliverySubmit($this, $w, ['phone' => '3157654321'])->assertOk()->json('coupon.code'))->toBe($code)
        ->and(deliveryInWs($this, fn () => CouponIssued::query()->count()))->toBe(1);
});

it('sin un flujo que lo reparta, el cupón llega por el canal que dejó, como marketing y una sola vez', function () {
    $w = deliveryWidget($this, 'popup');
    $code = deliverySubmit($this, $w, ['phone' => '3157654321'], ['whatsapp' => true])->assertOk()->json('coupon.code');
    expect($this->messages->dispatched)->toHaveCount(1);
    /** @var OutboundMessage $message */
    $message = $this->messages->dispatched[0];
    expect($message->channel->value)->toBe('whatsapp')->and($message->kind)->toBe(MessageKind::Marketing)
        ->and($message->context['cupon'])->toMatchArray(['codigo' => $code, 'descuento' => '10%']);
    deliverySubmit($this, $w, ['phone' => '3157654321'], ['whatsapp' => true])->assertOk()->assertJsonPath('coupon.code', $code);
    expect($this->messages->dispatched)->toHaveCount(1);

    // Un formulario por correo, por correo.
    $teaser = deliveryWidget($this, 'teaser');
    deliverySubmit($this, $teaser, ['email' => 'eva@ejemplo.com'], ['email' => true])->assertOk();
    expect($this->messages->dispatched)->toHaveCount(2)->and($this->messages->dispatched[1]->channel->value)->toBe('email');
});

it('si la política lo aplaza se intenta otra vez a esa hora, y no sale si el cupón ya se usó', function () {
    $w = deliveryWidget($this, 'popup');
    deliverySubmit($this, $w, ['phone' => '3157654321'], [])->assertOk();
    $this->messages->dispatched = [];
    $contact = deliveryInWs($this, fn () => Contact::query()->where('phone_bidx', '!=', $this->contact->phone_bidx)->sole());
    $widgetId = deliveryInWs($this, fn () => OnsiteWidget::findByPublicId($w)->id);
    $until = now()->addHours(20)->toImmutable();
    $fake = FakeMessageDispatcher::install()->respondWith(fn () => DispatchResult::deferred($until, 'quiet_hours'));
    Queue::fake([SendWidgetCoupon::class]);
    $job = new SendWidgetCoupon($this->ws->id, $widgetId, $contact->id, ['whatsapp']);
    deliveryInWs($this, fn () => app()->call([$job, 'handle']));
    Queue::assertPushed(SendWidgetCoupon::class, fn (SendWidgetCoupon $next) => $next->round === 1 && $until->equalTo($next->delay));

    $fake->respondWith(null);
    deliveryInWs($this, fn () => CouponIssued::query()->update(['status' => 'redeemed']));
    deliveryInWs($this, fn () => app()->call([$job, 'handle']));
    expect($fake->dispatched)->toBe([]);
});

it('con doble opt-in el cupón llega al correo cuando la persona lo confirma', function () {
    $w = deliveryWidget($this, 'teaser', ['consent_config' => ['channels' => ['email'], 'double_opt_in' => true]]);
    $this->messages->respondWith(fn (OutboundMessage $m) => $m->kind === MessageKind::Marketing
        && DB::table('contact_consents')->where('contact_id', $m->contactId)->where('status', 'granted')->doesntExist() ? DispatchResult::denied('no_consent') : null);
    $code = deliverySubmit($this, $w, ['email' => 'eva@ejemplo.com'], ['email' => true])->assertOk()->json('coupon.code');
    expect($this->messages->dispatched)->toHaveCount(1); // solo la confirmación
    $this->post(parse_url($this->messages->dispatched[0]->context['enlaces']['confirmar'], PHP_URL_PATH))->assertOk();
    expect($this->messages->dispatched)->toHaveCount(2)->and($this->messages->dispatched[1]->context['cupon']['codigo'])->toBe($code);
});

it('«solo para la primera compra»: a quien ya compró no le da cupón ni lo mete a la bienvenida, y el navegador lo sabe', function () {
    deliveryInWs($this, fn () => app(CreateFlowFromLibrary::class)->handle('welcome', true));
    // Ya la conocemos por otro formulario sin regalo y ya compró.
    $form = deliveryWidget($this, 'embedded_form', ['variants' => [['content' => ['title' => 'Hola', 'cta' => 'Ok', 'success' => 'Listo', 'fields' => [['key' => 'phone', 'required' => true]]]]]]);
    deliverySubmit($this, $form, ['phone' => '3157654321'])->assertOk();
    deliveryPaidOrder($this, deliveryInWs($this, fn () => Contact::query()->whereKeyNot($this->contact->id)->sole()));

    $w = deliveryWidget($this, 'popup');
    $res = deliverySubmit($this, $w, ['phone' => '3157654321'], ['whatsapp' => true])->assertOk();
    expect($res->json())->not->toHaveKey('coupon')->and($res->json('message'))->toContain('solo para la primera compra');
    $run = deliveryInWs($this, fn () => FlowRun::query()->sole());
    expect($run->exit_reason)->toBe('filter')->and($this->messages->dispatched)->toBe([])
        ->and(deliveryInWs($this, fn () => CouponIssued::query()->count()))->toBe(0);

    $public = collect($this->getJson("/p/{$this->site->public_key}/widgets.json?page_type=home")->json('widgets'))->firstWhere('id', $w);
    expect($public['targeting']['no_buyers'])->toBeTrue()
        ->and($this->getJson("/p/{$this->site->public_key}/visitor.json?aid=anon-".md5(json_encode(['phone' => '3157654321'])))->json('buyer'))->toBeTrue()
        ->and($this->getJson("/p/{$this->site->public_key}/visitor.json?aid=nadie")->json('buyer'))->toBeFalse();

    // Sin la casilla, el cupón es para todos y visitor.json no dice nada de sus compras.
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w}", ['coupon_config' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10', 'first_purchase_only' => false]])->assertOk();
    expect(deliverySubmit($this, $w, ['phone' => '3157654321'])->assertOk()->json('coupon.code'))->not->toBeNull()
        ->and($this->getJson("/p/{$this->site->public_key}/visitor.json?aid=nadie")->json())->not->toHaveKey('buyer');
});

/** Lo que ve quien llenó el formulario, sin lo que cambia en cada cupón: el código. */
function deliverySeen(TestResponse $res): array
{
    $json = $res->json();
    foreach (['coupon', 'referral_coupon'] as $key) {
        if (isset($json[$key])) {
            $json['message'] = str_replace($json[$key]['code'], 'CODIGO', $json['message']);
            $json[$key]['code'] = 'CODIGO';
        }
    }

    return ['status' => $res->status()] + $json;
}

it('escribir los datos de quien ya compró no lo delata: la respuesta y visitor.json son los de alguien nuevo', function (array $widget, array $fields, array $new, array $consents) {
    deliveryInWs($this, fn () => app(CreateFlowFromLibrary::class)->handle('welcome', true));
    // Cliente con correo, WhatsApp y el correo ya confirmado; su cupón del mismo formulario ya se usó.
    $w = deliveryWidget($this, ...$widget);
    deliverySubmit($this, $w, $fields, [], aid: 'navegador-suyo')->assertOk();
    $buyer = deliveryInWs($this, fn () => Contact::query()->whereKeyNot($this->contact->id)->sole());
    deliveryPaidOrder($this, $buyer);
    foreach (['email', 'whatsapp'] as $channel) {
        deliveryInWs($this, fn () => app(RecordConsent::class)->handle($this->ws, $buyer->id, $channel, 'marketing', 'granted', 'checkout', 'v1', now()->toImmutable()));
    }
    deliveryInWs($this, fn () => CouponIssued::query()->update(['status' => 'redeemed']));
    deliveryInWs($this, fn () => FlowRun::query()->delete());
    $this->messages->dispatched = [];
    $this->travel(1)->days();

    $visitor = fn (string $aid) => $this->getJson("/p/{$this->site->public_key}/visitor.json?aid={$aid}")->assertOk()->json();
    $mine = deliverySubmit($this, $w, $new, $consents, aid: 'navegador-nuevo');
    $other = deliverySubmit($this, $w, $fields, $consents, aid: 'navegador-ajeno');
    expect(deliverySeen($other))->toBe(deliverySeen($mine))->and($other->status())->toBe(200)->and($other->json('coupon.code'))->not->toBeNull()
        ->and($visitor('navegador-ajeno'))->toBe($visitor('navegador-nuevo'))->and($visitor('navegador-ajeno')['buyer'] ?? false)->toBeFalse();
    // Enviarlo otra vez tampoco: cada uno ve el código que ya tenía.
    $again = deliverySubmit($this, $w, $fields, $consents, aid: 'navegador-ajeno');
    expect(deliverySeen($again))->toBe(deliverySeen(deliverySubmit($this, $w, $new, $consents, aid: 'navegador-nuevo')))
        ->and($again->json('coupon.code'))->toBe($other->json('coupon.code'));
    // El cupón es de primera compra (lo revisa la tienda) y a quien ya compró no se le escribe ni se le anuncia en el flujo.
    $spec = deliveryInWs($this, fn () => CouponIssued::query()->where('code', $other->json('coupon.code'))->sole());
    $this->travel(5)->minutes();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect($spec->rules['first_purchase_only'])->toBeTrue()
        ->and(collect($this->messages->dispatched)->filter(fn (OutboundMessage $m) => $m->contactId === $buyer->id && $m->kind === MessageKind::Marketing)->all())->toBe([]);

    // Desde su navegador sí se le reconoce: no recibe otro cupón.
    $own = deliverySubmit($this, $w, $fields, [], aid: 'navegador-suyo');
    expect($own->json())->not->toHaveKey('coupon')->and($visitor('navegador-suyo')['buyer'] ?? null)->toBe(isset($visitor('navegador-nuevo')['buyer']) ? true : null);
})->with([
    'popup de primera compra' => [['popup'], ['phone' => '3157654321'], ['phone' => '3157650000'], ['whatsapp' => true]],
    'cupón para todos, ya usado' => [['popup', ['coupon_config' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10', 'first_purchase_only' => false]]],
        ['phone' => '3157654321'], ['phone' => '3157650000'], ['whatsapp' => true]],
    'correo con doble opt-in' => [['teaser', ['consent_config' => ['channels' => ['email'], 'double_opt_in' => true]]], ['email' => 'eva@ejemplo.com'], ['email' => 'nueva@ejemplo.com'], ['email' => true]],
    'ruleta' => [['spin_wheel', ['coupon_config' => ['prizes' => [['key' => 'nada', 'label' => 'Casi', 'weight' => 0, 'coupon' => null], ['key' => 'p15', 'label' => '15%', 'weight' => 10, 'coupon' => ['kind' => 'percent', 'amount' => 15, 'expires_in_days' => 2, 'prefix' => 'RULETA']]]]]],
        ['phone' => '3157654321'], ['phone' => '3157650000'], ['whatsapp' => true]],
]);

it('con un plugin que no revisa la primera compra, un cupón usado no se cambia por otro y tampoco dice que se usó', function () {
    $this->site->forceFill(['plugin_version' => '0.1.25'])->save();
    $w = deliveryWidget($this, 'popup');
    deliverySubmit($this, $w, ['phone' => '3157654321'], aid: 'navegador-suyo')->assertOk();
    deliveryInWs($this, fn () => CouponIssued::query()->update(['status' => 'redeemed']));

    $other = deliverySubmit($this, $w, ['phone' => '3157654321'], aid: 'navegador-ajeno')->assertStatus(409);
    expect($other->json('message'))->toBe('Con esos datos ya se pidió el cupón de esta promoción.')
        ->and(deliveryInWs($this, fn () => CouponIssued::query()->count()))->toBe(1);
});

it('el regalo del amigo tampoco delata a quien ya compró', function () {
    deliveryInWs($this, function () {
        ReferralProgram::query()->create(['workspace_id' => $this->ws->id, 'status' => 'active', 'referrer_reward' => [], 'friend_reward' => ['kind' => 'percent', 'amount' => 10, 'expires_days' => 30], 'rules' => []]);
        $this->contact->forceFill(['referral_code' => 'ANA7K2'])->save();
    });
    $form = deliveryWidget($this, 'embedded_form', ['variants' => [['content' => ['title' => 'Hola', 'cta' => 'Ok', 'success' => 'Listo', 'fields' => [['key' => 'phone', 'required' => true]]]]]]);
    deliverySubmit($this, $form, ['phone' => '3157654321'], aid: 'navegador-suyo')->assertOk();
    deliveryPaidOrder($this, deliveryInWs($this, fn () => Contact::query()->whereKeyNot($this->contact->id)->sole()));

    $w = deliveryWidget($this, 'referral_welcome');
    $send = fn (string $phone, string $aid) => deliverySubmit($this, $w, ['phone' => $phone], aid: $aid, more: ['referral_code' => 'ANA7K2'])->assertOk();
    $new = $send('3157650000', 'navegador-nuevo');
    $other = $send('3157654321', 'navegador-ajeno');
    expect(deliverySeen($other))->toBe(deliverySeen($new))->and($other->json('coupon.code'))->toStartWith('AMIGO-')
        ->and($send('3157654321', 'navegador-ajeno')->json('coupon.code'))->toBe($other->json('coupon.code'))
        ->and(deliveryInWs($this, fn () => CouponIssued::query()->where('code', $other->json('coupon.code'))->sole())->rules['first_purchase_only'])->toBeTrue()
        ->and(deliveryInWs($this, fn () => Referral::query()->count()))->toBe(1)
        ->and($send('3157654321', 'navegador-suyo')->json())->not->toHaveKey('coupon');
});

it('los textos de fábrica no prometen un envío y la casilla de primera compra sale encendida donde el título lo dice', function () {
    foreach (OnsiteWidget::KINDS as $kind) {
        $defaults = WidgetSchema::defaults($kind);
        $all = json_encode($defaults['content'], JSON_UNESCAPED_UNICODE);
        expect($all)->not->toMatch('/te (lo )?envi(o|amos)/iu');
        if ($kind !== 'referral_welcome' && isset($defaults['coupon_config']['enabled']) && $defaults['coupon_config']['enabled']) {
            expect($defaults['coupon_config']['first_purchase_only'])->toBe(str_contains($all, 'primera compra'));
        }
    }
    $exit = deliveryInWs($this, fn () => WidgetTemplates::overrides('exit_coupon', $this->ws));
    expect($exit['content']['body'])->not->toContain('enviamos')->and($exit['coupon_config']['first_purchase_only'])->toBeFalse();
});

it('la migración cambia los textos de fábrica guardados, no los del negocio, y se puede deshacer', function () {
    $row = fn (string $title, string $body, array $coupon): string => tap(strtoupper((string) Str::ulid()), fn (string $id) => DB::table('onsite_widgets')->insert([
        'id' => $id, 'workspace_id' => $this->ws->id, 'name' => 'x', 'kind' => 'popup', 'status' => 'active', 'content' => json_encode(['title' => $title, 'body' => $body]),
        'variants' => json_encode([['key' => 'a', 'weight' => 100, 'design' => [], 'content' => ['title' => $title, 'body' => $body]]]),
        'coupon_config' => json_encode($coupon), 'created_at' => now(), 'updated_at' => now(),
    ]));
    $old = 'Déjanos tu WhatsApp y te enviamos el cupón al instante.';
    $factory = $row('10% en tu primera compra', $old, ['enabled' => true, 'kind' => 'percent', 'amount' => '10']);
    $own = $row('Regalo de temporada', 'Te enviamos una sorpresa.', ['enabled' => true, 'kind' => 'percent', 'amount' => '10']);
    $read = fn (string $id): array => array_map(fn ($v) => json_decode((string) $v, true), (array) DB::table('onsite_widgets')->where('id', $id)->first(['content', 'variants', 'coupon_config']));
    $before = $read($own);

    $migration = require database_path('migrations/2027_09_28_780501_state_widget_coupon_delivery.php');
    $migration->up();
    $after = $read($factory);
    expect($after['content']['body'])->toBe('Déjanos tu WhatsApp y recibe tu cupón al instante.')
        ->and($after['variants'][0]['content']['body'])->toBe('Déjanos tu WhatsApp y recibe tu cupón al instante.')
        ->and($after['coupon_config']['first_purchase_only'])->toBeTrue()
        ->and($read($own))->toBe($before);
    $migration->down();
    expect($read($factory)['content']['body'])->toBe($old)->and($read($factory)['coupon_config'])->not->toHaveKey('first_purchase_only');
});
