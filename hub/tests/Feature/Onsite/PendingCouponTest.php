<?php

use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onsite\Jobs\SendAskedCoupon;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Support\PluginRelease;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * S2 de la auditoría 0.84: quien deja sus datos cuando la tienda no responde (o ya se dieron todos los cupones del día) se
 * quedaba sin cupón y nadie se lo mandaba. Queda pendiente, se termina en la cola y le llega por el canal que dejó.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => PluginRelease::FIRST_PURCHASE])->save();
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    $this->messages = FakeMessageDispatcher::install();
    Queue::fake([FinishCoupon::class]);
    Mail::fake();
    $this->calls = 0;
    $this->storeAnswers = false;
    Http::fake(function ($request) {
        if (! str_contains($request->url(), '/wp-json/')) {
            return null;
        }
        $this->calls++;

        return $this->storeAnswers ? Http::response(['ok' => true, 'data' => ['coupon_id' => (string) $this->calls]]) : throw new ConnectionException('cURL error 28: Operation timed out');
    });
    $this->whatsapp = fn (string $provider = 'zender') => pendingRun($this, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'WhatsApp', 'status' => 'active',
        'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000', 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'x'],
    ]));
    $this->email = fn () => pendingRun($this, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Correo', 'status' => 'active',
        'is_default' => true, 'external_id' => 'tienda.co', 'identity' => 'hola@tienda.co', 'config' => [],
    ]));
});

function pendingRun($test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function pendingWidget($test, string $kind = 'popup', array $patch = []): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => 'Bienvenida', 'kind' => $kind])->assertCreated()->json('id');
    if ($patch !== []) {
        $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", $patch)->assertOk();
    }
    $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$id}/activate")->assertOk();

    return $id;
}

function pendingSubmit($test, string $widget, array $fields, string $aid = 'navegador-1', array $more = []): TestResponse
{
    static $ip = 0;

    return $test->call('POST', "/p/{$test->site->public_key}/widgets/{$widget}/submit", [], [], [],
        ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.1.'.(++$ip % 250 + 1), 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        json_encode(['anonymous_id' => $aid, 'step' => 1, 'fields' => $fields, 'consents' => []] + $more));
}

/** Corre el último trabajo que termina el cupón, y lo que sigue. */
function pendingFinish($test, int $minutes = 6): void
{
    $test->travel($minutes)->minutes();
    pendingRun($test, fn () => app()->call([Queue::pushed(FinishCoupon::class)->last(), 'handle']));
}

function pendingCoupon($test): CouponIssued
{
    return CouponIssued::withoutWorkspaceScope()->where('workspace_id', $test->ws->id)->sole();
}

it('si la tienda no responde, el cupón queda pendiente y le llega por WhatsApp sin que haya aceptado publicidad', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this);
    $res = pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    $coupon = pendingCoupon($this);
    expect($res->json('ok'))->toBeTrue()->and($res->json())->not->toHaveKey('coupon')
        ->and($res->json('message'))->toContain('Estamos creando tu cupón. Te lo enviamos por WhatsApp apenas esté listo.')->not->toContain('{{')
        ->and($res->json('pending'))->toBe(['coupon' => $coupon->publicId(), 'sent_by' => 'whatsapp'])
        ->and($coupon->status)->toBe('pending')
        ->and(pendingRun($this, fn () => WidgetCapture::query()->sole())->coupon_id)->toBe($coupon->id)
        ->and($this->messages->dispatched)->toBe([]);

    // Todavía no responde: se sigue intentando y no se manda nada.
    pendingFinish($this, 1);
    expect($this->messages->dispatched)->toBe([]);

    $this->storeAnswers = true;
    pendingFinish($this);
    expect($coupon->fresh()->status)->toBe('active')->and($this->messages->dispatched)->toHaveCount(1);
    /** @var OutboundMessage $message */
    $message = $this->messages->dispatched[0];
    expect($message->kind)->toBe(MessageKind::Transactional)->and($message->channel->value)->toBe('whatsapp')
        ->and($message->context['text'])->toContain($coupon->code)->toContain('10% de descuento')->toContain('Vence el')->toContain('https://tienda.co');

    // Pedirlo otra vez muestra el mismo código, sin mandar otro mensaje.
    pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk()->assertJsonPath('coupon.code', $coupon->code)->assertJsonMissingPath('pending');
    expect($this->messages->dispatched)->toHaveCount(1);
});

