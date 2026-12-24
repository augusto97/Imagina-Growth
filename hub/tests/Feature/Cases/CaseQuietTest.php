<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Support\CaseMark;
use App\Domain\Cases\Support\CasePrivacy;
use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Actions\RevertContactMerge;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Reviews\Actions\SendReviewRequests;
use App\Domain\Reviews\Models\ReviewRequest;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Sin promociones mientras reclama (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.6): a quien tiene abierta una queja, un reclamo, una devolución o
 * una garantía no le llegan campañas ni automatizaciones de venta. Lo de su pedido, su cita, un cobro y la novedad de su caso sigue saliendo.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this, real: true);
    Http::fake(['https://graph.test/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
});

/** Lo que decide hoy la política para esa persona. */
function cqCheck($test, MessageKind $kind = MessageKind::Marketing, ?Contact $contact = null, Channel $channel = Channel::Email): PolicyDecision
{
    return casIn($test, fn () => app(SendPolicy::class)->check(new PolicyRequest(Workspace::query()->findOrFail($test->ws->id), Contact::query()->findOrFail(($contact ?? $test->contact)->id), $channel, $kind)));
}

function cqResolve($test, $case): void
{
    casDo($test, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro.', [], false, $test->owner->id));
}

function cqSend($test, MessageKind $kind = MessageKind::Marketing, ?string $key = null): DispatchResult
{
    return casIn($test, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'flow', sourceId: 'fl_01', templateId: 'tpl_wa', idempotencyKey: $key)));
}

function cqMark($test, ?Contact $contact = null): int
{
    return (int) DB::table('contacts')->where('id', ($contact ?? $test->contact)->id)->value('case_open');
}

it('con una queja, un reclamo, una devolución o una garantía sin resolver no le llegan promociones; con una solicitud o una sugerencia, sí', function (string $kind, bool $quiet) {
    $case = casOpen($this, ['kind' => $kind, 'tell' => false]);
    $decision = cqCheck($this);
    expect($decision->allowed())->toBe(! $quiet)->and($decision->reason)->toBe($quiet ? PolicyDecision::OPEN_CASE : null)
        // Lo de su pedido, su cita y su caso no se toca.
        ->and(cqCheck($this, MessageKind::Utility)->allowed())->toBeTrue()->and(cqCheck($this, MessageKind::Transactional)->allowed())->toBeTrue();

    cqResolve($this, $case);
    expect(cqCheck($this)->allowed())->toBeTrue();
})->with([['complaint', true], ['claim', true], ['return', true], ['warranty', true], ['request', false], ['suggestion', false]]);

it('sigue lo que le pase al caso: con otro tipo, otro caso, anulado o vuelto a abrir', function () {
    $case = casOpen($this, ['kind' => 'request', 'tell' => false]);
    expect(cqMark($this))->toBe(CaseMark::OPEN)->and(cqCheck($this)->allowed())->toBeTrue();
    casDo($this, fn (CaseDesk $d) => $d->edit($case, ['kind' => 'claim'], $this->owner->id));
    expect(cqMark($this))->toBe(CaseMark::UPSET)->and(cqCheck($this)->reason)->toBe(PolicyDecision::OPEN_CASE);

    // Con dos, basta uno: al resolver el primero sigue el otro.
    $second = casOpen($this, ['kind' => 'warranty', 'tell' => false]);
    cqResolve($this, $case);
    expect(cqCheck($this)->reason)->toBe(PolicyDecision::OPEN_CASE);
    casDo($this, fn (CaseDesk $d) => $d->cancel($second, 'Se abrió por error.', false, $this->owner->id));
    expect(cqMark($this))->toBe(CaseMark::NONE)->and(cqCheck($this)->allowed())->toBeTrue();

    // «No quedó resuelto».
    casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'Llegó roto otra vez.'));
    expect(cqCheck($this)->reason)->toBe(PolicyDecision::OPEN_CASE);
});

it('se apaga en los ajustes de los casos', function () {
    casOpen($this, ['tell' => false]);
    casSettings($this, ['quiet' => false]);
    expect(cqCheck($this)->allowed())->toBeTrue();
    casSettings($this, ['quiet' => true]);
    expect(cqCheck($this)->reason)->toBe(PolicyDecision::OPEN_CASE);
});

