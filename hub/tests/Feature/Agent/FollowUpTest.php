<?php

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\CloseIdleChats;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpNudge;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpSchedule;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El seguimiento automático completo (0.73.0, modulos.md M11): varios mensajes en varios días, también cuando lo último lo
 * escribió el equipo, por el canal que se pueda y sin escribirle a quien respondió, compró, agendó o dijo que no.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    // Miércoles 18 de noviembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp',
        'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'external_id' => '1111', 'status' => 'active']));
    $this->contact = ($this->in)(function () {
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']);
        $contact->forceFill(['phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')])->save();

        return $contact;
    });
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto',
        'persona_name' => 'Sofía', 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    FakeAiGateway::install();
    Cache::flush();
});

function followRules($test, array $rules = []): void
{
    ($test->in)(fn () => AgentSettings::query()->whereKey($test->ws->id)->update(['follow_up' => json_encode([...FollowUpRules::starter(), 'best_hour' => false, ...$rules])]));
    Cache::flush();
}

/** Un chat en el que el cliente preguntó y le respondimos hace `$hours` horas (`ai` o una persona del equipo). */
function followChat($test, float $hours = 5, string $author = 'ai', ?ChannelAccount $account = null): Conversation
{
    return ($test->in)(function () use ($test, $hours, $author, $account) {
        $account ??= $test->account;
        $out = now()->subMinutes((int) round($hours * 60));
        $c = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
            'ai_mode' => $author === 'ai' ? 'auto' : 'off', 'ai_hold' => $author === 'ai' ? null : 'team', 'opened_at' => $out->copy()->subMinutes(10)]);
        followMessage($test, $c, 'in', '¿Cuánto vale el blanqueamiento?', $out->copy()->subMinute());
        $sent = followMessage($test, $c, 'out', 'Está desde $650.000 con la valoración. ¿Te agendo?', $out);
        ConversationEvent::record($test->ws->id, $c->id, 'message', $author === 'ai' ? 'ai' : $test->owner->id, ['message' => $sent->publicId()]);
        DB::table('conversation_events')->where('conversation_id', $c->id)->update(['created_at' => $out]);
        $c->forceFill(['last_inbound_at' => $out->copy()->subMinute(), 'last_outbound_at' => $out,
            'window_expires_at' => $account->channel->hasNoWindow() ? null : $out->copy()->subMinute()->addDay()])->save();

        return $c;
    });
}

function followMessage($test, Conversation $c, string $direction, string $text, $at, array $payload = []): Message
{
    $m = new Message;
    $m->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $c->contact_id, 'conversation_id' => $c->id, 'channel_account_id' => $c->channel_account_id,
        'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : 'sent',
        'payload' => ['type' => 'text', 'text' => $text] + $payload, 'created_at' => $at, 'queued_at' => $at])->save();

    return $m;
}

function followPlan($test, Conversation $c): FollowUpPlan
{
    return ($test->in)(fn () => FollowUpPlan::for($test->ws, $c->refresh(), AgentFollowUp::rules(AgentConfig::published($test->ws->id), $c)));
}

function followRun($test): void
{
    $test->artisan('igr:agent:follow-ups')->assertSuccessful();
}

/** La plantilla de reactivación aprobada y, si se pide, el permiso de marketing por WhatsApp. */
function followTemplate($test): string
{
    [$template, $wa] = [strtoupper((string) Str::ulid()), strtoupper((string) Str::ulid())];
    DB::table('wa_templates')->insert(['id' => $wa, 'workspace_id' => $test->ws->id, 'channel_account_id' => $test->account->id, 'name' => 'reactivacion',
        'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('templates')->insert(['id' => $template, 'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'name' => 'reactivacion', 'category' => 'marketing',
        'library_key' => 'wa_reactivation', 'status' => 'ready', 'wa_template_id' => $wa, 'created_at' => now(), 'updated_at' => now()]);

    return $template;
}

function followConsent($test, string $channel = 'whatsapp', string $status = 'granted'): void
{
    DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id,
        'channel' => $channel, 'purpose' => 'marketing', 'status' => $status, 'source' => 'checkout', 'granted_at' => now()->subDay(),
        'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
}

