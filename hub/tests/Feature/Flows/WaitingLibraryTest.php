<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ActivateWaitingFlows;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\PublishAndActivate;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WaTemplateText;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;
use Tests\Feature\Flows\Support\WaitingThings;

uses(WaitingFlows::class);

/*
 * Las listas de «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2, flujos 39 a 43 de la biblioteca): quedan en borrador, traen su
 * mensaje escrito, dicen lo que les falta para prenderse y hacen lo que dice su tarjeta. Prefijo: «wlb».
 */

const WAITING_LIBRARY = ['payment_link_unpaid', 'appointment_unconfirmed', 'order_not_shipped', 'subscription_renews', 'chat_unanswered'];

beforeEach(function () {
    $this->waitingWorld(); // miércoles 18 de noviembre de 2026, 10:00 en Bogotá
});

/** Los mensajes de esa automatización como quedan en la realidad: los de la biblioteca, con los de WhatsApp ya aprobados por Meta. */
function wlbTemplates($test, string $key): void
{
    foreach (LibraryAdapter::templateKeys(FlowLibrary::find($key)['graph']) as $template) {
        if ($template === 'team_alert') {
            continue;
        }
        Template::query()->where('library_key', $template)->delete();
        $installed = TemplateLibrary::install($test->ws, $template);
        if ($installed->channel === 'whatsapp') {
            $compiled = WhatsAppLibrary::compile((array) TemplateLibrary::entry($template), (string) $installed->body_text);
            $id = $test->approvedWaTemplate($compiled['name']);
            DB::table('wa_templates')->where('id', $id)->update(['components' => json_encode(WhatsAppLibrary::components($compiled))]);
            $installed->forceFill(['wa_template_id' => $id, 'variables' => $compiled['variables']])->save();
        }
    }
}