it('primero lo que ya se decía: quien se dio de baja sigue «Se dio de baja»', function () {
    casOpen($this, ['tell' => false]);
    DB::table('contact_consents')->where('contact_id', $this->contact->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
    expect(cqCheck($this)->reason)->toBe(PolicyDecision::NO_CONSENT);
});

it('saberlo no cuesta una consulta: ni por mensaje ni en un negocio sin casos', function () {
    $queries = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        cqCheck($this);
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $before = $queries();
    casOpen($this, ['tell' => false]);
    $after = $queries();
    expect(implode("\n", [...$before, ...$after]))->not->toContain('support_cases')->and(count($after))->toBeLessThanOrEqual(count($before));

    // Si la ficha se trajo a medias, se pregunta: nunca se deja pasar por no saber.
    $partial = casIn($this, fn () => app(SendPolicy::class)->check(new PolicyRequest(Workspace::query()->findOrFail($this->ws->id),
        Contact::query()->select(['id', 'workspace_id', 'email_bidx', 'country', 'relationship'])->findOrFail($this->contact->id), Channel::Email, MessageKind::Marketing)));
    expect($partial->reason)->toBe(PolicyDecision::OPEN_CASE);
});

it('lo que esperaba en la fila no sale si mientras tanto abrió un caso, y su historia dice por qué', function () {
    Queue::fake([SendMessageJob::class]);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    $sent = cqSend($this);
    expect($sent->status)->toBe(DispatchResult::QUEUED);
    $case = casOpen($this, ['tell' => false]);
    $message = casIn($this, fn () => Message::findByPublicId((string) $sent->messageId) ?? Message::query()->latest('id')->firstOrFail());
    casIn($this, fn () => app()->call([new SendMessageJob($this->ws->id, $message->id), 'handle']));

    $message->refresh();
    expect($message->status)->toBe('denied')->and($message->policy_reason)->toBe(PolicyDecision::OPEN_CASE)
        ->and($message->failed_reason)->toBe('Tiene un reclamo abierto: no recibe promociones hasta que se resuelva');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph.test'));
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->contact->publicId()}/messages")->assertOk()->json('data.0');
    expect($row['failed_reason'])->toContain('reclamo abierto');

    // El cupo que había apartado vuelve: al resolverlo, ese mismo día le puede llegar otra.
    cqResolve($this, $case);
    expect(cqSend($this)->status)->toBe(DispatchResult::QUEUED);
});

it('nada queda esperando a que se resuelva: lo que no salió no aparece semanas después', function () {
    Queue::fake([SendMessageJob::class]);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 20:00', 'America/Bogota')); // fuera de horario
    $case = casOpen($this, ['tell' => false]);
    $denied = cqSend($this);
    expect($denied->status)->toBe(DispatchResult::DENIED)->and($denied->reason)->toBe(PolicyDecision::OPEN_CASE)->and($denied->until)->toBeNull();
    $this->travel(20)->days();
    cqResolve($this, $case);
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect(casIn($this, fn () => Message::query()->count()))->toBe(0);
});

/** Una automatización que espera dos días, escribe, espera otros dos y vuelve a escribir. */
function cqFlow($test, string $kind = 'marketing', string $event = 'lead.created'): Flow
{
    app()->forgetInstance(TemplateRenderer::class); // con la plantilla de verdad

    return casIn($test, function () use ($test, $kind, $event) {
        $wa = WaTemplate::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'name' => 'vuelve', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}, esta semana tenemos novedades.']]]);
        $template = Template::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'name' => 'Vuelve', 'category' => 'marketing', 'status' => 'ready', 'wa_template_id' => $wa->id,
            'variables' => ['body' => ['1' => '{{ contacto.nombre }}']]]);
        $send = fn (string $id) => ['id' => $id, 'type' => 'send_whatsapp', 'config' => ['template_id' => $template->publicId(), 'kind' => $kind] + ($kind === 'marketing' ? [] : ['reclassify_reason' => 'Es un aviso de su pedido.'])];
        $wait = fn (string $id) => ['id' => $id, 'type' => 'wait', 'config' => ['duration' => ['value' => 2, 'unit' => 'days']]];
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Vuelve a comprar', 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], $wait('w1'), $send('m1'), $wait('w2'), $send('m2')],
                'edges' => [['from' => 'trigger', 'to' => 'w1'], ['from' => 'w1', 'to' => 'm1'], ['from' => 'm1', 'to' => 'w2'], ['from' => 'w2', 'to' => 'm2']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

/** @return array<string, string> en qué quedó cada mensaje de la automatización */
function cqSteps($test): array
{
    return casIn($test, fn () => FlowRunStep::query()->whereIn('node_id', ['m1', 'm2'])->orderBy('id')->get()
        ->mapWithKeys(fn (FlowRunStep $s) => [$s->node_id => $s->outcome.(($s->details['reason'] ?? null) !== null ? ':'.$s->details['reason'] : '')])->all());
}

it('la automatización que ya estaba esperando no le escribe mientras reclama, y sigue cuando se resuelve', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    $flow = cqFlow($this);
    casIn($this, fn () => app(EnrollContacts::class)->handle($flow, [$this->contact->id]));
    $case = casOpen($this, ['tell' => false]);

    $this->travel(2)->days();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect(cqSteps($this))->toBe(['m1' => 'denied:open_case'])->and(casIn($this, fn () => FlowRun::query()->sole()->status))->toBe(FlowRun::WAITING);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph.test'));

    cqResolve($this, $case);
    $this->travel(2)->days();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    // El primero no se recupera: ya pasó su momento. El segundo sale normal.
    expect(cqSteps($this))->toBe(['m1' => 'denied:open_case', 'm2' => 'sent'])->and(casIn($this, fn () => Message::query()->pluck('status')->all()))->toBe(['sent']);
});

