<?php

use App\Domain\Cases\Support\OrderProof;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «Tengo un problema con este pedido» (0.91.0, docs/api-connector.md §7.1): el botón del plugin manda el pedido con la firma de la tienda, y el hub
 * comprueba que es de esa persona. Cambiar el número en la dirección no sirve para abrir un caso a nombre del pedido de otro.
 */

it('el formato es el mismo que firma el plugin', function () {
    // El mismo texto está en connector/tests/Unit/Help0132Test.php: si uno de los dos cambia, una de las dos pruebas lo dice.
    expect(SiteToken::sign('sk_TestSecretTestSecretTestSecretTestSecret12', ['typ' => 'order_help', 'site' => 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2', 'order_ref' => '1234', 'customer_ref' => 'wc:77', 'exp' => 1893456000]))
        ->toBe('eyJ0eXAiOiJvcmRlcl9oZWxwIiwic2l0ZSI6InN0XzAxSkQzUUc3WTJWOEs2TjRNNVA5UjBTMVQyIiwib3JkZXJfcmVmIjoiMTIzNCIsImN1c3RvbWVyX3JlZiI6IndjOjc3IiwiZXhwIjoxODkzNDU2MDAwfQ.b4d59dde472b01fcfb95256de82d1474765b16a304f66513d0c8de2594bd065e');
});

/** Una persona con cuenta en la tienda y un pedido. */
function oprBuyer(Workspace $ws, Site $site, int $user, string $orderId, array $order = [], bool $identity = true): object
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site, $user, $orderId, $order, $identity): object {
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Persona {$user}", 'country' => 'CO']);
        if ($identity) {
            ContactIdentity::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'type' => 'customer_ref', 'value' => "{$site->id}:wc:{$user}", 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
        $row = (new Order)->forceFill($order + ['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => $orderId, 'number' => "T-{$orderId}", 'contact_id' => $contact->id, 'customer_ref' => "wc:{$user}",
            'status' => 'completed', 'currency' => 'COP', 'total' => '90000.00', 'created_at' => now(), 'updated_at' => now()]);
        $row->save();

        return (object) ['contact' => $contact, 'order' => $row];
    });
}

/** Lo que firma el plugin 0.1.32. Con `$changes`, lo que alguien cambiaría. */
function oprToken(Site $site, string $order, string $customer, array $changes = [], ?string $secret = null): string
{
    return SiteToken::sign($secret ?? $site->secret, $changes + ['typ' => 'order_help', 'site' => $site->publicId(), 'order_ref' => $order, 'customer_ref' => $customer, 'exp' => time() + 86400]);
}

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site] = $this->connectedSite($this->ws, 'tienda.test');
    $this->ana = oprBuyer($this->ws, $this->site, 77, '1234');
    $this->luis = oprBuyer($this->ws, $this->site, 88, '5678');
    $this->read = fn (mixed $token, ?Site $site = null): ?OrderProof => app(CurrentWorkspace::class)->run($this->ws, fn () => OrderProof::read($site ?? $this->site->refresh(), $token));
});

it('con la firma de la tienda sabe qué pedido es y de quién', function () {
    $proof = ($this->read)(oprToken($this->site, '1234', 'wc:77'));
    expect($proof)->not->toBeNull()->and($proof->orderId)->toBe($this->ana->order->id)->and($proof->number)->toBe('T-1234')->and($proof->contact->id)->toBe($this->ana->contact->id);
});

it('el pedido de otra persona no vale, aunque la firma sea buena', function () {
    expect(($this->read)(oprToken($this->site, '5678', 'wc:77')))->toBeNull()
        ->and(($this->read)(oprToken($this->site, '1234', 'wc:88')))->toBeNull()
        ->and(($this->read)(oprToken($this->site, '1234', 'wc:99')))->toBeNull()
        ->and(($this->read)(oprToken($this->site, '9999', 'wc:77')))->toBeNull();
});

