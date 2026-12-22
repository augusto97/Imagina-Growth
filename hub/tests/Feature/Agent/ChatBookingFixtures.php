<?php

use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Bookings\Chat\ChatBookingReply;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Bookings/BookingFixtures.php';
require_once __DIR__.'/../Inbox/ChatTaskFixtures.php';

/*
 * Ayudas de las pruebas de la agenda del chat con reglas y pago (0.79.0): los tres servicios del dueño (§2 del diseño), el
 * chat de Ana por WhatsApp oficial y la persona que toca una opción. Todas llevan el prefijo `cbr`.
 */

/** Lo de `MessagingFixtures` va antes (`$test->setUpMessaging()`). */
function cbrSetUp($test): void
{
    // Lunes 4 de enero de 2027, 8:00 a. m. en Bogotá.
    $test->travelTo(CarbonImmutable::parse('2027-01-04 08:00:00', 'America/Bogota'));
    [$test->site] = $test->connectedSite($test->ws);
    $test->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($test->ws, $fn);
    Queue::fake([SyncAppointmentCalendar::class, ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    $test->graph = [];
    $test->mpFails = false;
    Http::fake(['api.mercadopago.com/*' => fn (HttpRequest $request) => $test->mpFails ? Http::response(['message' => 'error'], 500)
        : Http::response(['id' => 'pref-'.Str::random(6), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id='.Str::random(6)], 201),
        'graph.test/*' => function (HttpRequest $request) use ($test) {
            $test->graph[] = json_decode($request->body(), true);

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]], 'message_id' => 'mid.'.Str::random(8), 'recipient_id' => '1']);
        }]);
    ($test->in)(fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    bookingHours($test->ws, start: '09:00', end: '17:00');
    $test->chat = cbrChat($test, $test->wa);
    // Los tres servicios del dueño (§2).
    $test->plan = bookingService($test->ws, ['name' => 'Soporte de tu plan', 'slug' => 'soporte-plan', 'duration_min' => 30, 'price' => null, 'location' => 'online',
        'access' => 'restricted', 'access_rule' => ['tags' => ['Plan de soporte']], 'on_page' => false, 'offer_when' => 'Tiene plan de soporte mensual y necesita ayuda.']);
    $test->web = bookingService($test->ws, ['name' => 'Asesoría para tu página web', 'slug' => 'asesoria-web', 'duration_min' => 30, 'price' => null, 'max_per_contact' => 1,
        'offer_when' => 'Quiere una página web nueva.']);
    $test->hours = bookingService($test->ws, ['name' => 'Soporte por horas', 'slug' => 'soporte-por-horas', 'payment_mode' => 'before', 'free_rule' => ['tags' => ['Cortesía']]]);
    $test->money = ($test->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
}

/** @param array<string, mixed> $attrs */
function cbrChat($test, ChannelAccount $account, array $attrs = []): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'channel_account_id' => $account->id, 'contact_id' => $test->contact->id,
        'status' => 'open', 'ai_mode' => 'auto', 'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
}

/** La persona toca una opción (o su número) en ese chat. */
function cbrTap($test, string $id, ?Conversation $chat = null): void
{
    $chat ??= $test->chat;
    ($test->in)(function () use ($test, $id, $chat): void {
        $account = ChannelAccount::query()->findOrFail($chat->channel_account_id);
        $chat->refresh()->forceFill(['awaiting_since' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()])->save();
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $account->id, 'channel' => $account->channel->value,
            'provider' => $account->provider, 'provider_message_id' => 'in.'.Str::random(12), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'button', 'text' => 'toque', 'button_payload' => $id], 'conversation_id' => $chat->id]);
        app(ChatBookingReply::class)->handle(new InboundMessageReceived($test->ws->id, $message->id, $chat->id, $chat->contact_id, false));
    });
}

/** @return array<string, mixed> lo último que salió, como lo guarda la bandeja */
function cbrLast($test, ?Conversation $chat = null): array
{
    return ($test->in)(fn () => (array) Message::query()->where('direction', 'out')->where('conversation_id', ($chat ?? $test->chat)->id)
        ->orderByDesc('created_at')->orderByDesc('id')->first()?->payload);
}

/** @return list<array{id: string, title: string}> las opciones de lo último que salió por la Cloud API */
function cbrOptions($test): array
{
    $action = (end($test->graph) ?: [])['interactive']['action'] ?? [];

    return isset($action['buttons']) ? array_column($action['buttons'], 'reply') : collect($action['sections'] ?? [])->flatMap(fn ($s) => $s['rows'])->values()->all();
}

/** @param list<string> $tags */
function cbrTag($test, array $tags): void
{
    ($test->in)(fn () => $test->contact->forceFill(['tags' => $tags])->save());
}

/**
 * Lo que responde una herramienta del agente en ese chat (o en la prueba del panel).
 *
 * @param  array<string, mixed>  $in
 * @return array{0: array<string, mixed>, 1: AgentRun}
 */
function cbrTool($test, string $name, array $in = [], ?Conversation $chat = null, bool $isTest = false): array
{
    return ($test->in)(function () use ($test, $name, $in, $chat, $isTest): array {
        $run = new AgentRun($test->ws, AgentSettings::current($test->ws->id), $test->site, $isTest ? null : ($chat ?? $test->chat)->fresh(), $isTest ? null : $test->contact->fresh(), $isTest);
        $tool = collect(app(BookingAgentTools::class)->for($run))->firstWhere('name', $name);

        return [($tool->handler)($in + ['date' => null, 'part_of_day' => null, 'time' => null]), $run];
    });
}

/** @param array<string, mixed> $attrs */
function cbrHold($test, array $attrs = []): BookingHold
{
    return bookingHold($test->ws, $test->contact, $test->hours, $attrs + ['conversation_id' => $test->chat->id, 'channel' => 'agent',
        'starts_at' => CarbonImmutable::parse('2027-01-07 15:00', 'America/Bogota')->utc()]);
}

function cbrAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'America/Bogota')->utc();
}

/** @param array<string, mixed> $attrs */
function cbrAppointment($test, $service, string $at, array $attrs = []): Appointment
{
    return ($test->in)(fn () => Appointment::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $service->id, 'starts_at' => cbrAt($at),
        'ends_at' => cbrAt($at)->addMinutes(30), 'status' => 'booked', 'channel' => 'agent', 'manage_token' => ManageToken::generate()]));
}