it('a un correo le llega por correo; con el número oficial solo por un chat abierto', function () {
    ($this->email)();
    ($this->whatsapp)('meta_cloud');
    $teaser = pendingWidget($this, 'teaser');
    $res = pendingSubmit($this, $teaser, ['email' => 'eva@ejemplo.com'])->assertOk();
    expect($res->json('pending.sent_by'))->toBe('email')->and($res->json('message'))->toContain('Te lo enviamos a tu correo apenas esté listo.');
    $this->storeAnswers = true;
    pendingFinish($this);
    /** @var OutboundMessage $mail */
    $mail = $this->messages->dispatched[0];
    expect($mail->channel->value)->toBe('email')->and($mail->kind)->toBe(MessageKind::Transactional)
        ->and($mail->context['subject'])->toContain('cupón')->and($mail->context['html'])->toContain(pendingCoupon($this)->code);

    // WhatsApp con el número oficial: sin un chat abierto no se le puede escribir con texto libre, y no se promete.
    $this->storeAnswers = false;
    $popup = pendingWidget($this);
    $res = pendingSubmit($this, $popup, ['phone' => '3001234567'], 'navegador-2')->assertOk();
    expect($res->json('pending.sent_by'))->toBeNull()
        ->and($res->json('message'))->toContain('Vuelve en unos minutos, escribe los mismos datos y lo verás aquí.');
});

it('con el chat de WhatsApp abierto, le llega por ahí', function () {
    $account = ($this->whatsapp)('meta_cloud');
    $w = pendingWidget($this);
    $phone = ['phone' => '3001234567'];
    pendingSubmit($this, $w, $phone)->assertOk();
    pendingRun($this, function () use ($account) {
        $contact = Contact::query()->sole();
        Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
            'last_message_at' => now(), 'window_expires_at' => now()->addHours(20)]);
    });
    $this->storeAnswers = true;
    pendingFinish($this);
    expect($this->messages->dispatched)->toHaveCount(1)->and($this->messages->dispatched[0]->kind)->toBe(MessageKind::Service)
        ->and($this->messages->dispatched[0]->context['text'])->toContain(CouponIssued::withoutWorkspaceScope()->sole()->code);
});

it('mientras está pendiente, enviarlo otra vez no crea otro cupón ni dice que ya lo recibió', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this);
    pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    $calls = $this->calls;
    $again = pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    expect($again->json('pending.coupon'))->toBe(pendingCoupon($this)->publicId())->and($this->calls)->toBe($calls);
    Queue::assertPushed(FinishCoupon::class, 1);
    // Quien no lo reconoce (otro navegador) ve lo mismo.
    expect(pendingSubmit($this, $w, ['phone' => '3001234567'], 'navegador-9')->assertOk()->json('pending.sent_by'))->toBe('whatsapp');
});

it('el navegador pregunta por el cupón y lo muestra si alcanza; entonces no se manda el mensaje de servicio', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this);
    $id = pendingSubmit($this, $w, ['phone' => '3001234567'])->json('pending.coupon');
    $ask = fn (string $coupon, ?string $key = null) => $this->withHeader('Origin', 'https://tienda.co')->getJson('/p/'.($key ?? $this->site->public_key).'/coupons/'.$coupon);
    $ask($id)->assertOk()->assertExactJson(['status' => 'pending'])->assertHeader('Access-Control-Allow-Origin', 'https://tienda.co');

    $this->storeAnswers = true;
    Queue::fake([FinishCoupon::class, SendAskedCoupon::class]);
    pendingRun($this, fn () => app()->call([new FinishCoupon($this->ws->id, pendingCoupon($this)->id, new SendAskedCoupon($this->ws->id, pendingCoupon($this)->id, Contact::query()->sole()->id, ['whatsapp'])), 'handle']));
    $ready = $ask($id)->assertOk();
    $code = pendingCoupon($this)->code;
    expect($ready->json('status'))->toBe('ready')->and($ready->json('coupon.code'))->toBe($code)->and($ready->json('message'))->toContain($code)
        ->and($ready->headers->get('Cache-Control'))->toContain('no-store');
    // El trabajo que lo manda espera unos segundos: ya lo vio en la pantalla.
    $job = Queue::pushed(SendAskedCoupon::class)->sole();
    pendingRun($this, fn () => app()->call([$job, 'handle']));
    expect($this->messages->dispatched)->toBe([]);

    // Ni el de otra tienda, ni uno que no existe, ni pasada una hora.
    [$other] = $this->connectedSite($this->workspaceFor($this->userWith2fa()), 'otra.co');
    $ask($id, $other->public_key)->assertNotFound();
    $ask('cpn_01JD3QG7Y2V8K6N4M5P9R0S1T2')->assertNotFound();
    $this->travel(61)->minutes();
    $ask($id)->assertNotFound();
});