/* ---- Los ajustes ---- */

it('ajustes: de fábrica apagado con tres mensajes; lo de antes de la 0.73.0 prendido se lee igual', function () {
    expect(FollowUpRules::from(null))->toBe(['enabled' => false, 'steps' => [4, 24, 72], 'team' => true, 'best_hour' => true, 'ask_permission' => true, 'other_channels' => true, 'paid_templates' => false])
        ->and(FollowUpRules::from(['enabled' => true, 'after_hours' => 8, 'max' => 2]))
        ->toBe(['enabled' => true, 'steps' => [8, 8], 'team' => false, 'best_hour' => true, 'ask_permission' => false, 'other_channels' => false, 'paid_templates' => false])
        // Apagado, al prenderlo se ofrece lo de ahora.
        ->and(FollowUpRules::from(['enabled' => false, 'after_hours' => 8, 'max' => 2])['steps'])->toBe([4, 24, 72])
        ->and(FollowUpRules::from(['enabled' => true, 'steps' => [2, 5, 48, 48, 48, 48, 48]])['steps'])->toBe([2, 48, 48, 48, 48])
        ->and(FollowUpRules::merge(['after_hours' => 2, 'max' => 2], ['enabled' => true, 'steps' => [24], 'team' => true])['steps'])->toBe([2, 2])
        ->and(FollowUpRules::merge(['paid_templates' => true], ['enabled' => true, 'steps' => [24]]))->toMatchArray(['steps' => [24], 'paid_templates' => true]);
});

/* ---- Cuándo ---- */

it('horario: de noche espera a las 8, al día siguiente se adelanta para caber en las 24 h y con días usa la mejor hora', function () {
    $tz = 'America/Bogota';
    $at = fn (string $s) => CarbonImmutable::parse($s, $tz);
    $local = fn (CarbonImmutable $x) => $x->setTimezone($tz)->format('Y-m-d H:i');

    expect($local(FollowUpSchedule::at(4, $at('2026-11-18 10:00'), $tz)))->toBe('2026-11-18 14:00')
        ->and($local(FollowUpSchedule::at(4, $at('2026-11-18 18:30'), $tz)))->toBe('2026-11-19 08:00')
        // Escribió a las 9:58, le respondimos a las 10 y a las 14: el del día siguiente sale una hora antes de cerrar la ventana.
        ->and($local(FollowUpSchedule::at(24, $at('2026-11-18 14:00'), $tz, $at('2026-11-19 09:58'))))->toBe('2026-11-19 08:58')
        // La ventana se cierra de madrugada: sale la noche anterior, si ya pasaron las horas mínimas.
        ->and($local(FollowUpSchedule::at(24, $at('2026-11-18 09:00'), $tz, $at('2026-11-19 03:00'))))->toBe('2026-11-18 19:30')
        ->and($local(FollowUpSchedule::at(24, $at('2026-11-18 16:00'), $tz, $at('2026-11-19 03:00'))))->toBe('2026-11-19 16:00')
        ->and($local(FollowUpSchedule::at(72, $at('2026-11-18 11:00'), $tz, null, 18)))->toBe('2026-11-21 18:00')
        // La mejor hora no lo corre un día entero por un rato de diferencia, ni lo manda de madrugada.
        ->and($local(FollowUpSchedule::at(24, $at('2026-11-18 11:00'), $tz, null, 10)))->toBe('2026-11-19 10:00')
        ->and($local(FollowUpSchedule::at(48, $at('2026-11-18 11:00'), $tz, null, 5)))->toBe('2026-11-20 08:00');
});

/* ---- A quién ---- */