it('un aviso de servicio de una automatización sí le llega aunque reclame', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    $flow = cqFlow($this, 'utility');
    casOpen($this, ['tell' => false]);
    casIn($this, fn () => app(EnrollContacts::class)->handle($flow, [$this->contact->id]));
    $this->travel(2)->days();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect(cqSteps($this))->toBe(['m1' => 'sent']);
});

it('la que empieza porque se abrió su caso le habla de ese caso, y sí le llega', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    cqFlow($this, event: 'case.opened');
    casOpen($this, ['tell' => false]);
    $this->travel(2)->days();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect(cqSteps($this))->toBe(['m1' => 'sent']);
});

it('la que empieza porque a su caso le falta poco para vencerse también le habla de ese caso (0.93.0)', function (string $moment, ?string $reason) {
    casOpen($this, ['tell' => false]);
    $decision = casIn($this, function () use ($moment) {
        $flow = Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Algo no pasa', 'status' => Flow::ACTIVE, 'trigger' => ['type' => 'watch', 'moment' => $moment, 'for' => ['value' => 2, 'unit' => 'days'], 'settings' => []]]);

        return app(SendPolicy::class)->check(new PolicyRequest(Workspace::query()->findOrFail($this->ws->id), Contact::query()->findOrFail($this->contact->id), Channel::WhatsApp, MessageKind::Marketing, account: $this->wa,
            at: CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'), flowId: $flow->id));
    });
    expect($decision->reason)->toBe($reason);
})->with([['case_due_soon', null], ['customer_silent', PolicyDecision::OPEN_CASE]]);

it('la que empieza porque se resolvió uno no le pide una reseña si todavía reclama por otro', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    cqFlow($this, event: 'case.resolved');
    $first = casOpen($this, ['tell' => false]);
    casOpen($this, ['kind' => 'return', 'tell' => false]);
    cqResolve($this, $first);
    $this->travel(2)->days();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    expect(cqSteps($this))->toBe(['m1' => 'denied:open_case']);
});

it('una llamada para vender tampoco; devolverle la llamada, sí', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    $call = fn (MessageKind $kind): PolicyDecision => casIn($this, fn () => app(SendPolicy::class)->call(new PolicyRequest($this->ws->fresh(), $this->contact->fresh(), Channel::WhatsApp, $kind, 'call', $this->wa, humanAgent: true)));
    expect($call(MessageKind::Marketing)->allowed())->toBeTrue();
    casOpen($this, ['tell' => false]);
    expect($call(MessageKind::Marketing)->reason)->toBe(PolicyDecision::OPEN_CASE)->and($call(MessageKind::Service)->allowed())->toBeTrue();
});

it('recordarle un pago sigue saliendo: no es una promoción', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    $chat = casChat($this, more: ['last_inbound_at' => now()->subDays(2), 'window_expires_at' => null]);
    casIn($this, fn () => $this->wa->forceFill(['provider' => 'zender', 'config' => ['base_url' => 'https://zender.test', 'secret' => 'x', 'account' => '1']])->save());
    casOpen($this, ['tell' => false]);
    $request = fn () => new PolicyRequest($this->ws->fresh(), $this->contact->fresh(), Channel::WhatsApp, MessageKind::Service, 'inbox', $this->wa->fresh(), humanAgent: true);
    casIn($this, function () use ($request, $chat) {
        // Como un seguimiento de venta no sale; como recordatorio de un cobro, sí.
        expect(app(SendPolicy::class)->followUp($request())->reason)->toBe(PolicyDecision::OPEN_CASE)
            ->and(app(SendPolicy::class)->reminder($request(), answering: false)->allowed())->toBeTrue()
            ->and(app(SendPolicy::class)->reminder($request(), answering: true)->allowed())->toBeTrue()
            ->and($chat->exists)->toBeTrue();
    });
});

