<?php

use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * «Llamar por WhatsApp» en el sitio (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2; api-connector.md §8.3 y §8.4): el
 * botón flotante de WhatsApp y el menú del chat de la web traen el enlace `wa.me/call/…` solo con la opción encendida,
 * el número oficial de ese espacio de trabajo con las llamadas activas y el interruptor de la plataforma prendido. El
 * hub lo decide en widgets.json; el plugin 0.1.13 solo pinta el enlace.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    [$this->site] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.13'])->save();
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    config(['igr-messaging.meta.calls.enabled' => true]);
    $this->wa = waCallAccount($this->ws, '+57 300 123 4567', true);
});

/** Un número oficial de WhatsApp de ese espacio de trabajo, con o sin las llamadas activas. */
function waCallAccount(Workspace $ws, string $phone, bool $calls): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $phone, $calls) {
        $id = (string) random_int(100000, 999999);
        $account = ChannelAccount::query()->create([
            'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
            'status' => 'active', 'is_default' => true, 'external_id' => $id, 'identity' => $phone,
            'config' => ['waba_id' => 'w'.$id, 'phone_number_id' => $id, 'access_token' => 'EAAB-'.Str::random(8)],
        ]);
        CallingAccount::remember($account, ['enabled' => $calls]);

        return $account;
    });
}

/** Crea y prende un widget por la API con el contenido dado. */
function waCallWidget($test, string $kind, array $content): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => 'W', 'kind' => $kind])->assertCreated()->json('id');
    $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", ['variants' => [['content' => $content]]])->assertOk();
    $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$id}/activate")->assertOk();

    return $id;
}

function waCallEntry($test, string $kind): array
{
    $widgets = $test->getJson("/p/{$test->key}/widgets.json?page_type=home&path=/")->assertOk()->json('widgets');

    return (array) collect($widgets)->firstWhere('kind', $kind);
}

it('el botón flotante trae «Llamar por WhatsApp» solo con la opción y el número con las llamadas activas', function () {
    $id = waCallWidget($this, 'wa_widget', ['title' => 'Escríbenos', 'wa' => ['number' => '+57 300 123 4567', 'text' => 'Hola']]);
    // Apagado de fábrica: el botón sale como antes.
    expect($this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$id}")->json('variants.0.content.wa.call'))->toBeFalse()
        ->and(waCallEntry($this, 'wa_widget')['wa']['call'])->toBeNull();

    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'wa' => ['number' => '+57 300 123 4567', 'text' => 'Hola', 'call' => true]]]]])->assertOk();
    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->toBe(['url' => 'https://wa.me/call/573001234567', 'label' => 'Llamar por WhatsApp']);

    // Apagar las llamadas del número renueva widgets.json en el momento (CallingAccount::remember).
    app(CurrentWorkspace::class)->run($this->ws, fn () => CallingAccount::remember($this->wa->fresh(), ['enabled' => false]));
    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->toBeNull();
    app(CurrentWorkspace::class)->run($this->ws, fn () => CallingAccount::remember($this->wa->fresh(), ['enabled' => true]));
    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->not->toBeNull();

    // Un número del botón que no es el del número con llamadas: no.
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'wa' => ['number' => '573009999999', 'call' => true]]]]])->assertOk();
    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->toBeNull();

    // Con el interruptor de la plataforma apagado no se ofrece nada.
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Escríbenos', 'wa' => ['number' => '573001234567', 'call' => true]]]]])->assertOk();
    config(['igr-messaging.meta.calls.enabled' => false]);
    Cache::flush();
    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->toBeNull();
});

it('un número con llamadas de otro espacio de trabajo no cuenta', function () {
    app(CurrentWorkspace::class)->run($this->ws, fn () => CallingAccount::remember($this->wa->fresh(), ['enabled' => false]));
    $other = $this->workspaceFor($this->userWith2fa());
    waCallAccount($other, '+57 300 123 4567', true);
    waCallWidget($this, 'wa_widget', ['title' => 'Escríbenos', 'wa' => ['number' => '573001234567', 'call' => true]]);

    expect(waCallEntry($this, 'wa_widget')['wa']['call'])->toBeNull()
        ->and(CallingAccount::callLink($other, '573001234567'))->toBe('https://wa.me/call/573001234567')
        ->and(CallingAccount::callLink($this->ws, '573001234567'))->toBeNull();
});

it('el chat de la web pone «Llamar por WhatsApp» en su menú solo con WhatsApp en el chat', function () {
    $id = waCallWidget($this, 'web_chat', ['title' => 'Chatea', 'greeting' => '¡Hola!', 'placeholder' => 'Escribe…', 'whatsapp' => true, 'whatsapp_call' => true]);
    $chat = waCallEntry($this, 'web_chat');
    expect($chat['chat']['whatsapp_number'])->toBe('573001234567')
        ->and($chat['chat']['whatsapp_call'])->toBe('https://wa.me/call/573001234567');

    // Sin WhatsApp en el chat la opción no se guarda ni sale.
    $saved = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Chatea', 'greeting' => '¡Hola!', 'placeholder' => 'Escribe…', 'whatsapp' => false, 'whatsapp_call' => true]]]])->assertOk();
    expect($saved->json('variants.0.content.whatsapp_call'))->toBeFalse()
        ->and(waCallEntry($this, 'web_chat')['chat']['whatsapp_call'])->toBeNull();

    // Con el número sin llamadas, el chat sale como antes.
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$id}", ['variants' => [['content' => ['title' => 'Chatea', 'greeting' => '¡Hola!', 'placeholder' => 'Escribe…', 'whatsapp' => true, 'whatsapp_call' => true]]]])->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, fn () => CallingAccount::remember($this->wa->fresh(), ['enabled' => false]));
    expect(waCallEntry($this, 'web_chat')['chat']['whatsapp_call'])->toBeNull();
});

it('las opciones del editor dicen si hay un número con llamadas y los sitios con un plugin anterior al 0.1.13', function () {
    $options = $this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('calls');
    expect($options)->toBe(['available' => true, 'plugin' => '0.1.13', 'old_sites' => []]);

    $this->site->forceFill(['plugin_version' => '0.1.12'])->save();
    expect($this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('calls.old_sites'))
        ->toBe([['id' => $this->site->publicId(), 'name' => 'tienda.co', 'plugin_version' => '0.1.12']]);

    config(['igr-messaging.meta.calls.enabled' => false]);
    expect($this->actingAs($this->owner)->getJson("{$this->base}/options")->assertOk()->json('calls.available'))->toBeFalse();
});