it('la secuencia: cada mensaje espera desde el anterior y termina cuando salieron todos', function () {
    followRules($this, ['steps' => [2, 4]]);
    $c = followChat($this, 3);
    FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?')->reply('Si quieres empezamos por la valoración.');

    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'follow_up')->sole());
    expect($event->data)->toMatchArray(['step' => 1, 'total' => 2, 'via' => 'text', 'channel' => 'whatsapp']);

    // A las 3 horas del primero todavía no toca; a las 4, sí. Después no hay más.
    $this->travel(3)->hours();
    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);
    $this->travel(65)->minutes();
    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(2)
        ->and(followPlan($this, $c)->stopped)->toBe('done');
});

it('se detiene cuando el cliente responde, compra, agenda, se da de baja, dice que no o el chat se cierra', function () {
    followRules($this);
    $c = followChat($this, 5);
    expect(followPlan($this, $c)->due())->toBeTrue();

    ($this->in)(fn () => $c->forceFill(['last_inbound_at' => now()])->save());
    expect(followPlan($this, $c)->stopped)->toBe('waiting_us');
    ($this->in)(fn () => $c->forceFill(['last_inbound_at' => $c->last_outbound_at->copy()->subMinute()])->save());

    $order = strtoupper((string) Str::ulid());
    DB::table('orders')->insert(['id' => $order, 'workspace_id' => $this->ws->id, 'site_id' => 'S1', 'contact_id' => $this->contact->id,
        'external_id' => '1', 'number' => '1', 'status' => 'processing', 'currency' => 'COP', 'total' => 650000, 'created_at' => now(), 'updated_at' => now()]);
    expect(followPlan($this, $c)->stopped)->toBe('bought');
    DB::table('orders')->where('id', $order)->update(['status' => 'cancelled']);
    expect(followPlan($this, $c)->stopped)->toBeNull();

    followConsent($this, status: 'revoked');
    expect(followPlan($this, $c)->stopped)->toBe('unsubscribed');
    DB::table('contact_consents')->delete();

    ($this->in)(fn () => ConversationEvent::record($this->ws->id, $c->id, TeamOptIn::ANSWERED, 'contact', ['answer' => 'no']));
    expect(followPlan($this, $c)->stopped)->toBe('declined');
    ($this->in)(fn () => ConversationEvent::query()->where('kind', TeamOptIn::ANSWERED)->delete());

    ($this->in)(fn () => $c->forceFill(['status' => 'closed'])->save());
    expect(followPlan($this, $c)->stopped)->toBe('closed');
});

it('con el equipo: retoma lo que dejó una persona si está prendido, no lo que apagó a propósito ni lo de la familia', function () {
    followRules($this);
    $c = followChat($this, 5, 'team');
    $plan = followPlan($this, $c);
    expect($plan->due())->toBeTrue()->and($plan->byTeam)->toBeTrue();
    $ai = FakeAiGateway::install()->reply('Ana, ¿te quedó alguna duda de lo que te contó mi compañera?');
    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1)
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Lo último lo escribió una persona del equipo');

    // Sin «también cuando escribió el equipo», no.
    ($this->in)(fn () => ConversationEvent::query()->where('kind', 'follow_up')->delete());
    followRules($this, ['team' => false]);
    expect(followPlan($this, $c)->stopped)->toBe('not_ours');
    // Una persona apagó la IA en este chat.
    followRules($this);
    ($this->in)(fn () => $c->forceFill(['ai_hold' => 'person'])->save());
    expect(followPlan($this, $c)->stopped)->toBe('person_off');
    ($this->in)(fn () => $c->forceFill(['ai_hold' => 'team'])->save());
    ($this->in)(fn () => $this->contact->forceFill(['relationship' => 'personal'])->save());
    expect(followPlan($this, $c)->stopped)->toBe('not_customer');
});

it('mientras reclama no se retoma la venta, tampoco dentro de las 24 horas, y el chat dice por qué (0.91.0)', function () {
    followRules($this);
    $c = followChat($this, 5);
    expect(followPlan($this, $c)->due())->toBeTrue();
    DB::table('contacts')->where('id', $this->contact->id)->update(['case_open' => 2]);
    expect(followPlan($this, $c))->stopped->toBe('open_case')->step->toBe(1);
    followRun($this);
    expect($this->dispatcher->dispatched)->toBe([])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}/follow-up")->assertOk()->json('data'))->toMatchArray(['state' => 'blocked', 'reason' => 'open_case', 'step' => 1, 'total' => 3]);

    // Con una solicitud abierta sigue normal, y cuando se resuelve el reclamo, también.
    DB::table('contacts')->where('id', $this->contact->id)->update(['case_open' => 1]);
    expect(followPlan($this, $c)->due())->toBeTrue();
});

