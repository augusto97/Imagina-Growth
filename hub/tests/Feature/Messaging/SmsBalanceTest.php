<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Messaging\Channels\Sms\SmsBalance;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El saldo de las cuentas de SMS (0.80.0, modulos.md M07): Twilio se prueba al conectar, «Comprobar conexión» sirve para
 * todas, el saldo se lee cada día y se avisa una vez cuando queda menos de lo que se gasta en una semana.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 13:27:00', 'UTC'));
    $this->api = "/api/w/{$this->ws->publicId()}";
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    Mail::fake();
});

const SMSB_SID = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function smsbTwilio($test): ChannelAccount
{
    $workspace = $test->ws;

    return app(CurrentWorkspace::class)->run($workspace, fn () => ChannelAccount::query()->create([
        'workspace_id' => $workspace->id, 'channel' => 'sms', 'provider' => 'twilio', 'display_name' => 'SMS', 'status' => 'active', 'is_default' => true,
        'external_id' => '+15005550006', 'identity' => '+15005550006', 'config' => ['account_sid' => SMSB_SID, 'auth_token' => 'secreto-de-twilio-1', 'from' => '+15005550006'],
    ]));
}

/** Twilio con la cuenta activa y ese saldo. */
function smsbFake(string $balance, array $account = ['status' => 'active'], int $status = 200): void
{
    Http::swap(new Factory);
    Http::fake([
        'api.twilio.com/2010-04-01/Accounts/'.SMSB_SID.'/Balance.json' => Http::response(['currency' => 'USD', 'balance' => $balance, 'account_sid' => SMSB_SID]),
        'api.twilio.com/2010-04-01/Accounts/'.SMSB_SID.'.json' => Http::response($account, $status),
    ]);
}

function smsbConfig(ChannelAccount $account): array
{
    return ChannelAccount::withoutWorkspaceScope()->find($account->id)->config['balance'];
}

// ---------------------------------------------------------------- Conectar y comprobar

it('Twilio se prueba antes de guardar: con credenciales malas, de prueba o una cuenta suspendida no queda nada', function (int $status, array $body, string $field, string $says) {
    smsbFake('10', $body, $status);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", ['account_sid' => SMSB_SID, 'auth_token' => 'secreto-de-twilio-1', 'from' => '+15005550006'])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($res->json("errors.{$field}.0"))->toContain($says)->and($res->getContent())->not->toContain('secreto-de-twilio-1')
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->exists())->toBeFalse();
})->with([
    'credenciales malas' => [401, ['code' => 20003, 'message' => 'Authenticate'], 'auth_token', 'no reconoce'],
    'credenciales de prueba' => [403, ['code' => 20008], 'auth_token', 'no las de prueba'],
    'cuenta suspendida' => [200, ['status' => 'suspended'], 'account_sid', 'suspendida'],
    'Twilio caído' => [503, [], 'auth_token', 'no respondió bien (503)'],
]);

it('al conectar Twilio queda su saldo, y sin saldo a la vista también se conecta', function () {
    smsbFake('12.50');
    $body = ['account_sid' => SMSB_SID, 'auth_token' => 'secreto-de-twilio-1', 'from' => '+15005550006'];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", $body)->assertCreated();
    expect($res->json('data.sms_balance'))->toMatchArray(['amount' => 12.5, 'currency' => 'USD', 'low' => false]);
    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Basic '.base64_encode(SMSB_SID.':secreto-de-twilio-1')) && str_ends_with($r->url(), '/Balance.json'));

    Http::swap(new Factory);
    Http::fake(['*/Balance.json' => Http::response([], 403), 'api.twilio.com/*' => Http::response(['status' => 'active'])]);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", ['from' => '89898'] + $body)->assertCreated();
    expect($res->json('data.sms_balance'))->toBeNull();
});

it('«Comprobar conexión» vale para Twilio: lee el saldo o deja el motivo', function () {
    $account = smsbTwilio($this);
    smsbFake('7.10');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.sms_balance.amount', 7.1);

    smsbFake('7.10', [], 401);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertUnprocessable()->assertJsonValidationErrors('account');
    expect($account->fresh()->last_error)->toContain('no reconoce')->and(smsbConfig($account)['amount'])->toBe(7.1);
});

