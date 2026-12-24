<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Events\CaseMoved;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseRoute;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

/*
 * Ayudas de las pruebas de casos (0.91.0). Todas llevan el prefijo `cas`. El archivo que las usa pone `uses(MessagingFixtures::class)`: ese
 * negocio de Colombia tiene WhatsApp oficial, correo y a Ana. El de siempre: un reclamo porque el pedido llegó roto.
 */

/** Es el lunes 4 de enero de 2027 a las 8 de la mañana en Bogotá. Los mensajes no salen: quedan en `$test->mailer`. Con `$real`, sí salen. */
function casSetup($test, bool $real = false): void
{
    $test->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $test->setUpMessaging();
    $test->connectedSite($test->ws, 'tienda.test');
    if (! $real) {
        $test->mailer = FakeMessageDispatcher::install();
    }
}

/** Con el espacio de trabajo activo, como en una petición del panel. */
function casIn($test, Closure $do): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $do);
}

/** Un paso, y el caso como quedó. */
function casDo($test, Closure $do): SupportCase
{
    return casIn($test, fn () => $do(app(CaseDesk::class)));
}

/** @param  array<string, mixed>  $more  lo de `CaseInput` */
function casInput($test, array $more = []): CaseInput
{
    return new CaseInput(...$more + ['kind' => 'claim', 'what' => 'El pedido llegó con la tapa rota y se regó la mitad.', 'contact' => $test->contact]);
}

/** Uno nuevo. Con `via`, por dónde entró; con `by`, quién lo abre. */
function casOpen($test, array $more = []): SupportCase
{
    [$via, $by, $key] = [$more['via'] ?? 'team', array_key_exists('by', $more) ? $more['by'] : $test->owner->id, $more['key'] ?? null];
    unset($more['via'], $more['by'], $more['key']);

    return casDo($test, fn (CaseDesk $d) => $d->open(casInput($test, $more), $via, $by, $key));
}

function casNow($test, SupportCase $case): SupportCase
{
    return casIn($test, fn () => SupportCase::query()->findOrFail($case->id));
}

/** El motivo por el que no se pudo; null si se pudo. */
function casRefused(Closure $do): ?string
{
    try {
        $do();
    } catch (CaseRefused $e) {
        return $e->reason;
    }

    return null;
}

/** @return list<string> la historia, en orden */
function casHistory(SupportCase $case): array
{
    return SupportCaseEvent::withoutWorkspaceScope()->where('case_id', $case->id)->orderBy('created_at')->orderBy('id')->pluck('kind')->all();
}

function casLast(SupportCase $case, string $kind): SupportCaseEvent
{
    return SupportCaseEvent::withoutWorkspaceScope()->where('case_id', $case->id)->where('kind', $kind)->orderByDesc('id')->firstOrFail();
}

/** Los eventos del contrato que salieron, con lo que llevan. */
function casEvents($test, string $event): array
{
    return array_map(fn (array $r) => json_decode($r['p'], true), $test->chRows($test->ws,
        'SELECT toString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = {event:String} ORDER BY occurred_at', ['event' => $event]));
}

/** Un chat de esa persona por esa cuenta, con las 24 horas abiertas. */
function casChat($test, ?Contact $contact = null, ?ChannelAccount $account = null, array $more = []): Conversation
{
    return casIn($test, fn () => Conversation::query()->create($more + ['workspace_id' => $test->ws->id, 'channel_account_id' => ($account ?? $test->wa)->id, 'contact_id' => ($contact ?? $test->contact)->id,
        'status' => 'open', 'ai_mode' => 'auto', 'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
}

/** La plantilla de WhatsApp «Novedad de tu caso», elegida en los ajustes y como la tenga Meta. */
function casTemplate($test, string $status = 'APPROVED'): Template
{
    $template = casIn($test, function () use ($test, $status) {
        $wa = WaTemplate::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'name' => 'novedad_caso', 'language' => 'es', 'category' => 'UTILITY', 'status' => $status,
            'components' => [['type' => 'BODY', 'text' => 'Novedad de tu caso {{1}}: {{2}}. Te respondemos a más tardar el {{3}}. Míralo aquí: {{4}}']]]);

        return Template::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'name' => 'Novedad de tu caso', 'category' => 'utility', 'status' => 'ready', 'wa_template_id' => $wa->id,
            'variables' => ['body' => ['1' => '{{ caso.numero }}', '2' => '{{ caso.novedad }}', '3' => '{{ caso.fecha }}', '4' => '{{ caso.enlace }}']]]);
    });
    casSettings($test, ['template' => $template->publicId()]);

    return $template;
}

/** Alguien más, con el correo y el teléfono que se le den. */
function casPerson($test, string $name, ?string $phone = null, ?string $email = null): Contact
{
    return casIn($test, fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO', 'phone' => $phone, 'email' => $email,
        'phone_bidx' => $phone !== null ? BlindIndex::phone($test->ws->id, $phone) : null, 'email_bidx' => $email !== null ? BlindIndex::email($test->ws->id, $email) : null]));
}

function casAgent($test): User
{
    return $test->addMember($test->ws, WorkspaceRole::Agent, true);
}

function casSettings($test, array $values): void
{
    CaseSettings::save($test->ws, $values);
}

/** Por dónde se le escribiría hoy. */
function casRoute($test, SupportCase $case, ?string $userId = null): CaseRoute
{
    return casIn($test, fn () => app(CaseMessenger::class)->route($test->ws, SupportCase::query()->findOrFail($case->id), $userId));
}

/** @return list<string> lo que se le escribió, en orden */
function casTexts($test): array
{
    return array_map(fn (OutboundMessage $m) => (string) ($m->context['text'] ?? json_encode($m->context, JSON_UNESCAPED_UNICODE)), $test->mailer->dispatched);
}

/** @return list<string> de qué se enteró la app mientras se hacía eso */
function casMoves(Closure $do): array
{
    [$moves, $on] = [[], true];
    Event::listen(CaseMoved::class, function (CaseMoved $e) use (&$moves, &$on): void {
        if ($on) {
            $moves[] = $e->kind;
        }
    });
    $do();
    $on = false;

    return $moves;
}
