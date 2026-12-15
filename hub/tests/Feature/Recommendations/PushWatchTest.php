<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\ProductWatch;
use App\Domain\Recommendations\Watches\NotifyProductWatches;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\PushFixtures;
use Tests\Feature\Recommendations\Support\CommerceFixtures;

/*
 * «Avísame» por el navegador (0.57.0, modulos.md M16): con el `token` de la suscripción en lugar de correo o teléfono, sin
 * casillas (el permiso del navegador es el consentimiento), con o sin contacto, y el aviso de producto por push.
 */

uses(PushFixtures::class, CommerceFixtures::class);

beforeEach(function () {
    $this->pushSetUp();
    $this->fake = FakeMessageDispatcher::install();
    $this->commerceProduct('88', 'Pintura Azul', ['12'], ['stock_status' => 'outofstock', 'price' => '150000']);
});

function pushWatch($test, array $body)
{
    return $test->call('POST', "/p/{$test->key}/watch", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co'], json_encode($body));
}

it('con push_token y sin contacto: el aviso queda en la suscripción, sin casillas ni versión del texto', function () {
    $sub = $this->pushSubscription(['aid' => 'anon-sin-nadie-1', 'source' => 'watch']);
    $res = pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub), 'consents' => (object) [], 'anonymous_id' => 'anon-sin-nadie-1'])->assertOk();
    expect($res->json('message'))->toBe('Listo. Te avisaremos en este navegador cuando vuelva.');

    $watch = $this->commerceRun(fn () => ProductWatch::query()->sole());
    expect($watch->channel)->toBe('push')->and($watch->contact_id)->toBeNull()->and($watch->push_subscription_id)->toBe($sub->id)
        ->and($watch->price_at_subscribe)->toBe('150000.00');
    $events = $this->chRows($this->ws, "SELECT contact_id, anonymous_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'product_watch.created'");
    expect($events)->toHaveCount(1)->and($events[0]['anonymous_id'])->toBe('anon-sin-nadie-1');
    // Sin contacto no hay consentimiento que registrar (el permiso quedó en la suscripción).
    expect(DB::table('consent_events')->count())->toBe(0);

    // La segunda vez no duplica; la baja de precio es otro aviso.
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertOk();
    $drop = pushWatch($this, ['product_id' => '88', 'kind' => 'price_drop', 'push_token' => $this->pushToken($sub)])->assertOk();
    expect($drop->json('message'))->toBe('Listo. Te avisaremos en este navegador si baja de precio.')
        ->and($this->commerceRun(fn () => ProductWatch::query()->count()))->toBe(2);
});

it('con un navegador que ya es de alguien, el aviso queda también en su contacto', function () {
    $ana = $this->pushContact();
    $sub = $this->pushSubscription(['source' => 'watch']);
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertOk();
    $watch = $this->commerceRun(fn () => ProductWatch::query()->sole());
    expect($watch->contact_id)->toBe($ana->id)->and($watch->push_subscription_id)->toBe($sub->id)->and($watch->channel)->toBe('push');
});

it('rechaza un token falso, de una suscripción de baja, sin el push encendido o sin el navegador entre los canales', function () {
    $sub = $this->pushSubscription();
    $error = 'No pudimos activar los avisos en este navegador. Vuelve a intentarlo.';
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => 'falso.'.str_repeat('0', 64)])->assertStatus(422)->assertJsonPath('errors.push_token.0', $error);

    $this->commerceRun(fn () => CommerceSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['watches' => ['enabled' => true, 'channels' => ['email'], 'push_set' => true]]));
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertStatus(422)->assertJsonPath('errors.push_token.0', $error);
    $this->commerceRun(fn () => CommerceSettings::query()->whereKey($this->ws->id)->update(['watches' => json_encode(['enabled' => true, 'channels' => ['email', 'push'], 'push_set' => true])]));

    ShopperPush::save($this->ws, ['enabled' => false]);
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertStatus(422);
    ShopperPush::save($this->ws, ['enabled' => true]);

    ShopperPush::unsubscribe($sub, 'off');
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertStatus(422)->assertJsonPath('errors.push_token.0', $error);
    expect($this->commerceRun(fn () => ProductWatch::query()->count()))->toBe(0);
});