// ---------------------------------------------------------------- Cada día

it('lee el saldo cada día y avisa una sola vez cuando queda menos de lo que se gasta en una semana', function () {
    $account = smsbTwilio($this);
    // Gasta 3 USD al día: 21 por semana. El aviso sale al bajar de ahí.
    foreach (['40', '37', '34', '31', '28', '25', '22'] as $balance) {
        smsbFake($balance);
        $this->artisan('igr:sms:balances')->assertSuccessful();
        $this->travel(1)->days();
    }
    Mail::assertNothingSent();
    expect(smsbConfig($account))->toMatchArray(['amount' => 22.0, 'low' => false]);

    smsbFake('19');
    $this->artisan('igr:sms:balances');
    Mail::assertSent(ConnectionAlertMail::class, 1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === 'low_balance' && str_contains($m->render(), 'Te quedan 19 USD en Twilio') && ! str_contains($m->render(), 'secreto'));
    $alerts = $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertOk()->json('data');
    expect(collect($alerts)->firstWhere('state', 'low_balance'))->toMatchArray(['kind' => 'channel', 'provider' => 'twilio', 'subject' => 'sms', 'id' => $account->publicId()]);

    $this->travel(1)->days();
    smsbFake('16');
    $this->artisan('igr:sms:balances');
    Mail::assertSent(ConnectionAlertMail::class, 1);

    // La recarga lo limpia, y si vuelve a bajar se avisa otra vez.
    $this->travel(1)->days();
    smsbFake('60');
    $this->artisan('igr:sms:balances');
    expect(smsbConfig($account)['low'])->toBeFalse()
        ->and($this->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([]);
    $this->travel(1)->days();
    smsbFake('5');
    $this->artisan('igr:sms:balances');
    Mail::assertSent(ConnectionAlertMail::class, 2);
});

it('sin gasto conocido o con saldo negativo (paga después) no avisa', function () {
    $now = CarbonImmutable::parse('2026-12-20 13:00:00', 'UTC');
    $first = SmsBalance::next(null, ['amount' => 0.4, 'currency' => 'USD'], $now);
    expect($first['low'])->toBeFalse()->and($first['spent'])->toBe([]);
    $postpaid = SmsBalance::next(['amount' => -10.0, 'currency' => 'USD', 'since' => '2026-12-01', 'spent' => ['2026-12-10' => 50.0]], ['amount' => -30.0, 'currency' => 'USD'], $now);
    expect($postpaid['low'])->toBeFalse()->and($postpaid['spent'])->toBe(['2026-12-10' => 50.0, '2026-12-20' => 20.0]);
    // Lo gastado hace más de un mes ya no cuenta, y con otra moneda se empieza de nuevo.
    $old = SmsBalance::next(['amount' => 9.0, 'currency' => 'USD', 'since' => '2026-10-01', 'spent' => ['2026-10-10' => 500.0]], ['amount' => 9.0, 'currency' => 'USD'], $now);
    expect($old['spent'])->toBe([])->and($old['low'])->toBeFalse()
        ->and(SmsBalance::next(['amount' => 900.0, 'currency' => 'USD', 'since' => '2026-12-01', 'spent' => ['2026-12-10' => 50.0]], ['amount' => 5.0, 'currency' => 'EUR'], $now)['spent'])->toBe([]);
});

it('si el proveedor no responde queda el último saldo, y uno viejo deja de mostrarse', function () {
    $account = smsbTwilio($this);
    smsbFake('30');
    $this->artisan('igr:sms:balances');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response([], 500)]);
    $this->travel(1)->days();
    $this->artisan('igr:sms:balances')->assertSuccessful();
    $card = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->firstWhere('provider', 'twilio')['sms_balance'];
    expect($card()['amount'])->toEqual(30);
    $this->travel(5)->days();
    expect($card())->toBeNull();
});

it('una cuenta desconectada no se consulta', function () {
    smsbTwilio($this)->forceFill(['status' => 'disconnected'])->save();
    smsbFake('1');
    $this->artisan('igr:sms:balances')->assertSuccessful();
    Http::assertNothingSent();
});
