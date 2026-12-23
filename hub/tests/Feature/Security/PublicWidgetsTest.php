<?php

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * 0.67.0, auditoría B6: los formularios del sitio (popups, formularios, ruleta) piden señales de persona y tienen topes.
 * Un script ya no crea contactos, cupones únicos en la tienda ni mensajes a números ajenos en bucle: sin user agent de
 * navegador o desde otra página no se acepta; un mismo correo o WhatsApp tiene tope al día; los cupones tienen tope por
 * widget al día y por sitio por minuto.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    FakeMessageDispatcher::install();
    Queue::fake([FinishCoupon::class]);
    $this->issued = new ArrayObject;
    $test = $this;
    app()->instance(CouponIssuer::class, new class($test) implements CouponIssuer
    {
        public function __construct(private $test) {}

        public function issue(CouponSpec $spec): CouponIssued
        {
            // Pasado el tope no se le llama a la tienda en la visita (0.84.0): el cupón queda pendiente.
            $now = $spec->maxSeconds > 0;
            if ($now) {
                $this->test->issued[] = $spec;
            }
            $coupon = CouponIssued::query()->create([
                'workspace_id' => $this->test->ws->id, 'site_id' => $spec->siteId, 'code' => $spec->prefix.($now ? '-PRUEBA'.count($this->test->issued) : '-LUEGO'),
                'contact_id' => $spec->contactId, 'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId,
                'kind' => $spec->kind, 'amount' => $spec->amount, 'status' => $now ? 'active' : 'pending', 'expires_at' => now()->addDays($spec->expiresInDays),
            ]);

            return $now ? $coupon : throw new CouponIssueException('Después', coupon: $coupon);
        }
    });
    $id = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => 'Bienvenida', 'kind' => 'popup'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$id}/activate")->assertOk();
    $this->widget = $id;
    $this->contacts = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->count());
});

function pubWidgetSubmit($test, array $body, array $server = []): TestResponse
{
    return $test->call('POST', "/p/{$test->key}/widgets/{$test->widget}/submit", [], [], [],
        $server + ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.1.2',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148'],
        (string) json_encode($body + ['step' => 1, 'consents' => ['whatsapp' => true]]));
}

it('no acepta envíos de un script, de otra página ni con el campo trampa lleno', function () {
    $body = ['anonymous_id' => 'aid-robot-0001', 'fields' => ['phone' => '3001234567']];
    pubWidgetSubmit($this, $body, ['HTTP_USER_AGENT' => 'python-requests/2.31'])->assertStatus(403)->assertJsonPath('error', 'forbidden');
    pubWidgetSubmit($this, $body, ['HTTP_USER_AGENT' => ''])->assertStatus(403);
    pubWidgetSubmit($this, $body, ['HTTP_ORIGIN' => 'https://atacante.co'])->assertStatus(403);
    pubWidgetSubmit($this, $body + ['website' => 'https://spam.example'])->assertOk()->assertJsonPath('ok', true);

    expect(($this->contacts)())->toBe(0)->and($this->issued)->toHaveCount(0);
});

it('un mismo WhatsApp no se puede mandar más veces al día que el tope', function () {
    config(['igr-public.forms.per_destination_per_day' => 2]);
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-uno-00001', 'fields' => ['phone' => '3001234567']])->assertOk();
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-dos-00002', 'fields' => ['phone' => '3001234567']], ['REMOTE_ADDR' => '181.50.2.2'])->assertOk()->assertJsonPath('coupon.code', 'BIENVENIDA-PRUEBA1'); // el mismo cupón (0.78.0)
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-tres-0003', 'fields' => ['phone' => '3001234567']], ['REMOTE_ADDR' => '181.50.3.3'])
        ->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'rate_limited');

    // Otro número sí pasa.
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-cuatro-04', 'fields' => ['phone' => '3109876543']], ['REMOTE_ADDR' => '181.50.3.3'])->assertOk();
});

it('los cupones únicos tienen tope por widget al día: pasado el tope la captura queda y el cupón se crea después, con otro tope', function () {
    config(['igr-public.forms.coupons_per_widget_per_day' => 2, 'igr-public.forms.coupons_late_per_widget_per_day' => 1]);
    $submit = fn (int $i) => pubWidgetSubmit($this, ['anonymous_id' => 'aid-visita-000'.$i, 'fields' => ['phone' => '300111000'.$i]], ['REMOTE_ADDR' => '181.60.0.'.$i])->assertOk();
    $submit(1);
    $submit(2);
    $late = $submit(3);
    $none = $submit(4);

    expect($this->issued)->toHaveCount(2)->and(($this->contacts)())->toBe(4)
        ->and($late->json('coupon'))->toBeNull()->and($late->json('pending'))->toHaveKeys(['coupon', 'sent_by'])->and($late->json('message'))->toContain('Estamos creando tu cupón')
        ->and($none->json())->not->toHaveKeys(['coupon', 'pending'])->and($none->json('message'))->toContain('No pudimos generar tu cupón');
    Queue::assertPushed(FinishCoupon::class, 1);
});

it('los cupones únicos tienen tope por sitio por minuto', function () {
    config(['igr-public.forms.coupons_per_site_per_minute' => 1]);
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-visita-0001', 'fields' => ['phone' => '3001110001']])->assertOk()->assertJsonPath('coupon.code', 'BIENVENIDA-PRUEBA1');
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-visita-0002', 'fields' => ['phone' => '3001110002']], ['REMOTE_ADDR' => '181.60.0.2'])->assertOk()->assertJsonMissingPath('coupon');
    $this->travel(61)->seconds();
    pubWidgetSubmit($this, ['anonymous_id' => 'aid-visita-0003', 'fields' => ['phone' => '3001110003']], ['REMOTE_ADDR' => '181.60.0.3'])->assertOk()->assertJsonPath('coupon.code', 'BIENVENIDA-PRUEBA2');
    expect($this->issued)->toHaveCount(2);
});

it('«avísame» tampoco acepta envíos de un script ni de otra página', function () {
    $watch = fn (array $server) => $this->call('POST', "/p/{$this->key}/watch", [], [], [], $server + ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co'],
        (string) json_encode(['product_id' => '88', 'kind' => 'back_in_stock', 'phone' => '3001234567', 'consents' => ['whatsapp' => true]]));

    $watch(['HTTP_USER_AGENT' => 'curl/8.4.0'])->assertStatus(403);
    $watch(['HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_ORIGIN' => 'https://atacante.co'])->assertStatus(403);
    expect(($this->contacts)())->toBe(0);
});