it('al unir dos fichas manda el caso de cualquiera de las dos, y al separarlas cada una vuelve a lo suyo', function () {
    $other = casPerson($this, 'Ana María', '+573009998877', 'anam@ejemplo.com');
    casIn($this, fn () => $this->grant($other, 'email'));
    $case = casOpen($this, ['contact' => $other, 'tell' => false]);
    expect(cqMark($this))->toBe(CaseMark::NONE)->and(cqMark($this, $other))->toBe(CaseMark::UPSET);

    $merge = casIn($this, fn () => app(MergeContacts::class)->handle($this->contact->refresh(), $other->refresh(), 'manual'))['merge'];
    expect(cqMark($this))->toBe(CaseMark::UPSET)->and(cqCheck($this)->reason)->toBe(PolicyDecision::OPEN_CASE);

    casIn($this, fn () => app(RevertContactMerge::class)->handle(ContactMerge::query()->findOrFail($merge->id)));
    expect(cqMark($this))->toBe(CaseMark::NONE)->and(cqMark($this, $other))->toBe(CaseMark::UPSET)->and(cqCheck($this)->allowed())->toBeTrue();

    // Resuelto después de separarlas, la que lo tenía queda libre.
    cqResolve($this, $case);
    expect(cqMark($this, $other))->toBe(CaseMark::NONE);
});

it('si pide que borren sus datos no queda marcada', function () {
    casOpen($this, ['tell' => false]);
    casIn($this, fn () => CasePrivacy::forget($this->ws->id, [$this->contact->id]));
    expect(cqMark($this))->toBe(CaseMark::NONE);
});

it('cada noche se corrige lo que haya quedado mal, solo en quien tiene casos', function () {
    $case = casOpen($this, ['tell' => false]);
    $clean = casPerson($this, 'Berta', '+573001112233');
    DB::table('contacts')->where('id', $this->contact->id)->update(['case_open' => 0]);
    $this->artisan('igr:cases:marks')->assertSuccessful();
    expect(cqMark($this))->toBe(CaseMark::UPSET)->and(cqMark($this, $clean))->toBe(CaseMark::NONE);

    // Se resolvió sin que se enterara su ficha.
    DB::table('support_cases')->where('id', $case->id)->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
    $this->artisan('igr:cases:marks')->assertSuccessful();
    expect(cqMark($this))->toBe(CaseMark::NONE);
});

it('no se le pide una reseña mientras reclama, aunque se mande como un aviso del pedido', function (string $kind) {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'America/Bogota'));
    [$order, $request] = casIn($this, function () use ($kind) {
        $template = Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'name' => 'Pedir reseña', 'category' => 'marketing', 'status' => 'ready', 'subject' => '¿Cómo te fue?', 'body_html' => '<p>Cuéntanos</p>']);
        ReviewSettings::save($this->ws, ['request' => ['enabled' => true, 'days' => 0, 'channels' => ['email'], 'email_template_id' => $template->publicId(), 'kind' => $kind, 'reclassify_reason' => 'Es parte de la entrega.', 'skip_reviewed' => false]]);
        $order = Order::query()->forceCreate(['workspace_id' => $this->ws->id, 'site_id' => Site::query()->firstOrFail()->id, 'contact_id' => $this->contact->id, 'external_id' => '1234', 'number' => '1234', 'status' => 'completed', 'currency' => 'COP', 'total' => '185000.00']);

        return [$order, ReviewRequest::query()->create(['workspace_id' => $this->ws->id, 'order_id' => $order->id, 'contact_id' => $this->contact->id, 'products' => ['88'], 'kind' => $kind, 'scheduled_for' => now()->subMinute(), 'expires_at' => now()->addDays(60)])];
    });
    casOpen($this, ['orderId' => $order->id, 'tell' => false]);
    app(SendReviewRequests::class)->handle(CarbonImmutable::now());
    $request->refresh();
    expect($request->status)->toBe('skipped')->and($request->skip_reason)->toBe('open_case')->and(casIn($this, fn () => Message::query()->count()))->toBe(0);
})->with(['marketing', 'utility']);

it('su ficha dice que ahora no recibe promociones y por qué', function () {
    $url = "/api/w/{$this->ws->publicId()}/contacts/{$this->contact->publicId()}";
    $profile = $this->actingAs($this->owner)->getJson($url)->assertOk()->json();
    expect(data_get($profile, 'promos_paused', 'falta'))->toBeNull();
    $case = casOpen($this, ['tell' => false]);
    expect($this->getJson($url)->json('promos_paused'))->toBe('open_case');
    casSettings($this, ['quiet' => false]);
    expect($this->getJson($url)->json('promos_paused'))->toBeNull();
    casSettings($this, ['quiet' => true]);
    cqResolve($this, $case);
    expect($this->getJson($url)->json('promos_paused'))->toBeNull();
});