it('pasado el tope del día el cupón se crea después y el dueño recibe un aviso, una sola vez', function () {
    ($this->whatsapp)();
    config(['igr-public.forms.coupons_per_widget_per_day' => 1]);
    $this->storeAnswers = true;
    $w = pendingWidget($this);
    pendingSubmit($this, $w, ['phone' => '3001110001'], 'a1')->assertOk()->assertJsonStructure(['coupon' => ['code']]);
    foreach (['3001110002' => 'a2', '3001110003' => 'a3'] as $phone => $aid) {
        expect(pendingSubmit($this, $w, ['phone' => (string) $phone], $aid)->assertOk()->json('pending.sent_by'))->toBe('whatsapp');
    }
    expect($this->calls)->toBe(1); // a la tienda no se le llamó en la visita
    Mail::assertSent(SiteAlertMail::class, 1);
    Mail::assertSent(SiteAlertMail::class, fn (SiteAlertMail $m) => $m->state === 'coupon_cap' && str_contains($m->render(), 'Bienvenida') && str_contains($m->url, 'en-el-sitio/'.$w));
    pendingFinish($this, 1);
    expect($this->messages->dispatched)->toHaveCount(1);

    // Un robot no puede dejar la cola llena: con el segundo tope se dice que no se pudo, como antes.
    config(['igr-public.forms.coupons_late_per_widget_per_day' => 2]);
    $res = pendingSubmit($this, $w, ['phone' => '3001110004'], 'a4')->assertOk();
    expect($res->json())->not->toHaveKey('pending')->and($res->json('message'))->toContain('No pudimos generar tu cupón');
});

it('la ruleta guarda el premio que salió y su cupón llega después', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this, 'spin_wheel', ['coupon_config' => ['prizes' => [
        ['key' => 'nada', 'label' => 'Sigue intentando', 'weight' => 0, 'coupon' => null],
        ['key' => 'p15', 'label' => '15%', 'weight' => 10, 'coupon' => ['kind' => 'percent', 'amount' => 15, 'expires_in_days' => 2, 'prefix' => 'RULETA']],
    ]]]);
    $res = pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    expect($res->json('prize'))->toBe(['key' => 'p15', 'label' => '15%'])->and($res->json('message'))->toStartWith('Estamos creando tu cupón.');
    pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk()->assertJsonPath('prize.key', 'p15')->assertJsonPath('pending.sent_by', 'whatsapp');
    $this->storeAnswers = true;
    pendingFinish($this);
    expect(pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk()->json('coupon.code'))->toStartWith('RULETA-')
        ->and($this->messages->dispatched)->toHaveCount(1);
});

it('si en tres días no se pudo, la próxima vez que lo pida se le crea uno nuevo', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this);
    pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    pendingFinish($this, 73 * 60);
    expect(pendingCoupon($this)->status)->toBe('failed');
    $this->storeAnswers = true;
    expect(pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk()->json('coupon.code'))->not->toBeNull()
        ->and(CouponIssued::withoutWorkspaceScope()->where('status', 'active')->count())->toBe(1);
});

it('no se le escribe más de tres veces al día al mismo número ni a quien ya compró, y espera si el canal lo aplaza', function () {
    ($this->whatsapp)();
    $w = pendingWidget($this);
    pendingSubmit($this, $w, ['phone' => '3001234567'])->assertOk();
    $coupon = pendingCoupon($this);
    $contact = pendingRun($this, fn () => Contact::query()->sole());
    $coupon->forceFill(['status' => 'active'])->save();
    Queue::fake([FinishCoupon::class, SendAskedCoupon::class]);
    $send = fn () => pendingRun($this, fn () => app()->call([new SendAskedCoupon($this->ws->id, $coupon->id, $contact->id, ['whatsapp']), 'handle']));

    $until = now()->addMinutes(20)->toImmutable();
    $this->messages->respondWith(fn () => DispatchResult::deferred($until, 'rate_limit'));
    $send();
    Queue::assertPushed(SendAskedCoupon::class, fn (SendAskedCoupon $next) => $next->round === 1 && $until->equalTo($next->delay));

    $this->messages->respondWith(null);
    foreach (range(1, 4) as $i) {
        $coupon->forceFill(['id' => strtoupper((string) Str::ulid())])->save();
        $send = fn () => pendingRun($this, fn () => app()->call([new SendAskedCoupon($this->ws->id, $coupon->id, $contact->id, ['whatsapp']), 'handle']));
        $send();
    }
    expect($this->messages->dispatched)->toHaveCount(3);

    $this->travel(25)->hours();
    pendingRun($this, fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '1', 'number' => '1', 'contact_id' => $contact->id,
        'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => '100000.00', 'created_at' => now(), 'paid_at' => now()]));
    $coupon->forceFill(['rules' => ['first_purchase_only' => true]])->save();
    $send();
    expect($this->messages->dispatched)->toHaveCount(3);
});
