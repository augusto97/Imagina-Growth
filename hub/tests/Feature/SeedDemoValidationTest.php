<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\DemoDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Demo\DemoValidationSeeder;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * La demo de la prueba de uso con clientes (docs/validacion-clientes.md §5 y §10): `igr:seed-demo --validacion` deja
 * lo que cada tarea necesita encima de la tienda o del negocio de servicios, sin duplicar al repetirse, y el WhatsApp
 * de demostración no envía nada (en producción falla siempre).
 */

/** El dueño de la demo con 2FA, como lo deja la instalación de prueba (docs/validacion-clientes.md §10). */
function validationOwner(): User
{
    $owner = User::query()->where('email', 'demo@growth.test')->sole();
    $owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['a-b'])), 'two_factor_confirmed_at' => now()])->save();

    return $owner;
}

it('servicios: tres chats esperan a una persona, la pregunta del domingo, ventas del mes pasado y el recordatorio apagado', function () {
    $this->artisan('igr:seed-demo', ['--tipo' => 'servicios', '--vertical' => 'health', '--contacts' => 120, '--validacion' => true])
        ->expectsOutputToContain('Prueba de uso lista: 3 chats esperan a una persona')
        ->expectsOutputToContain('Tarea 5: busca a «Camilo Herrera».')
        ->expectsOutputToContain('El WhatsApp es de demostración')
        ->assertSuccessful();
    $ws = Workspace::query()->where('name', 'Clínica Sonrisa Demo')->sole();

    app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
        $wa = ChannelAccount::query()->where('channel', 'whatsapp')->sole();
        $waiting = Conversation::query()->where('ai_hold', 'handoff')->where('status', 'open')->get();
        expect($wa->provider)->toBe(DemoDriver::PROVIDER)->and($wa->status)->toBe('active')
            ->and($waiting)->toHaveCount(3)
            ->and($waiting->every(fn (Conversation $c) => $c->window_expires_at !== null && $c->window_expires_at->isFuture() && $c->handoff_summary !== null))->toBeTrue()
            ->and(AgentQuestion::query()->where('question_hash', AgentLessons::hash(DemoValidationSeeder::QUESTION))->where('status', 'pending')->count())->toBe(1)
            ->and(BookingSettings::for($ws)['reminder_hours'])->toBe([])
            ->and(WaTemplate::query()->where('channel_account_id', $wa->id)->where('status', 'APPROVED')->count())->toBeGreaterThan(10);

        // Tarea 3: los leads ganados que llegaron por WhatsApp el mes pasado.
        [$from, $to] = MoneyGenerated::month($ws, CarbonImmutable::now('America/Bogota')->startOfMonth()->subDay());
        $money = app(MoneyGenerated::class)->fromConversations($ws, $from, $to);
        expect($money['leads']['orders'])->toBeGreaterThan(0)->and((float) $money['total'])->toBeGreaterThan(0);

        // Tarea 5: la persona se encuentra por su nombre.
        $camilo = Contact::query()->where('email_bidx', BlindIndex::email($ws->id, 'camilo.herrera@correo.test'))->sole();
        expect($camilo->first_name)->toBe('Camilo')->and(Conversation::query()->where('contact_id', $camilo->id)->exists())->toBeTrue();
    });

    // Tarea 1: la lista de la bandeja dice que el último mensaje lo escribió la IA.
    $owner = validationOwner();
    $list = $this->actingAs($owner)->getJson("/api/w/{$ws->publicId()}/inbox/conversations?view=needs_person")->assertOk()->json('data');
    expect(collect($list)->pluck('preview.by')->filter()->unique()->values()->all())->toBe(['ai']);

    // Repetirla no agrega nada.
    $before = app(CurrentWorkspace::class)->run($ws, fn () => [Conversation::query()->count(), AgentQuestion::query()->count(), ConversationEvent::query()->count()]);
    $this->artisan('igr:seed-demo', ['--tipo' => 'servicios', '--vertical' => 'health', '--contacts' => 120, '--validacion' => true])
        ->expectsOutputToContain('La prueba de uso ya estaba lista')
        ->expectsOutputToContain('Tarea 5: busca a «Camilo Herrera».')
        ->assertSuccessful();
    expect(app(CurrentWorkspace::class)->run($ws, fn () => [Conversation::query()->count(), AgentQuestion::query()->count(), ConversationEvent::query()->count()]))->toBe($before);
});