/** La de la biblioteca, revisada y prendida por la persona, también con los que ya están así. */
function wlbOn($test, string $key, bool $onlyNew = false): Flow
{
    return $test->inside(function () use ($test, $key, $onlyNew): Flow {
        wlbTemplates($test, $key);
        $flow = app(CreateFlowFromLibrary::class)->handle($key, false)['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: $onlyNew);

        return $flow->refresh();
    });
}

/** Cada mensaje que salió: con qué plantilla (null si se contestó en el chat) y qué dice, con los datos de ese recorrido. */
function wlbSent($test): array
{
    return $test->inside(fn () => array_map(function (OutboundMessage $m) use ($test): array {
        if ($m->templateId === null) {
            return ['key' => null, 'kind' => $m->kind->value, 'text' => (string) $m->context['text']];
        }
        $template = Template::query()->findOrFail(PrefixedId::decode(Template::ID_PREFIX, (string) $m->templateId) ?? $m->templateId);
        $rendered = app(TemplateRenderer::class)->render($template->publicId(), new RenderContext($test->ws, Contact::query()->find($m->contactId), $m->context));

        // Lo de WhatsApp sale como parámetros de la plantilla de Meta: se arma como lo leería la persona.
        $text = $m->channel === Channel::WhatsApp ? WaTemplateText::compose(WaTemplate::query()->findOrFail($template->wa_template_id), $rendered->waComponents) : $rendered->subject.' '.$rendered->text;

        return ['key' => $template->library_key, 'kind' => $m->kind->value, 'text' => trim($text)];
    }, $test->sent->dispatched));
}

/** @return array<string, string> lo que quedó de cada paso del recorrido, por su nodo */
function wlbSteps($test, FlowRun $run): array
{
    return array_map(fn (FlowRunStep $s): string => $s->outcome, $test->steps($run));
}

it('quedan en borrador aunque se pida activarlas, sin que les falte nada, y se prenden después', function (string $key, string $type) {
    $this->ws->forceFill(['settings' => ['business_type' => $type, 'vertical' => $type === 'services' ? 'health' : 'store']])->save();

    $created = $this->actingAs($this->owner)->postJson($this->api('/library/'.$key), ['activate' => true])->assertCreated()->json();

    expect($created['activated'])->toBeFalse()->and($created['status'])->toBe('draft')->and($created['issues'])->toBe([])
        ->and($this->inside(fn () => Flow::query()->sole()->waiting_since))->toBeNull();
    $flow = $this->inside(fn () => Flow::query()->sole());
    $this->inside(function () use ($flow) {
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    expect($this->inside(fn () => $flow->refresh()->status))->toBe(Flow::ACTIVE);
})->with(WAITING_LIBRARY)->with(['services', 'store']);

it('con un solo canal quedan sin los pasos del otro y sin que les falte nada', function (string $key, string $missing) {
    $this->inside(fn () => ChannelAccount::query()->where('channel', $missing)->update(['status' => 'disconnected']));

    $created = $this->inside(fn () => app(CreateFlowFromLibrary::class)->handle($key, false));

    $types = array_column((array) $this->inside(fn () => $created['flow']->draftVersion()->graph['nodes'] ?? []), 'type');
    expect($created['issues'])->toBe([])->and($types)->not->toContain($missing === 'whatsapp' ? 'send_whatsapp' : 'send_email');
})->with(WAITING_LIBRARY)->with(['whatsapp', 'email']);

it('la regla de cada una es la que dice su tarjeta y vale tal como está', function () {
    $rules = [];
    foreach (WAITING_LIBRARY as $i => $key) {
        $flow = FlowLibrary::find($key);
        $rule = $this->inside(fn () => WatchRule::of($flow['trigger']));
        expect($flow['number'])->toBe(39 + $i)->and($rule)->not->toBeNull($key)->and($flow['trigger']['moment'])->toBe($key);
        $rules[$key] = [$rule->seconds / 3600, $rule->inHours];
    }
    expect($rules)->toEqual([
        'payment_link_unpaid' => [24, false], 'appointment_unconfirmed' => [22, false], 'order_not_shipped' => [48, false], 'subscription_renews' => [120, false], 'chat_unanswered' => [0.5, true],
    ]);
});

it('lo que le llega al cliente es un aviso de algo suyo, con su justificación', function () {
    foreach (WAITING_LIBRARY as $key) {
        foreach (FlowLibrary::find($key)['graph']['nodes'] as $node) {
            if (in_array($node['type'], ['send_whatsapp', 'send_email'], true)) {
                expect($node['config']['kind'])->toBe('utility', $key)->and($node['config']['reclassify_reason'])->toContain('Ley 2300, art. 8');
            }
        }
    }
});

it('39: el enlace que nadie paga se recuerda una vez y, si sigue igual, deja la tarea de llamar', function () {
    $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    wlbOn($this, 'payment_link_unpaid');
    $this->later(1);

    [$sent] = wlbSent($this);
    expect($sent['key'])->toBe('wa_payment_link_unpaid')->and($sent['kind'])->toBe('utility')->and($sent['text'])->toContain('Logo')->toContain('150.000')->not->toContain('{{');
    expect($this->inside(fn () => LeadTask::query()->count()))->toBe(0);

    $this->later(1500);

    expect(wlbSent($this))->toHaveCount(1)
        ->and($this->inside(fn () => LeadTask::query()->sole()->only(['kind', 'title'])))->toBe(['kind' => 'call', 'title' => 'No ha pagado el enlace que le mandaron: llámalo.']);
});

it('39: si paga después del recordatorio, no queda la tarea', function () {
    $things = $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    wlbOn($this, 'payment_link_unpaid');
    $this->later(1);
    DB::table('payment_links')->where('id', $things['things']['payment_link_unpaid'])->update(['status' => 'paid', 'paid_at' => now()]);

    $this->later(1500);

    expect($this->runs()[0]->exit_reason)->toBe('not_needed')->and($this->inside(fn () => LeadTask::query()->count()))->toBe(0);
});

it('40: a quien no confirma le pregunta otra vez y, si en tres horas no contesta, deja la tarea de llamar', function () {
    $things = $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    wlbOn($this, 'appointment_unconfirmed');
    $this->later(1);

    [$sent] = wlbSent($this);
    expect($sent['key'])->toBe('wa_appointment_unconfirmed')->and($sent['text'])->toContain('Valoración')->toContain('19 de noviembre')->toContain('todavía no nos confirmas');

    $this->later(200);
    expect($this->inside(fn () => LeadTask::query()->sole()->title))->toBe('Tiene una cita y no ha confirmado: llámalo para confirmarla o liberar el horario.');

    // La que confirma no deja nada.
    DB::table('appointments')->where('id', $things['things']['appointment_unconfirmed'])->update(['status' => 'confirmed']);
    expect($this->runs())->toHaveCount(1);
});

it('41: primero le avisa al equipo y, dos días después, le cuenta al cliente una mañana de lunes a sábado', function () {
    $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    wlbOn($this, 'order_not_shipped');
    $this->later(1);
    expect(array_column(wlbSent($this), 'key'))->toBe(['team_alert'])
        ->and($this->sent->dispatched[0]->context['aviso']['url'])->toEndWith('/w/'.$this->ws->publicId().'/contactos/'.PrefixedId::encode(Contact::ID_PREFIX, (string) $this->runs()[0]->contact_id))
        // Dice cuál es, sin tener que abrirlo.
        ->and($this->sent->dispatched[0]->context['aviso']['detalle'])->toBe('Pedido 1001 · $ 90.000 · desde el 15 de noviembre a las 10:00 a. m.');

    $this->later(2880); // viernes 20, 10:01: ya pasó la hora de ese día
    expect(wlbSent($this))->toHaveCount(1);
    $this->later(1440); // sábado 21, 10:01

    $sent = wlbSent($this);
    expect(array_column($sent, 'key'))->toBe(['team_alert', 'wa_order_delay'])->and($sent[1]['text'])->toContain('#1001')->toContain('tardando');
});

it('41: si lo despachan antes, al cliente no se le dice nada', function () {
    $things = $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    wlbOn($this, 'order_not_shipped');
    $this->later(1);
    DB::table('orders')->where('id', $things['things']['order_not_shipped'])->update(['status' => 'completed']);

    $this->later(2880);
    $this->later(1440);

    expect(array_column(wlbSent($this), 'key'))->toBe(['team_alert'])->and($this->runs()[0]->exit_reason)->toBe('not_needed');
});

it('42: dice cuándo y cuánto se le va a cobrar; si no hay por dónde avisarle, lo sabe el equipo', function (bool $reaches) {
    $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    if (! $reaches) {
        $this->sent->respondWith(fn (OutboundMessage $m) => $m->to === null && $m->contactId !== null && $m->sourceType === 'flow' && $m->kind->value === 'utility' ? DispatchResult::denied('no_address') : null);
    }
    wlbOn($this, 'subscription_renews');
    $this->later(1);

    $sent = wlbSent($this);
    if ($reaches) {
        expect(array_column($sent, 'key'))->toBe(['wa_subscription_renews'])->and($sent[0]['text'])->toContain('21 de noviembre')->toContain('89.000')->toContain('se cobra sola');
    } else {
        expect(array_column($sent, 'key'))->toBe(['team_alert'])->and(last($this->sent->dispatched)->context['aviso']['detalle'])->toBe('$ 89.000 · el 21 de noviembre');
    }
    expect($this->runs()[0]->status)->toBe(FlowRun::COMPLETED);
})->with(['le llega' => [true], 'no hay cómo' => [false]]);

it('43: le pasa el chat a otra persona, lo marca y, si en una hora nadie contesta, se disculpa y avisa', function () {
    $laura = $this->seller('Laura');
    $pedro = $this->seller('Pedro');
    $chat = $this->waitingChat(0, ['assignee_id' => $laura->id]);
    wlbOn($this, 'chat_unanswered');
    $this->later(31);

    $now = $this->chat($chat, []);
    expect($now->assignee_id)->toBe($pedro->id)->and($now->labels)->toBe(['Demorado'])->and($this->sent->dispatched)->toBe([]);

    $this->later(61);

    [$run] = $this->runs();
    expect(wlbSteps($this, $run))->toMatchArray(['label' => 'continue', 'other' => 'continue', 'sorry' => 'sent', 'team' => 'sent'])
        ->and(array_column(wlbSent($this), 'text', 'key'))->toHaveKey('team_alert')
        ->and(wlbSent($this)[0])->toBe(['key' => null, 'kind' => 'service', 'text' => 'Ana, perdona la demora. Tu mensaje no se ha perdido: una persona del equipo te va a responder por aquí.'])
        // El aviso abre ese chat, no la ficha de la persona.
        ->and($this->sent->dispatched[1]->context['aviso']['url'])->toEndWith('/w/'.$this->ws->publicId().'/bandeja/'.$chat->publicId())
        ->and($this->sent->dispatched[1]->context['aviso']['detalle'])->toBe('WhatsApp · desde el 18 de noviembre a las 10:00 a. m.');
});

it('el aviso al equipo de cualquiera que espera dice de qué habla y abre donde se atiende', function (string $moment, int $value, string $unit, string $detail, string $opens) {
    $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    $this->waitingFlow($this->watchOf($moment, $value, $unit), [['id' => 'team', 'type' => 'notify_team', 'config' => ['channel' => 'email', 'to_owners' => true, 'message' => 'Mira esto.', 'template_key' => 'team_alert']]], onlyNew: false);
    $this->later(1);

    $notice = $this->sent->dispatched[0]->context['aviso'];
    expect($notice['resumen'])->toBe('Mira esto.')->and($notice['detalle'])->toBe($detail)->and(Str::after($notice['url'], $this->ws->publicId().'/'))->toStartWith($opens);
})->with([
    ['chat_unanswered', 30, 'minutes', 'WhatsApp · desde el 18 de noviembre a las 9:00 a. m.', 'bandeja/cnv_'],
    ['customer_silent', 2, 'hours', 'WhatsApp · desde el 18 de noviembre a las 7:00 a. m.', 'bandeja/cnv_'],
    ['chat_pending', 2, 'hours', 'WhatsApp · desde el 18 de noviembre a las 7:00 a. m.', 'bandeja/cnv_'],
    ['appointment_unconfirmed', 1, 'days', 'Valoración · el 19 de noviembre a las 6:00 a. m.', 'agenda?cita=ap_'],
    ['lead_in_stage', 3, 'days', 'Nuevo · desde el 13 de noviembre a las 10:00 a. m.', 'leads?lead=ld_'],
    ['payment_link_unpaid', 1, 'days', '$ 150.000 · desde el 15 de noviembre a las 10:00 a. m.', 'contactos/ct_'],
    ['quote_unanswered', 2, 'days', '$ 900.000 · desde el 15 de noviembre a las 10:00 a. m.', 'leads?tab=cotizaciones&cotizacion=sqt_'],
    ['case_due_soon', 2, 'days', 'Caso 1000 · el 19 de noviembre', 'casos?caso=case_'],
    ['order_not_shipped', 2, 'days', 'Pedido 1001 · $ 90.000 · desde el 15 de noviembre a las 10:00 a. m.', 'contactos/ct_'],
    ['subscription_renews', 5, 'days', '$ 89.000 · el 21 de noviembre', 'contactos/ct_'],
]);

it('la biblioteca dice qué le falta a cada una, con su enlace, y deja de decirlo cuando ya está', function () {
    $needs = fn (): array => collect($this->actingAs($this->owner)->getJson($this->api('/library'))->assertOk()->json('data'))->whereIn('key', WAITING_LIBRARY)->mapWithKeys(
        fn (array $f): array => [$f['key'] => array_map(fn (array $n): string => ($n['ready'] ? 'sí: ' : 'no: ').$n['path'], $f['needs'])])->all();

    expect($needs())->toBe([
        'payment_link_unpaid' => ['no: conexiones?tarjeta=cobros'], 'appointment_unconfirmed' => ['no: agenda?pestana=servicios'], 'order_not_shipped' => ['no: conexiones?tarjeta=web'],
        'subscription_renews' => ['no: conexiones?tarjeta=web'], 'chat_unanswered' => ['sí: conexiones?tarjeta=whatsapp', 'no: equipo', 'no: ajustes#horario'],
    ]);

    $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'name' => 'Tienda', 'mode' => 'production', 'currency' => 'COP', 'status' => 'active', 'config' => ['access_token' => 'APP_USR-prueba']]);
    $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], '08:00-18:00')])])->save();

    expect(implode(' ', array_merge(...array_values($needs()))))->not->toContain('no: ');
    // Las demás no cambian: lo suyo ya lo decían.
    $rest = collect($this->getJson($this->api('/library'))->json('data'))->whereNotIn('key', WAITING_LIBRARY);
    expect($rest->pluck('needs')->flatten()->all())->toBe([]);
});