it('cuando vuelve el stock avisa por push, como marketing, con el producto y el enlace a la ficha, y solo una vez', function () {
    $sub = $this->pushSubscription(['aid' => 'anon-sin-nadie-1', 'source' => 'watch']);
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertOk();
    DB::table('products')->where('external_id', '88')->update(['stock_status' => 'instock']);

    $notify = fn () => $this->commerceRun(fn () => app(NotifyProductWatches::class)->forProduct($this->ws->fresh(), $this->site, '88'));
    expect($notify()['notified'])->toBe(1);
    expect($this->fake->dispatched)->toHaveCount(1);
    $message = $this->fake->dispatched[0];
    $watch = $this->commerceRun(fn () => ProductWatch::query()->sole());
    expect($message->channel)->toBe(Channel::Push)->and($message->kind)->toBe(MessageKind::Marketing)
        ->and($message->contactId)->toBeNull()->and($message->to)->toBe($sub->publicId())
        ->and($message->idempotencyKey)->toBe('watch:'.$watch->id)
        ->and($message->context['push'])->toMatchArray([
            'title' => 'Volvió: Pintura Azul',
            'body' => 'Ya puedes comprarlo otra vez.',
            'url' => 'https://tienda.co/p/88',
            'image' => 'https://tienda.co/img/88.jpg',
            'ttl' => ShopperPush::DEFAULT_TTL,
            'topic' => 'watch-'.strtolower(substr($watch->id, -8)),
        ]);
    expect($watch->status)->toBe('notified');
    expect($notify()['notified'])->toBe(0)->and($this->fake->dispatched)->toHaveCount(1);
});

it('la baja de precio usa los textos guardados del aviso del navegador', function () {
    $this->pushRun(fn () => CommerceSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['watches' => [
        'enabled' => true, 'channels' => ['push', 'email'], 'push_set' => true,
        'templates' => ['price_drop' => ['push' => ['title' => '¡{{ producto.nombre }} más barato!', 'body' => 'Ahora a {{ producto.precio | moneda }}, {{ contacto.nombre }}.']]],
    ]]));
    $ana = $this->pushContact();
    $sub = $this->pushSubscription(['source' => 'watch']);
    pushWatch($this, ['product_id' => '88', 'kind' => 'price_drop', 'push_token' => $this->pushToken($sub)])->assertOk();
    DB::table('products')->where('external_id', '88')->update(['price' => '129000', 'stock_status' => 'instock']);
    $this->commerceRun(fn () => app(NotifyProductWatches::class)->forProduct($this->ws->fresh(), $this->site, '88'));

    expect($this->fake->dispatched)->toHaveCount(1)
        ->and($this->fake->dispatched[0]->contactId)->toBe($ana->id)
        ->and($this->fake->dispatched[0]->context['push']['title'])->toBe('¡Pintura Azul más barato!')
        ->and($this->fake->dispatched[0]->context['push']['body'])->toStartWith('Ahora a ')->toContain('129')->toEndWith(', Ana.');
});

it('si la suscripción ya no está activa cuando toca avisar, el aviso se cancela', function () {
    $sub = $this->pushSubscription(['source' => 'watch']);
    pushWatch($this, ['product_id' => '88', 'kind' => 'back_in_stock', 'push_token' => $this->pushToken($sub)])->assertOk();
    ShopperPush::expire($sub);
    DB::table('products')->where('external_id', '88')->update(['stock_status' => 'instock']);
    $this->fake->respondWith(fn () => DispatchResult::denied(PolicyDecision::PUSH_NOT_SUBSCRIBED));
    $result = $this->commerceRun(fn () => app(NotifyProductWatches::class)->forProduct($this->ws->fresh(), $this->site, '88'));
    expect($result['cancelled'])->toBe(1)->and($this->commerceRun(fn () => ProductWatch::query()->sole()->status))->toBe('cancelled');
});

it('ajustes de los avisos de producto: el navegador como canal, sus textos con topes y si se puede usar', function () {
    $api = '/api/w/'.$this->ws->publicId().'/onsite-commerce/watches';
    $summary = $this->actingAs($this->owner)->getJson("{$api}/summary")->assertOk();
    expect($summary->json('settings.push_available'))->toBeTrue()
        ->and($summary->json('settings.channels'))->toContain('push')
        ->and($summary->json('settings.templates.back_in_stock.push'))->toBe(['title' => 'Volvió: {{ producto.nombre }}', 'body' => 'Ya puedes comprarlo otra vez.']);

    $this->actingAs($this->owner)->patchJson("{$api}/settings", ['templates' => ['price_drop' => ['push' => ['title' => str_repeat('a', 61), 'body' => 'x']]]])->assertStatus(422);
    $saved = $this->actingAs($this->owner)->patchJson("{$api}/settings", ['channels' => ['email'], 'templates' => ['price_drop' => ['push' => ['title' => 'Bajó {{ producto.nombre }}', 'body' => 'Corre']]]])->assertOk();
    expect($saved->json('settings.channels'))->toBe(['email'])
        ->and($saved->json('settings.templates.price_drop.push'))->toBe(['title' => 'Bajó {{ producto.nombre }}', 'body' => 'Corre']);
    // Sin el navegador entre los canales, la tienda ya no lo ofrece en «Avísame».
    expect($this->getJson("/p/{$this->key}/widgets.json?page_type=product", ['Origin' => 'https://tienda.co'])->json('push.ask.watch'))->toBeFalse();

    ShopperPush::save($this->ws, ['enabled' => false]);
    expect($this->actingAs($this->owner)->getJson("{$api}/summary")->json('settings.push_available'))->toBeFalse();
    WidgetsCache::bump($this->ws->id);
});