it('OMITIR termina el ciclo: no se le vuelve a preguntar a la IA por ese chat hasta que el cliente escriba', function () {
    followRules($this, ['steps' => [2, 4]]);
    $c = followChat($this, 3);
    $ai = FakeAiGateway::install()->reply('OMITIR')->reply('No debería pedirse');
    followRun($this);
    Cache::flush();
    $this->travel(8)->hours();
    followRun($this);
    expect($ai->requests)->toHaveCount(1)->and($this->dispatcher->dispatched)->toBe([])
        ->and(followPlan($this, $c)->stopped)->toBe('finished')
        ->and(($this->in)(fn () => AgentTurn::query()->where('conversation_id', $c->id)->value('status')))->toBe('skipped');
});

it('si el canal lo rechaza tres veces, deja de gastar la IA en ese chat', function () {
    followRules($this);
    $c = followChat($this, 5);
    $this->dispatcher->respondWith(fn () => DispatchResult::denied('outside_24h_window'));
    $ai = FakeAiGateway::install();
    foreach (range(1, 5) as $i) {
        $ai->reply('Ana, ¿pudiste pensarlo?');
    }
    foreach (range(1, 5) as $i) {
        Cache::flush();
        followRun($this);
        $this->travel(1)->minutes();
    }
    expect($ai->requests)->toHaveCount(3)->and(followPlan($this, $c)->stopped)->toBe('unsent');
});

/* ---- Por dónde ---- */

it('la pregunta de permiso va en el último mensaje de las primeras 24 horas si después puede escribirle', function () {
    followRules($this, ['steps' => [4, 72], 'paid_templates' => true]);
    followTemplate($this);
    $c = followChat($this, 5);
    FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    followRun($this);
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)->and($sent[0]->context['interactive'] ?? null)->not->toBeNull()
        ->and($sent[0]->context['text'])->toStartWith('Ana, ¿pudiste pensarlo?')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', TeamOptIn::ASKED)->count()))->toBe(1);
    // Dijo que sí con el botón: no cuenta como respuesta y el siguiente sigue en pie.
    $this->travel(10)->minutes();
    ($this->in)(function () use ($c) {
        followMessage($this, $c, 'in', 'Sí, quiero', now(), ['button_payload' => 'igr_optin:y:t'.$c->id]);
        ConversationEvent::record($this->ws->id, $c->id, TeamOptIn::ANSWERED, 'contact', ['answer' => 'yes']);
        $c->refresh()->forceFill(['last_inbound_at' => now()->subSecond(), 'last_outbound_at' => now()])->save();
    });
    $plan = followPlan($this, $c);
    expect($plan->stopped)->toBeNull()->and($plan->step)->toBe(2);
});

it('sin con qué escribirle después (ni ventana de anuncio ni plantillas pagadas) no pide permiso', function () {
    followRules($this, ['steps' => [4, 72]]);
    followTemplate($this);
    followChat($this, 5);
    FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    followRun($this);
    expect($this->dispatcher->to($this->contact->id)[0]->context)->not->toHaveKey('interactive');
});

it('pasadas las 24 h en un número oficial: con permiso y plantillas pagadas sale la plantilla; sin ellas, nada', function () {
    followRules($this, ['steps' => [48]]);
    $template = followTemplate($this);
    followConsent($this);
    followChat($this, 49);
    $ai = FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    followRun($this);
    expect($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toBe([]);

    followRules($this, ['steps' => [48], 'paid_templates' => true]);
    followRun($this);
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)->and($sent[0]->templateId)->toBe($template)->and($sent[0]->kind->value)->toBe('marketing');
});