it('ni una firma cambiada, vencida, de otro sitio, de otra cosa o que no es una firma', function () {
    $good = oprToken($this->site, '1234', 'wc:77');
    [$payload, $signature] = explode('.', $good);
    $forged = rtrim(strtr(base64_encode((string) json_encode(['order_ref' => '5678', 'customer_ref' => 'wc:88'] + (array) json_decode(base64_decode(strtr($payload, '-_', '+/')), true))), '+/', '-_'), '=');
    [$other] = $this->connectedSite($this->ws, 'otra.test');
    $user = SiteToken::sign($this->site->secret, ['typ' => 'user', 'site' => $this->site->publicId(), 'ref' => 'wc:77', 'exp' => time() + 3600]);
    foreach (["{$forged}.{$signature}", substr($good, 0, -1).(str_ends_with($good, '0') ? '1' : '0'), oprToken($this->site, '1234', 'wc:77', secret: 'otra-clave'), oprToken($this->site, '1234', 'wc:77', ['exp' => time() - 1]),
        oprToken($this->site, '1234', 'wc:77', ['typ' => 'order']), oprToken($other, '1234', 'wc:77'), $user, '', 'hola', null, ['a'], str_repeat('a', 5000)] as $bad) {
        expect(($this->read)($bad))->toBeNull();
    }
    expect(($this->read)($good, $other))->toBeNull()->and(($this->read)($good))->not->toBeNull();
    // Tampoco una que diga que vence en un año: el botón firma para un día.
    expect(($this->read)(oprToken($this->site, '1234', 'wc:77', ['exp' => time() + 31536000])))->toBeNull();
});

it('un sitio desconectado ya no firma por nadie; con la clave recién cambiada, la de antes vale un rato', function () {
    $token = oprToken($this->site, '1234', 'wc:77');
    $this->site->forceFill(['previous_secret' => $this->site->secret, 'previous_secret_expires_at' => now()->addHour(), 'secret' => str_repeat('b', 64)])->save();
    expect(($this->read)($token))->not->toBeNull();
    $this->site->forceFill(['status' => Site::STATUS_DISCONNECTED])->save();
    expect(($this->read)($token))->toBeNull();
    $this->site->forceFill(['status' => Site::STATUS_CONNECTED, 'previous_secret_expires_at' => now()->subMinute()])->save();
    expect(($this->read)($token))->toBeNull();
});

it('un pedido que hizo antes de tener cuenta vale cuando la tienda ya se lo pasó', function () {
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->ana->order->forceFill(['customer_ref' => null])->save());
    expect(($this->read)(oprToken($this->site, '1234', 'wc:77'))?->contact->id)->toBe($this->ana->contact->id)
        // El de un invitado del que no se sabe la cuenta, no.
        ->and(($this->read)(oprToken($this->site, '1234', 'wc:88')))->toBeNull();
});

it('si dos fichas eran la misma persona, el caso queda en la que siguió', function () {
    $kept = app(CurrentWorkspace::class)->run($this->ws, function (): Contact {
        $kept = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
        $this->ana->contact->forceFill(['merged_into_id' => $kept->id])->save();

        return $kept;
    });
    expect(($this->read)(oprToken($this->site, '1234', 'wc:77'))->contact->id)->toBe($kept->id);
});

it('lo que lleva la firma no sirve para nada más: ni para ver puntos, ni para responder encuestas, ni para referir', function () {
    $payload = json_decode(base64_decode(strtr(explode('.', oprToken($this->site, '1234', 'wc:77'))[0], '-_', '+/')), true);
    expect(array_intersect(['ref', 'order', 'items', 'email', 'phone'], array_keys($payload)))->toBe([]);
});

it('un pedido de otro negocio con el mismo número no se cruza', function () {
    $ws = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$site] = $this->connectedSite($ws, 'otro.test');
    $theirs = oprBuyer($ws, $site, 77, '1234');
    expect(($this->read)(oprToken($site, '1234', 'wc:77'), $site))->toBeNull()
        ->and(app(CurrentWorkspace::class)->run($ws, fn () => OrderProof::read($site, oprToken($site, '1234', 'wc:77')))->orderId)->toBe($theirs->order->id);
});