it('la vista previa trae el mensaje del chat, que no es una plantilla', function () {
    $preview = $this->actingAs($this->owner)->getJson($this->api('/library/chat_unanswered'))->assertOk()->json();

    expect($preview['messages'])->toHaveCount(1)
        ->and($preview['messages'][0])->toMatchArray(['channel' => 'chat', 'template_key' => '', 'in_library' => true, 'buttons' => []])
        ->and($preview['messages'][0]['text'])->toContain('perdona la demora')->not->toContain('{{');
    $row = collect($this->getJson($this->api('/library'))->json('data'))->firstWhere('key', 'chat_unanswered');
    expect($row)->toMatchArray(['goal' => 'attention', 'audience' => 'both', 'messages' => 1, 'channels' => ['chat']]);
});

it('una lista que ya no tiene por qué escribir sigue sirviendo sin canales', function () {
    $this->inside(fn () => ChannelAccount::query()->update(['status' => 'disconnected']));
    $flow = $this->inside(fn () => LibraryAdapter::forWorkspace(FlowLibrary::find('order_not_shipped'), $this->ws->id));

    expect(array_column($flow['graph']['nodes'], 'type'))->toContain('notify_team');
});

it('la que espera a Meta y se activa sola nunca mete a los que ya estaban así, aunque alguien lo pidiera', function (?bool $onlyNew) {
    $flow = $this->inside(function () use ($onlyNew): Flow {
        WaitingThings::in($this->ws, $this->site);
        wlbTemplates($this, 'payment_link_unpaid');
        DB::table('wa_templates')->update(['status' => 'PENDING']);
        $flow = app(CreateFlowFromLibrary::class)->handle('payment_link_unpaid', false)['flow'];
        expect(app(PublishAndActivate::class)->handle($flow, null, $onlyNew))->toBeFalse();

        return $flow->refresh();
    });
    expect($flow->status)->toBe(Flow::DRAFT)->and($flow->waiting_since)->not->toBeNull();
    $this->later(120);
    DB::table('wa_templates')->update(['status' => 'APPROVED']);

    expect($this->inside(fn () => app(ActivateWaitingFlows::class)->handle($this->ws)))->toBe(1);
    $this->later(1);

    expect($this->inside(fn () => $flow->refresh()->status))->toBe(Flow::ACTIVE)->and($this->runs())->toBe([]);
})->with(['pidió incluirlos' => [false], 'solo los nuevos' => [true], 'no dijo nada' => [null]]);