it('un número no oficial pasadas las 24 h: solo a quien dio permiso y dentro del horario legal', function () {
    ($this->in)(fn () => $this->account->forceFill(['provider' => 'imagina_whats'])->save());
    followRules($this, ['steps' => [48]]);
    // Viernes 20 de noviembre, 10:00.
    $this->travel(2)->days();
    followChat($this, 49);
    $ai = FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    followRun($this);
    expect($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toBe([]);

    // Domingo: con permiso, pero queda para el lunes.
    followConsent($this);
    Cache::flush();
    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota'));
    followRun($this);
    expect($this->dispatcher->dispatched)->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
    followRun($this);
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)->and($sent[0]->templateId)->toBeNull()->and($sent[0]->context['text'])->toBe('Ana, ¿pudiste pensarlo?');
});

it('el chat de la web sigue por correo a quien aceptó, y el siguiente se cuenta desde ese', function () {
    $web = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'external_id' => 'web', 'status' => 'active']));
    $mail = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Correo', 'external_id' => 'hola@clinica.test', 'status' => 'active']));
    ($this->in)(fn () => $this->contact->forceFill(['email' => 'ana@example.test', 'email_bidx' => BlindIndex::email($this->ws->id, 'ana@example.test')])->save());
    followRules($this, ['steps' => [24, 48]]);
    $c = followChat($this, 25, 'ai', $web);
    $ai = FakeAiGateway::install()->reply("Asunto: Tu blanqueamiento\nHola, Ana. ¿Pudiste pensarlo?")->reply('No');
    followRun($this);
    expect($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toBe([]);

    followConsent($this, 'email');
    Cache::flush();
    followRun($this);
    $sent = $this->dispatcher->to($this->contact->id);
    expect($sent)->toHaveCount(1)->and($sent[0]->channel)->toBe(Channel::Email)->and($sent[0]->channelAccountId)->toBe($mail->id)
        ->and($sent[0]->context)->toMatchArray(['subject' => 'Tu blanqueamiento', 'text' => 'Hola, Ana. ¿Pudiste pensarlo?']);
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'follow_up')->sole());
    expect($event->data)->toMatchArray(['via' => 'email', 'channel' => 'email', 'elsewhere' => true])
        ->and(followPlan($this, $c)->step)->toBe(2);
});

it('el correo: el asunto sale de la primera línea; sin ella, todo es el mensaje', function () {
    expect(FollowUpNudge::email("**Asunto:** Tu cita\n\nHola, Ana."))->toBe(['subject' => 'Tu cita', 'text' => 'Hola, Ana.'])
        ->and(FollowUpNudge::email('Hola, Ana.'))->toBe(['subject' => null, 'text' => 'Hola, Ana.']);
});

/* ---- La bandeja y el cierre por inactividad ---- */

it('la bandeja: dice cuál sigue y cuándo, se detiene y se retoma, y es de este espacio de trabajo', function () {
    followRules($this);
    $c = followChat($this, 1);
    $url = "{$this->api}/inbox/conversations/{$c->publicId()}/follow-up";
    $next = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data');
    expect($next)->toMatchArray(['state' => 'next', 'step' => 1, 'total' => 3, 'channel' => 'whatsapp', 'via' => 'text', 'paid' => false])
        ->and(CarbonImmutable::parse($next['at'])->getTimestamp())->toBe(now()->addHours(3)->getTimestamp());

    expect($this->putJson($url, ['active' => false])->assertOk()->json('data'))->toMatchArray(['state' => 'stopped', 'reason' => 'cancelled']);
    $this->travel(4)->hours();
    $ai = FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    followRun($this);
    expect($ai->requests)->toBe([]);
    $chat = $this->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect(json_encode($chat->json()))->toContain('follow_up_off');

    expect($this->putJson($url, ['active' => true])->assertOk()->json('data.state'))->toBe('next');
    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);

    // Otro espacio de trabajo no lo ve ni lo toca.
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otra');
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/inbox/conversations/{$c->publicId()}/follow-up")->assertNotFound();
    $this->actingAs($other)->putJson("/api/w/{$otherWs->publicId()}/inbox/conversations/{$c->publicId()}/follow-up", ['active' => false])->assertNotFound();
});

