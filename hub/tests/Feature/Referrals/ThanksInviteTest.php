<?php

use App\Domain\Identity\SiteToken;
use App\Domain\Referrals\Models\ReferralProgram;
use App\Domain\Referrals\Support\ProgramSettings;
use App\Domain\Referrals\Support\ReferralSwitch;
use App\Domain\Reviews\Models\Review;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * 0.34.0, revisión de módulos W7: invitar a referir en la página de gracias del pedido (`referral` de widgets.json y
 * `GET|POST /p/{clave}/referral/order` con el token del pedido) y en la de la reseña (`/r/{token}/gracias`).
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    Storage::fake('local');
    Http::fake(['tienda.co/*' => Http::response(['ok' => true, 'data' => ['comment_id' => '551']])]);
    $this->site->forceFill(['domains' => ['tienda.co']])->save();
});

/** Programa activo guardado como lo guarda el panel (renueva la caché de widgets.json). */
function thanksProgram(object $test, array $rules = [], string $status = 'active'): void
{
    $test->actingAs($test->owner)->putJson('/api/w/'.$test->ws->publicId().'/referrals/program', [
        'status' => $status,
        'friend_reward' => ['kind' => 'percent', 'amount' => 10, 'expires_days' => 30, 'minimum_amount' => null],
        'referrer_reward' => ['type' => 'wallet', 'amount' => 20000],
        'rules' => $rules + ['min_order' => null, 'monthly_limit' => 10, 'return_days' => 15, 'qualify_on' => 'completed', 'review_suspicious' => true, 'signal_window_days' => 30],
        'share_text' => 'Te regalo {regalo} en {tienda}: {enlace}',
    ])->assertOk();
}

function thanksOrderToken(object $test, string $order, int $ttl = 3600): string
{
    return SiteToken::sign($test->secret, ['site' => $test->site->publicId(), 'order' => $order, 'exp' => time() + $ttl]);
}

it('widgets.json trae la invitación solo en la página de gracias, con el programa activo y la regla encendida', function () {
    $widgets = fn (string $page) => $this->getJson('/p/'.$this->site->public_key.'/widgets.json?page_type='.$page.'&path=/finalizar-compra/pedido-recibido/1234/');

    expect($widgets('thankyou')->assertOk()->json())->not->toHaveKey('referral');

    thanksProgram($this);
    $referral = $widgets('thankyou')->json('referral');
    expect($referral)->toBe(['friend_reward' => '10% en su primera compra', 'referrer_reward' => '$ 20.000 de saldo a favor'])
        ->and($widgets('product')->json())->not->toHaveKey('referral');

    // Apagar la invitación se ve en la siguiente petición (la caché de widgets.json se renueva al guardar).
    thanksProgram($this, ['invite_on_thanks' => false]);
    expect($widgets('thankyou')->json())->not->toHaveKey('referral')
        ->and($this->reviewsInWs(fn () => ReferralProgram::query()->value('rules'))['invite_on_thanks'])->toBeFalse();
    thanksProgram($this, ['invite_on_thanks' => true], 'paused');
    expect($widgets('thankyou')->json())->not->toHaveKey('referral');

    // El panel la muestra encendida de fábrica y avisa de los sitios con un plugin anterior a la 0.1.12.
    $program = $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/referrals/program')->assertOk();
    expect($program->json('rules.invite_on_thanks'))->toBeTrue()
        ->and($program->json('plugin.version'))->toBe('0.1.12')
        ->and($program->json('plugin.old_sites'))->toHaveCount(1)
        ->and(ProgramSettings::defaultRules()['invite_on_thanks'])->toBeTrue();
});