it('tienda: ventas de la IA, del equipo y de la automatización, la persona con sus compras y los carritos listos para prender', function () {
    $this->useIngestInfrastructure();
    $this->artisan('igr:seed-demo', ['--customers' => 60, '--orders' => 300, '--months' => 3, '--browsing' => 'none', '--process' => true, '--validacion' => true])
        ->expectsOutputToContain('Conciliación: coincide al 100%.')
        ->expectsOutputToContain('Prueba de uso lista: 3 chats esperan a una persona')
        ->expectsOutputToContain('Tarea 5: busca a «Valentina Ríos».')
        ->assertSuccessful();
    $ws = Workspace::query()->where('name', 'Pinturas Demo')->sole();

    app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
        expect(Conversation::query()->where('ai_hold', 'handoff')->where('status', 'open')->count())->toBe(3)
            ->and(Flow::query()->where('template_key', 'second_purchase')->value('status'))->toBe(Flow::ACTIVE)
            // Las cifras de cada contacto se calculan con --process (no quedan esperando la cola).
            ->and(Contact::query()->where('orders_count', '>=', 2)->count())->toBeGreaterThan(5);

        // Tarea 3: el mes pasado hay ventas de la IA, del equipo y de la automatización.
        [$from, $to] = MoneyGenerated::month($ws, CarbonImmutable::now('America/Bogota')->startOfMonth()->subDay());
        $money = app(MoneyGenerated::class)->fromConversations($ws, $from, $to);
        expect($money['ai']['orders'])->toBeGreaterThan(0)->and($money['team']['orders'])->toBeGreaterThan(0)
            ->and(Order::query()->whereNotNull('attributed_flow_id')->where('paid_at', '>=', $from->utc())->where('paid_at', '<', $to->utc())->count())->toBeGreaterThan(0);

        // Tarea 5: Valentina tiene al menos dos compras y su chat.
        $valentina = Contact::query()->where('email_bidx', BlindIndex::email($ws->id, 'valentina.rios@correo.test'))->sole();
        expect($valentina->last_name)->toBe('Ríos')->and(Order::query()->where('contact_id', $valentina->id)->where('is_paid', true)->count())->toBeGreaterThanOrEqual(2)
            ->and(Conversation::query()->where('contact_id', $valentina->id)->exists())->toBeTrue();
    });

    // Tarea 4: la recuperación de carritos se prende con un clic, solo por WhatsApp (la demo no tiene correo).
    $owner = validationOwner();
    $base = "/api/w/{$ws->publicId()}/strategies/abandoned_cart";
    $detail = $this->actingAs($owner)->getJson($base)->assertOk()->json();
    expect($detail['status'])->toBe('available')
        ->and(collect($detail['preview']['messages'] ?? [])->pluck('channel')->unique()->values()->all())->toBe(['whatsapp']);
    $this->actingAs($owner)->postJson("{$base}/activate")->assertOk();
    $graph = app(CurrentWorkspace::class)->run($ws, function () {
        $flow = Flow::query()->where('template_key', 'abandoned_cart')->sole();
        expect($flow->status)->toBe(Flow::ACTIVE);

        return FlowVersion::query()->whereKey($flow->current_version_id)->value('graph');
    });
    expect(collect($graph['nodes'])->pluck('type')->all())->toContain('send_whatsapp')->not->toContain('send_email');
});

it('el WhatsApp de demostración da el mensaje por enviado sin llamar a nadie y en producción falla', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $account = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp',
        'provider' => DemoDriver::PROVIDER, 'status' => 'active', 'display_name' => 'WhatsApp (demostración)', 'external_id' => 'demo-prueba', 'config' => []]));
    $driver = app(DriverRegistry::class)->for((string) $account->provider);
    $message = new OutgoingMessage(messageId: 'msg_1', to: '+573001234567', isMarketing: false, text: 'Hola');

    expect($driver)->toBeInstanceOf(DemoDriver::class)
        ->and($driver->capabilities()->templates)->toBeFalse()
        ->and($driver->send($account, $message)->ok)->toBeTrue()
        ->and($driver->send($account, $message)->providerMessageId)->toBe('demo:out:msg_1');

    $this->app->detectEnvironment(fn () => 'production');
    $result = $driver->send($account, $message);
    expect($result->ok)->toBeFalse()->and($result->errorCode)->toBe('demo_only');
});

it('no prepara la prueba de uso en producción', function () {
    $this->app->detectEnvironment(fn () => 'production');
    $this->artisan('igr:seed-demo', ['--tipo' => 'servicios', '--vertical' => 'health', '--validacion' => true])->assertFailed();
    expect(Workspace::query()->where('name', 'Clínica Sonrisa Demo')->exists())->toBeFalse();
});