it('la bandeja explica por qué no saldrá: sin permiso pasadas las 24 horas', function () {
    followRules($this, ['steps' => [48], 'paid_templates' => true]);
    followTemplate($this);
    $c = followChat($this, 30);
    $url = "{$this->api}/inbox/conversations/{$c->publicId()}/follow-up";
    expect($this->actingAs($this->owner)->getJson($url)->assertOk()->json('data'))->toMatchArray(['state' => 'blocked', 'reason' => 'no_consent']);
    followRules($this, ['enabled' => false]);
    expect($this->getJson($url)->assertOk()->json('data'))->toBeNull();
});

it('sin IA (apagada o con el gasto del mes agotado) no se intenta ni se promete en el chat; al volver, sigue', function () {
    followRules($this);
    $c = followChat($this, 5);
    $ai = FakeAiGateway::install()->reply('Ana, ¿pudiste pensarlo?');
    $ai->enabled = false;
    $url = "{$this->api}/inbox/conversations/{$c->publicId()}/follow-up";
    expect($this->actingAs($this->owner)->getJson($url)->assertOk()->json('data'))->toBeNull()
        ->and(($this->in)(fn () => AgentFollowUp::pending($this->ws, AgentConfig::published($this->ws->id), $c->refresh())))->toBeFalse();
    followRun($this);
    expect(($this->in)(fn () => AgentTurn::query()->count()))->toBe(0);

    $ai->enabled = true;
    expect($this->getJson($url)->assertOk()->json('data.state'))->toBe('next');
    followRun($this);
    expect($this->dispatcher->to($this->contact->id))->toHaveCount(1);
});

it('el cierre por inactividad espera a que termine el seguimiento', function () {
    ($this->in)(function () {
        $settings = (array) $this->ws->settings;
        $settings['inbox']['service'] = ['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 2, 'close_hours' => 3]];
        $this->ws->forceFill(['settings' => $settings])->save();
    });
    followRules($this, ['steps' => [48], 'paid_templates' => true]);
    followTemplate($this);
    followConsent($this);
    $c = followChat($this, 30);
    expect(($this->in)(fn () => AgentFollowUp::pending($this->ws, AgentConfig::published($this->ws->id), $c)))->toBeTrue();
    $done = ($this->in)(fn () => app(CloseIdleChats::class)->handle($this->ws->refresh()));
    expect($done)->toBe(['reminded' => 0, 'closed' => 0])->and(($this->in)(fn () => $c->refresh()->status))->toBe('open')->and($this->dispatcher->dispatched)->toBe([]);
});

/* ---- Lo que logró ---- */

it('resultados: chats, respuestas y ventas de conversaciones después de un seguimiento; solo de este negocio', function () {
    followRules($this);
    $c = followChat($this, 5);
    ($this->in)(function () use ($c) {
        ConversationEvent::record($this->ws->id, $c->id, 'follow_up', 'ai', ['step' => 1, 'total' => 3, 'via' => 'text', 'channel' => 'whatsapp']);
        DB::table('conversation_events')->where('kind', 'follow_up')->update(['created_at' => now()->subDays(2)]);
        followMessage($this, $c, 'in', 'Sí, agéndame', now()->subDay());
    });
    $data = $this->actingAs($this->owner)->getJson("{$this->api}/agent/follow-ups?days=30")->assertOk()->json('data');
    expect($data['enabled'])->toBeTrue()->and($data['results'])->toMatchArray(['sent' => 1, 'chats' => 1, 'replied' => 1, 'reply_rate' => 1, 'orders' => 0, 'revenue' => '0.00'])
        ->and($data['channels'])->toBe(['official' => true, 'unofficial' => false, 'template' => false, 'email' => false]);

    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otra');
    expect($this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/follow-ups")->assertOk()->json('data.results.sent'))->toBe(0);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/agent/follow-ups")->assertOk();
});