it('da el enlace del comprador con el token del pedido, espera si el pedido no ha llegado y cuenta lo que comparte', function () {
    thanksProgram($this);
    $url = '/p/'.$this->site->public_key.'/referral/order';
    $headers = ['HTTP_ORIGIN' => 'https://tienda.co'];

    // Pedido que aún no llega al hub: 202 para que el navegador vuelva a preguntar.
    $this->call('GET', $url, ['t' => thanksOrderToken($this, '9999')], [], [], $headers)->assertStatus(202)->assertJson(['pending' => true])
        ->assertHeader('Access-Control-Allow-Origin', 'https://tienda.co');
    // Token adulterado, vencido o sin pedido: 401.
    $this->call('GET', $url, ['t' => 'falso.'.str_repeat('0', 64)])->assertStatus(401);
    $this->call('GET', $url, ['t' => thanksOrderToken($this, '1234', -10)])->assertStatus(401);
    $this->call('GET', $url, ['t' => SiteToken::sign($this->secret, ['site' => $this->site->publicId(), 'ref' => 'wc:1', 'exp' => time() + 60])])->assertStatus(401);

    // El pedido 1234 entra por la ingesta: el enlace de quien compró.
    $this->reviewsOrder('1234');
    $ok = $this->call('GET', $url, ['t' => thanksOrderToken($this, '1234')], [], [], $headers)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $code = (string) $ok->json('code');
    expect($code)->not->toBe('')
        ->and($ok->json('link'))->toBe('https://tienda.co/?ref='.$code)
        ->and($ok->json('share_text'))->toContain('10%')->toContain('?ref='.$code)
        ->and($ok->json('friend_reward'))->toBe('10% en su primera compra');

    $share = fn (array $body) => $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'] + $headers, json_encode($body));
    $share(['t' => thanksOrderToken($this, '1234'), 'channel' => 'whatsapp'])->assertStatus(202);
    $share(['t' => 'falso.'.str_repeat('0', 64), 'channel' => 'whatsapp'])->assertStatus(401);
    $rows = $this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'referral.shared'");
    expect($rows)->toHaveCount(1)
        ->and(json_decode($rows[0]['p'], true))->toEqualCanonicalizing(['referral_code' => $code, 'channel' => 'whatsapp'])
        ->and(DB::table('referral_fingerprints')->where('workspace_id', $this->ws->id)->where('kind', 'ip')->count())->toBeGreaterThan(0);

    // Con la invitación apagada no hay enlace.
    thanksProgram($this, ['invite_on_thanks' => false]);
    $this->call('GET', $url, ['t' => thanksOrderToken($this, '1234')])->assertStatus(404)->assertJson(['error' => 'program_inactive']);
});

it('no da el enlace de un pedido de otro sitio ni de otro espacio de trabajo', function () {
    thanksProgram($this);
    [$otherSite, $otherSecret] = $this->connectedSite($this->ws);
    // El token del otro sitio no sirve con la clave de este, y el pedido 1234 no existe en el otro sitio.
    $otherToken = SiteToken::sign($otherSecret, ['site' => $otherSite->publicId(), 'order' => '1234', 'exp' => time() + 3600]);
    $this->call('GET', '/p/'.$this->site->public_key.'/referral/order', ['t' => $otherToken])->assertStatus(401);
    $this->call('GET', '/p/'.$otherSite->public_key.'/referral/order', ['t' => $otherToken])->assertStatus(202);

    $otherOwner = $this->userWith2fa();
    $otherWs = $this->workspaceFor($otherOwner, 'Otra tienda');
    [$foreign, $foreignSecret] = $this->connectedSite($otherWs);
    $this->call('GET', '/p/'.$foreign->public_key.'/referral/order', ['t' => SiteToken::sign($foreignSecret, ['site' => $foreign->publicId(), 'order' => '1234', 'exp' => time() + 3600])])
        ->assertStatus(404);
    $this->call('GET', '/p/pk_'.str_repeat('0', 32).'/referral/order', ['t' => thanksOrderToken($this, '1234')])->assertStatus(404);
});

it('la página de gracias de la reseña invita a referir con «Comparte por WhatsApp» y cuenta el clic', function () {
    $path = $this->reviewsFormPath($this->request = $this->reviewsSentRequest());
    $this->post($path, ['product' => '88', 'rating' => 5, 'body' => 'Excelente pintura', 'author_name' => 'Ana'])->assertStatus(303);
    $review = $this->reviewsInWs(fn () => Review::query()->latest('created_at')->firstOrFail());

    // Sin programa no hay invitación.
    $this->get($path.'/gracias?rv='.$review->publicId())->assertOk()->assertDontSee('Comparte por WhatsApp');
    $this->post($path.'/compartir', [], ['CONTENT_TYPE' => 'text/plain'])->assertStatus(404);

    thanksProgram($this);
    ReferralSwitch::forget($this->ws->id);
    $page = $this->get($path.'/gracias?rv='.$review->publicId())->assertOk()
        ->assertSee('Comparte por WhatsApp')
        ->assertSee('Tu amigo recibe 10% en su primera compra y tú recibes $ 20.000 de saldo a favor cuando compre.')
        ->assertSee('Copiar enlace');
    $html = (string) $page->getContent();
    expect(preg_match('#https://wa\.me/\?text=([^"]+)"#', $html, $m))->toBe(1)
        ->and(rawurldecode(html_entity_decode($m[1])))->toContain('https://tienda.co/?ref=');

    $this->call('POST', $path.'/compartir', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['channel' => 'whatsapp']))->assertStatus(202);
    $rows = $this->chRows($this->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'referral.shared'");
    expect($rows)->toHaveCount(1)->and(json_decode($rows[0]['p'], true)['channel'])->toBe('whatsapp');

    thanksProgram($this, ['invite_on_thanks' => false]);
    $this->get($path.'/gracias?rv='.$review->publicId())->assertOk()->assertDontSee('Comparte por WhatsApp');
});
