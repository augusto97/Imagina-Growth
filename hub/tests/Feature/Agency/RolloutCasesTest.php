<?php

use App\Domain\Agency\Jobs\RolloutClientJob;
use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Rollout\RolloutEngine;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Agency\RolloutEdits;
use Tests\Feature\Agency\RolloutPieces;
use Tests\Feature\Agency\RolloutWorld;

/*
 * Los casos difíciles de llevar una mejora (0.94.0, docs/diseno/para-la-agencia.md §2): el agente que ya atiende y tiene cambios a medias, la
 * automatización con gente a la mitad, Meta que rechaza, dos mejoras seguidas, un cliente que se va y un proceso que muere.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.links_url' => 'https://go.test']);
    $this->sent = 0;
    Http::fake(['graph.test/*/message_templates*' => function () {
        return Http::response(['id' => 'meta-'.(++$this->sent), 'status' => 'PENDING', 'category' => 'UTILITY']);
    }, 'graph.test/*' => Http::response(['success' => true])]);
});

/** Lo que hoy contesta el agente de un cliente (lo publicado) y lo que tiene a medias. */
function agrRollAgent(Workspace $ws): array
{
    return RolloutPieces::in($ws, fn (): array => ['live' => AgentConfig::snapshot($ws->id), 'draft' => AgentConfig::draftSnapshot($ws->id), 'changes' => count(AgentConfig::changes($ws->id)),
        'knows' => KnowledgeSource::query()->where('workspace_id', $ws->id)->orderBy('question')->pluck('body', 'question')->all(), 'enabled' => (bool) AgentSettings::query()->where('workspace_id', $ws->id)->value('enabled')]);
}

/** Una persona entra a la automatización de un cliente. */
function agrRollEnter(Workspace $ws, string $flowId): FlowRun
{
    return RolloutPieces::in($ws, function () use ($ws, $flowId): FlowRun {
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO', 'lifecycle_stage' => 'customer', 'orders_count' => 1]);
        app(EnrollContacts::class)->handle(Flow::findByPublicId($flowId), [$contact->id]);

        return FlowRun::query()->where('contact_id', $contact->id)->sole();
    });
}

it('el agente que ya atiende sigue atendiendo: lo nuevo llega a su borrador, encima de lo que su equipo tenía a medias, y se devuelve igual', function () {
    $r = RolloutWorld::make($this, ['limpio', 'medias']);
    RolloutPieces::agent($r->w->a, $r->w->owner);
    $template = $r->save('agent', 'agent');
    $r->give($template, ['limpio', 'medias']);
    foreach (['limpio', 'medias'] as $key) {
        $r->turnOn($key, 'agent', 'agent');
        RolloutPieces::in($r->c[$key], fn () => AgentSettings::query()->where('workspace_id', $r->c[$key]->id)->update(['enabled' => true]));
    }
    // Su equipo cambia la persona del agente y no lo publica.
    RolloutPieces::in($r->c['medias'], function () use ($r): void {
        $studio = AgentConfig::draftSnapshot($r->c['medias']->id);
        $studio['settings']['persona_name'] = 'Marta';
        app(AgentConfig::class)->importDraft($r->c['medias'], $studio, $r->w->owner->id);
    });
    $was = ['limpio' => agrRollAgent($r->c['limpio']), 'medias' => agrRollAgent($r->c['medias'])];
    expect($was['medias']['changes'])->toBe(1)->and($was['limpio']['changes'])->toBe(0);

    RolloutEdits::setOne('agent', $r->w->a, 'agent', $r->w->owner, 'Pide la ciudad y el barrio.');
    RolloutPieces::faq($r->w->a, '¿Dan garantía?', 'Sí, de un año.');
    expect($r->improve($template))->toBe(2)->and($r->states($template))->toBe(['limpio' => 'update', 'medias' => 'changed']);
    expect($r->sheet($template)['changes'][0]['summary'])->toContain('Cambia la sección «Envíos» de las instrucciones', 'Se agrega 1 pregunta frecuente');

    // Sin publicar: nadie se queda sin instrucciones ni contesta con algo que nadie revisó.
    $rollout = $r->take($template, ['limpio' => 'update', 'medias' => 'merge']);
    $r->clean();
    foreach (['limpio', 'medias'] as $key) {
        $now = agrRollAgent($r->c[$key]);
        expect($now['live'])->toEqual($was[$key]['live'])->and($now['knows'])->toBe($was[$key]['knows'])->and($now['enabled'])->toBeTrue()
            ->and(collect($now['draft']['settings']['instruction_sections'])->firstWhere('key', 'envios')['body'])->toBe('Pide la ciudad y el barrio.')
            ->and($r->piece($rollout['id'], $key)['status'])->toBe('draft')
            ->and($r->piece($rollout['id'], $key)['notes'])->toContain(__('agency_rollout.notes.knowledge_waits'));
    }
    expect(agrRollAgent($r->c['medias'])['draft']['settings']['persona_name'])->toBe('Marta')
        ->and($r->piece($rollout['id'], 'limpio')['can_publish'])->toBeTrue()->and($r->piece($rollout['id'], 'medias')['can_publish'])->toBeFalse();

    // «Publicarla en los que están igual»: solo en el que nadie había tocado; lo que esperaba entra con ella.
    $r->act($rollout['id'], 'publish')->assertStatus(202);
    $r->clean();
    $now = agrRollAgent($r->c['limpio']);
    expect(collect($now['live']['settings']['instruction_sections'])->firstWhere('key', 'envios')['body'])->toBe('Pide la ciudad y el barrio.')->and($now['changes'])->toBe(0)
        ->and($now['knows'])->toHaveKey('¿Dan garantía?', 'Sí, de un año.')->and($now['enabled'])->toBeTrue()
        ->and($r->piece($rollout['id'], 'limpio')['status'])->toBe('live')->and($r->piece($rollout['id'], 'medias')['status'])->toBe('draft')
        ->and($r->act($rollout['id'], 'publish', ['medias'])->json('rollout.clients.1.pieces.0.error'))->toBe(__('agency_rollout.notes.own_draft'));

    // Deshacer: lo publicado de antes, y su borrador a medias tal como lo tenían.
    $r->act($rollout['id'], 'undo')->assertStatus(202);
    $now = ['limpio' => agrRollAgent($r->c['limpio']), 'medias' => agrRollAgent($r->c['medias'])];
    expect($now['limpio']['live']['settings'])->toEqual($was['limpio']['live']['settings'])->and($now['limpio']['knows'])->toBe($was['limpio']['knows'])->and($now['limpio']['enabled'])->toBeTrue()
        ->and($now['medias']['draft'])->toEqual($was['medias']['draft'])->and($now['medias']['live'])->toEqual($was['medias']['live'])->and($now['medias']['changes'])->toBe(1)
        ->and($r->states($template))->toBe(['limpio' => 'update', 'medias' => 'changed']);
});

it('quien va a la mitad de una automatización termina la que empezó, y deshacerla dice los mensajes que ya salieron', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner, publish: true);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno']);
    $r->turnOn('uno', 'flow', $p['uno']);
    $ws = $r->c['uno'];
    $fake = FakeMessageDispatcher::install();
    $before = agrRollEnter($ws, $p['uno']);
    expect($before->status)->toBe('waiting')->and($fake->dispatched)->toHaveCount(1);

    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora de la agencia');
    $r->improve($template);
    $rollout = $r->take($template, ['uno' => 'update'], publish: true);
    $r->clean();
    expect($r->piece($rollout['id'], 'uno')['status'])->toBe('live');
    $after = agrRollEnter($ws, $p['uno']);
    $this->travel(50)->hours();
    $this->artisan('igr:flows:tick')->assertSuccessful();
    $subject = fn (FlowRun $run): ?string => RolloutPieces::in($ws, fn () => Template::query()->find(collect($fake->to($run->contact_id))->last()->templateId)?->subject);
    expect($fake->to($before->contact_id))->toHaveCount(2)->and($subject($before))->toBe('Cómo aprovecharlo')->and($subject($after))->toBe('La mejora de la agencia');

    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $after->contact_id, 'channel' => 'email', 'kind' => 'marketing', 'source_type' => 'flow', 'flow_id' => $after->flow_id,
        'idempotency_key' => 'run:'.$after->id.':tips:1', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);
    $r->act($rollout['id'], 'undo')->assertStatus(202);
    $r->clean();
    expect($r->piece($rollout['id'], 'uno'))->toMatchArray(['status' => 'undone', 'notes' => ['Ya salió 1 mensaje con la nueva: ese no se recoge.']])
        ->and(RolloutEdits::one('flow', $ws, $p['uno']))->toBe('Cómo aprovecharlo');
});

it('un mensaje de WhatsApp espera a Meta sin dejar de salir el de antes: si lo aprueban se publica solo y si lo rechazan se dice', function () {
    $r = RolloutWorld::make($this, ['aprueba', 'rechaza']);
    $message = RolloutPieces::whatsapp($r->w->a, 'Tu cita', 'Hola {{ contacto.nombre }}, te esperamos mañana.', 'APPROVED');
    $flow = RolloutPieces::in($r->w->a, fn (): Flow => app(SaveFlow::class)->handle(null, ['name' => 'Recordatorio de cita', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
        'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => $message->publicId()]]], 'edges' => [['from' => 'trigger', 'to' => 'w1']]]], $r->w->owner->id)['flow']);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['aprueba', 'rechaza']);
    $theirs = fn (string $key): Template => RolloutPieces::in($r->c[$key], fn () => RolloutEdits::step(Flow::findByPublicId($p[$key]), 'w1'));
    foreach (['aprueba', 'rechaza'] as $key) {
        RolloutPieces::in($r->c[$key], fn () => app(SubmitWhatsAppTemplate::class)->handle($r->c[$key], $theirs($key)));
        RolloutPieces::meta($r->c[$key], $theirs($key), 'APPROVED');
        $r->turnOn($key, 'flow', $p[$key]);
    }
    $live = fn (string $key): ?string => RolloutPieces::in($r->c[$key], function () use ($p, $key): ?string {
        $graph = Flow::findByPublicId($p[$key])->currentVersion()->graph;

        return Template::findByPublicId(collect($graph['nodes'])->firstWhere('id', 'w1')['config']['template_id'])?->body_text;
    });

    RolloutPieces::in($r->w->a, fn () => RolloutEdits::step(Flow::findByPublicId($flow->publicId()), 'w1')->update(['body_text' => 'Hola {{ contacto.nombre }}, te esperamos mañana. Llega diez minutos antes.']));
    $r->improve($template);
    $calls = $this->sent;
    $rollout = $r->take($template, ['aprueba' => 'update', 'rechaza' => 'update'], publish: true);
    $r->clean();
    expect($this->sent)->toBe($calls + 2)->and($r->states($template))->toBe(['aprueba' => 'waiting', 'rechaza' => 'waiting']);
    foreach (['aprueba', 'rechaza'] as $key) {
        expect($r->piece($rollout['id'], $key)['status'])->toBe('waiting')->and($live($key))->toBe('Hola {{ contacto.nombre }}, te esperamos mañana.');
    }
    // Volver a preguntar mientras Meta revisa no lo manda otra vez.
    $r->act($rollout['id'], 'publish', ['aprueba']);
    expect($this->sent)->toBe($calls + 2);

    $draft = fn (string $key): Template => RolloutPieces::in($r->c[$key], fn () => RolloutEdits::step(Flow::findByPublicId($p[$key]), 'w1'));
    RolloutPieces::meta($r->c['aprueba'], $draft('aprueba'), 'APPROVED');
    RolloutPieces::meta($r->c['rechaza'], $draft('rechaza'), 'REJECTED');
    expect($r->piece($rollout['id'], 'aprueba')['status'])->toBe('live')->and($live('aprueba'))->toContain('diez minutos antes')
        ->and($r->piece($rollout['id'], 'rechaza')['status'])->toBe('draft')->and($r->piece($rollout['id'], 'rechaza')['error'])->not->toBeNull()->and($live('rechaza'))->toBe('Hola {{ contacto.nombre }}, te esperamos mañana.');
});

it('un mensaje de WhatsApp suelto se manda a Meta al publicarlo, y al mejorarlo sigue saliendo el de antes hasta que lo aprueben', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $message = RolloutPieces::whatsapp($r->w->a, 'Tu cita', 'Hola {{ contacto.nombre }}, te esperamos mañana.', 'APPROVED');
    $template = $r->save('template', $message->publicId());
    $calls = $this->sent;
    $first = $r->take($template, ['uno' => 'add']);
    $r->clean();
    $id = $r->piece($first['id'], 'uno')['piece'];
    $theirs = fn (): Template => RolloutPieces::in($r->c['uno'], fn () => Template::findByPublicId($id));
    // Llega sin mandarlo a nadie: publicarlo es lo que lo manda a revisión.
    expect($r->piece($first['id'], 'uno')['status'])->toBe('draft')->and($this->sent)->toBe($calls);
    $r->act($first['id'], 'publish', ['uno'])->assertStatus(202);
    $r->clean();
    expect($r->piece($first['id'], 'uno')['status'])->toBe('waiting')->and($this->sent)->toBe($calls + 1);
    RolloutPieces::meta($r->c['uno'], $theirs(), 'APPROVED');
    expect($r->piece($first['id'], 'uno')['status'])->toBe('live');

    RolloutPieces::in($r->w->a, fn () => $message->update(['body_text' => 'Hola {{ contacto.nombre }}, te esperamos mañana. Llega diez minutos antes.']));
    $r->improve($template);
    $was = $theirs()->wa_template_id;
    $second = $r->take($template, ['uno' => 'update'], publish: true);
    $r->clean();
    expect($r->piece($second['id'], 'uno')['status'])->toBe('waiting')->and($this->sent)->toBe($calls + 2)->and($theirs()->wa_template_id)->toBe($was);
    RolloutPieces::meta($r->c['uno'], $theirs(), 'APPROVED');
    expect($r->piece($second['id'], 'uno')['status'])->toBe('live')->and($theirs()->wa_template_id)->not->toBe($was);

    // Otra mejora mientras Meta revisa la anterior: no se da por publicada con el texto de antes, y se manda cuando responda.
    $improve = function (string $when) use ($r, $message, $template): array {
        RolloutPieces::in($r->w->a, fn () => $message->update(['body_text' => "Hola {{ contacto.nombre }}, te esperamos mañana. Llega {$when} antes."]));
        $r->improve($template);

        return $r->take($template, ['uno' => 'update'], publish: true);
    };
    $third = $improve('quince minutos');
    $fourth = $improve('media hora');
    expect($r->piece($third['id'], 'uno'))->toMatchArray(['status' => 'skipped', 'notes' => [__('agency_rollout.notes.replaced')]])
        ->and($r->piece($fourth['id'], 'uno'))->toMatchArray(['status' => 'draft', 'error' => 'Meta todavía está revisando la versión anterior: espera su respuesta para cambiarla.']);
    RolloutPieces::meta($r->c['uno'], $theirs(), 'APPROVED');
    $r->act($fourth['id'], 'publish', ['uno'])->assertStatus(202);
    $r->clean();
    expect($r->piece($fourth['id'], 'uno')['status'])->toBe('waiting');
    RolloutPieces::meta($r->c['uno'], $theirs(), 'APPROVED');
    expect($r->piece($fourth['id'], 'uno')['status'])->toBe('live');
});

it('lo que se está usando no queda a medias: si lo nuevo trae algo que ese negocio no tiene, sigue como estaba y se dice qué falta', function () {
    $r = RolloutWorld::make($this, ['uno']);
    [$a, $uno] = [$r->w->a, $r->c['uno']];
    $mail = RolloutPieces::mail($a, 'Aviso', 'Tenemos noticias', '<p>Mira lo nuevo de la semana.</p>');
    $popup = RolloutPieces::widget($a);
    $saved = ['template' => $r->save('template', $mail->publicId()), 'widget' => $r->save('widget', $popup->publicId())];
    $their = array_map(fn (string $template): string => $r->give($template, ['uno'])['uno'], $saved);
    // Su equipo ya los usa: una automatización envía el mensaje y el popup está en su sitio.
    RolloutPieces::in($uno, function () use ($r, $their): void {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Novedades', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'm1', 'type' => 'send_email', 'config' => ['template_id' => $their['template']]]], 'edges' => [['from' => 'trigger', 'to' => 'm1']]]], $r->w->owner->id)['flow'];
        app(PublishFlow::class)->handle($flow, $r->w->owner->id);
        OnsiteWidget::findByPublicId($their['widget'])->forceFill(['status' => 'active'])->save();
    });
    $now = fn (): array => RolloutPieces::in($uno, fn (): array => ['mail' => Template::findByPublicId($their['template'])->only(['subject', 'body_html', 'status']), 'popup' => OnsiteWidget::findByPublicId($their['widget'])->only(['content', 'status'])]);
    $was = $now();

    RolloutPieces::in($a, function () use ($mail, $popup): void {
        $mail->update(['subject' => 'Lo nuevo de la semana', 'body_html' => '<p>Mira lo nuevo de la semana en https://forms.gle/abc123</p>']);
        $popup->update(['content' => ['body' => 'Cuéntanos qué buscas en https://forms.gle/abc123'] + $popup->content]);
    });
    foreach ($saved as $kind => $template) {
        $r->improve($template);
        // Se ve antes de llevarla: en este cliente no se puede, y por qué.
        expect($r->detail($template, 'uno')['merge'])->toMatchArray(['ok' => false, 'why' => __('agency_rollout.errors.held_missing', ['what' => '1 enlace'])], $kind);
        $rollout = $r->take($template, ['uno' => 'update'], publish: true);
        expect($r->piece($rollout['id'], 'uno'))->toMatchArray(['status' => 'draft', 'error' => __('agency_rollout.errors.held_missing', ['what' => '1 enlace'])], $kind)
            ->and($now())->toBe($was, $kind);
        // Y quitarla de lo que espera no toca nada.
        $r->act($rollout['id'], 'undo')->assertStatus(202);
        expect($r->piece($rollout['id'], 'uno')['status'])->toBe('undone')->and($now())->toBe($was, $kind);
    }

    // Su equipo pone el enlace suyo desde su cuenta, y publicarla otra vez suma lo demás.
    $rollout = $r->take($saved['template'], ['uno' => 'update'], publish: true);
    RolloutPieces::in($uno, fn () => Template::findByPublicId($their['template'])->update(['body_html' => '<p>Mira lo nuevo de la semana en https://forms.gle/zapatos</p>']));
    $r->act($rollout['id'], 'publish', ['uno'])->assertStatus(202);
    $r->clean();
    expect($r->piece($rollout['id'], 'uno'))->toMatchArray(['status' => 'live', 'notes' => [__('agency_rollout.notes.became_merge')]])
        ->and($now()['mail'])->toBe(['subject' => 'Lo nuevo de la semana', 'body_html' => '<p>Mira lo nuevo de la semana en https://forms.gle/zapatos</p>', 'status' => 'ready']);
});

it('un WhatsApp al que le falta algo de ese negocio no se manda a Meta, y al completarlo en su cuenta deja de estar por publicar', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $messages = [RolloutPieces::whatsapp($r->w->a, 'Bienvenida', 'Hola {{ contacto.nombre }}, gracias por escribirnos.'), RolloutPieces::whatsapp($r->w->a, 'Encuesta', 'Hola {{ contacto.nombre }}, cuéntanos cómo te fue.')];
    $flow = RolloutPieces::in($r->w->a, fn (): Flow => app(SaveFlow::class)->handle(null, ['name' => 'Después de la compra', 'trigger' => ['type' => 'event', 'event' => 'order.paid'], 'reentry_policy' => ['mode' => 'always'],
        'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w1', 'type' => 'send_whatsapp', 'config' => ['template_id' => $messages[0]->publicId()]], ['id' => 'w2', 'type' => 'send_whatsapp', 'config' => ['template_id' => $messages[1]->publicId()]]],
            'edges' => [['from' => 'trigger', 'to' => 'w1'], ['from' => 'w1', 'to' => 'w2']]]], $r->w->owner->id)['flow']);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno']);
    foreach (['w1', 'w2'] as $step) {
        $theirs = RolloutPieces::in($r->c['uno'], fn (): Template => RolloutEdits::step(Flow::findByPublicId($p['uno']), $step));
        RolloutPieces::in($r->c['uno'], fn () => app(SubmitWhatsAppTemplate::class)->handle($r->c['uno'], $theirs));
        RolloutPieces::meta($r->c['uno'], $theirs, 'APPROVED');
    }
    $r->turnOn('uno', 'flow', $p['uno']);
    RolloutPieces::in($r->w->a, fn () => $messages[1]->update(['body_text' => 'Hola {{ contacto.nombre }}, cuéntanos cómo te fue en https://forms.gle/abc123 y gana un regalo.']));
    $r->improve($template);
    $calls = $this->sent;
    $rollout = $r->take($template, ['uno' => 'update']);
    $r->clean();
    $r->act($rollout['id'], 'publish', ['uno'])->assertStatus(202);
    $row = $r->piece($rollout['id'], 'uno');
    expect($this->sent)->toBe($calls)->and($row['status'])->toBe('draft')->and($row['error'])->toBe('«Encuesta · actualizado»: Falta completar 1 enlace: busca «[enlace]» y escribe lo de tu negocio.')
        ->and($row['notes'])->toContain(__('agency_rollout.notes.missing', ['what' => '1 enlace']));
    // Tampoco desde el editor del mensaje.
    $theirs = RolloutPieces::in($r->c['uno'], fn (): Template => RolloutEdits::step(Flow::findByPublicId($p['uno']), 'w2'));
    expect(fn () => RolloutPieces::in($r->c['uno'], fn () => app(SubmitWhatsAppTemplate::class)->handle($r->c['uno'], $theirs)))->toThrow(ValidationException::class, 'Falta completar 1 enlace')
        ->and($this->sent)->toBe($calls);

    // Suelto, un mensaje incompleto queda por publicar hasta que su equipo lo complete.
    $loose = RolloutPieces::mail($r->w->a, 'Aviso', 'Tenemos noticias', '<p>Míralas en https://forms.gle/abc123</p>');
    $sent = $r->take($r->save('template', $loose->publicId()), ['uno' => 'add']);
    $row = $r->piece($sent['id'], 'uno');
    expect($row['status'])->toBe('draft')->and($row['notes'])->toHaveCount(1)->and($row['notes'][0])->toStartWith('Falta completar 1 enlace');
    RolloutPieces::in($r->c['uno'], fn () => Template::findByPublicId($row['piece'])->update(['body_html' => '<p>Míralas en https://forms.gle/zapatos</p>', 'status' => 'ready']));
    expect($r->piece($sent['id'], 'uno'))->toMatchArray(['status' => 'live', 'notes' => [__('agency_rollout.notes.published_there')], 'error' => null]);
});

it('dos mejoras seguidas: si la primera no se publicó, deshacer vuelve a lo de antes de las dos; si se publicó, a la primera', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner, publish: true);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    $r->turnOn('uno', 'flow', $p['uno']);
    $r->turnOn('dos', 'flow', $p['dos']);
    $live = fn (string $key): ?string => RolloutPieces::in($r->c[$key], fn () => Template::findByPublicId(collect(Flow::findByPublicId($p[$key])->currentVersion()->graph['nodes'])->firstWhere('id', 'tips')['config']['template_id'])?->subject);

    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'Primera');
    $r->improve($template);
    $first = $r->take($template, ['uno' => 'update', 'dos' => 'update']);
    $r->act($first['id'], 'publish', ['dos']);

    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'Segunda');
    $r->improve($template);
    $second = $r->take($template, ['uno' => 'update', 'dos' => 'update'], publish: true);
    $r->clean();
    expect($live('uno'))->toBe('Segunda')->and($live('dos'))->toBe('Segunda')
        ->and($r->piece($first['id'], 'uno'))->toMatchArray(['status' => 'skipped', 'notes' => [__('agency_rollout.notes.replaced')], 'can_undo' => false])
        ->and($r->piece($second['id'], 'uno')['notes'])->toContain(__('agency_rollout.notes.with_earlier'));
    // La primera ya no se deshace sola: primero la última.
    expect($r->act($first['id'], 'undo', ['dos'])->json('rollout.clients.0.pieces.0.error'))->toBe(__('agency_rollout.errors.newer_first'));

    $r->act($second['id'], 'undo')->assertStatus(202);
    expect($live('uno'))->toBe('Cómo aprovecharlo')->and($live('dos'))->toBe('Primera')
        ->and($r->states($template))->toBe(['uno' => 'update', 'dos' => 'update'])->and($r->table($template)['uno']['units'][0]['version'])->toBe(1)->and($r->table($template)['dos']['units'][0]['version'])->toBe(2)
        // El mensaje de la que nunca se publicó no queda suelto en su cuenta.
        ->and(Template::query()->withoutGlobalScopes()->where('workspace_id', $r->c['uno']->id)->where('status', '!=', 'archived')->where('subject', 'Primera')->count())->toBe(0);
    // Ahora sí la primera.
    $r->act($first['id'], 'undo', ['dos'])->assertStatus(202);
    expect($live('dos'))->toBe('Cómo aprovecharlo');
});

it('si su equipo la cambia o la prende después, deshacer pregunta; a la semana ya no se puede', function () {
    $r = RolloutWorld::make($this, ['cambia', 'prende', 'tarde']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['cambia']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    $rollout = $r->take($template, ['cambia' => 'update', 'prende' => 'add', 'tarde' => 'add']);
    $r->clean();
    $added = $r->piece($rollout['id'], 'prende')['piece'];
    $r->turnOn('prende', 'flow', $added);
    RolloutEdits::setOne('flow', $r->c['cambia'], $p['cambia'], $r->w->owner, 'Otra vez su equipo');

    $r->act($rollout['id'], 'undo', ['cambia', 'prende'])->assertStatus(202);
    expect($r->piece($rollout['id'], 'cambia'))->toMatchArray(['status' => 'live', 'ask' => 'changed_since', 'ask_text' => __('agency_rollout.errors.changed_since')])
        ->and($r->piece($rollout['id'], 'prende'))->toMatchArray(['ask' => 'turned_on'])
        ->and(RolloutEdits::one('flow', $r->c['cambia'], $p['cambia']))->toBe('Otra vez su equipo');
    $r->act($rollout['id'], 'undo', ['cambia', 'prende'], force: true)->assertStatus(202);
    $r->clean();
    expect(RolloutEdits::one('flow', $r->c['cambia'], $p['cambia']))->toBe('Cómo aprovecharlo')
        ->and(RolloutPieces::in($r->c['prende'], fn () => Flow::findByPublicId($added)?->status))->toBe(Flow::ARCHIVED);

    $this->travel(8)->days();
    $r->act($rollout['id'], 'undo', ['tarde'])->assertStatus(422)->assertJsonPath('errors.piece.0', 'Ya pasaron los 7 días para deshacerla.');
    expect($r->piece($rollout['id'], 'tarde')['can_undo'])->toBeFalse();
    $this->artisan('igr:agency:rollouts')->assertSuccessful();
    expect(DB::table('agency_rollout_clients')->whereNotNull('before')->count())->toBe(0);
});

it('un cliente que se va de la agencia a mitad de camino no recibe nada y deja de aparecer, con sus piezas en su cuenta', function () {
    $r = RolloutWorld::make($this, ['queda', 'llego', 'va']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['queda', 'llego', 'va']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    Queue::fake();
    $rollout = $r->take($template, ['queda' => 'update', 'llego' => 'update', 'va' => 'update']);
    Queue::assertPushed(RolloutClientJob::class, 3);
    expect($rollout['busy'])->toBeTrue()->and($r->states($template))->toBe(['queda' => 'running', 'llego' => 'running', 'va' => 'running']);
    $id = AgencyRollout::findByPublicId($rollout['id'])->id;
    app(RolloutEngine::class)->work($id, $r->c['llego']->id);
    foreach (['llego', 'va'] as $key) {
        $r->c[$key]->forceFill(['account_id' => $r->w->foreign->id])->save();
    }
    foreach (['queda', 'va'] as $key) {
        app(RolloutEngine::class)->work($id, $r->c[$key]->id);
    }
    expect(RolloutEdits::one('flow', $r->c['queda'], $p['queda']))->toBe('La mejora')->and(RolloutEdits::one('flow', $r->c['va'], $p['va']))->toBe('Cómo aprovecharlo')
        ->and(Row::query()->where('workspace_id', $r->c['va']->id)->sole())->status->toBe('skipped')->error->toBe('Ya no es cliente de tu agencia.')
        ->and($r->states($template))->toBe(['queda' => 'current']);
    $show = $this->getJson($r->url("rollouts/{$rollout['id']}"))->assertOk();
    expect($show->json('rollout.clients'))->toHaveCount(1)->and($show->json('rollout.counts.total'))->toBe(1)->and($show->getContent())->not->toContain('Zapatos Va')->not->toContain('Zapatos Llego');
    // Tampoco se le deshace: ya es de otra agencia, y se quedó con lo que tenía.
    $r->act($rollout['id'], 'undo', ['llego'])->assertNotFound();
    $r->act($rollout['id'], 'undo')->assertStatus(202);
    app(RolloutEngine::class)->work($id, $r->c['llego']->id);
    expect(RolloutEdits::one('flow', $r->c['llego'], $p['llego']))->toBe('La mejora');
});

it('si el proceso muere a la mitad se retoma sin aplicarla dos veces, y a la tercera se dice que se interrumpió', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    Queue::fake();
    $rollout = $r->take($template, ['uno' => 'update', 'dos' => 'update']);
    $id = AgencyRollout::findByPublicId($rollout['id'])->id;
    $this->artisan('igr:agency:rollouts');
    Queue::assertPushed(RolloutClientJob::class, 2); // apenas empezó: todavía no se retoma
    $this->travel(6)->minutes();
    $this->artisan('igr:agency:rollouts')->assertSuccessful();
    Queue::assertPushed(RolloutClientJob::class, 4);
    // Dos procesos con el mismo cliente: el segundo no hace nada, ni crea otro mensaje.
    app(RolloutEngine::class)->work($id, $r->c['uno']->id);
    $messages = Template::query()->withoutGlobalScopes()->where('workspace_id', $r->c['uno']->id)->count();
    app(RolloutEngine::class)->work($id, $r->c['uno']->id);
    expect(RolloutEdits::one('flow', $r->c['uno'], $p['uno']))->toBe('La mejora')->and(Template::query()->withoutGlobalScopes()->where('workspace_id', $r->c['uno']->id)->count())->toBe($messages)
        ->and($r->piece($rollout['id'], 'uno')['status'])->toBe('live');

    // Si muere siempre en el mismo, no se queda dando vueltas: se dice y se ofrece intentar otra vez solo ahí.
    Row::query()->where('workspace_id', $r->c['dos']->id)->update(['attempts' => 3, 'updated_at' => now()->subMinutes(10)]);
    $this->artisan('igr:agency:rollouts')->assertSuccessful();
    expect($r->piece($rollout['id'], 'dos'))->toMatchArray(['status' => 'failed', 'doing' => null, 'error' => __('agency_rollout.errors.interrupted')]);
    $r->act($rollout['id'], 'retry')->assertStatus(202)->assertJsonPath('queued', 1);
    app(RolloutEngine::class)->work($id, $r->c['dos']->id);
    expect($r->piece($rollout['id'], 'dos'))->toMatchArray(['status' => 'live', 'error' => null])->and(RolloutEdits::one('flow', $r->c['dos'], $p['dos']))->toBe('La mejora');
});

it('dos personas llevándola a la vez no la aplican dos veces', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $r->give($template, ['uno', 'dos']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    Queue::fake();
    $first = $r->take($template, ['uno' => 'update']);
    $this->actingAs($r->w->owner);
    // La otra persona pide los mismos: solo entra el que faltaba, y si no falta ninguno ve el envío que ya va.
    $second = $r->take($template, ['uno' => 'update', 'dos' => 'update']);
    expect($second['id'])->not->toBe($first['id'])->and($second['counts']['total'])->toBe(1)->and($r->take($template, ['uno' => 'update'])['id'])->toBe($first['id'])
        ->and(Row::query()->count())->toBe(2)->and(AgencyRollout::query()->count())->toBe(2);
});

it('la plantilla o el cliente se pueden borrar en medio y nada se rompe', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    $done = $r->take($template, ['uno' => 'update']);
    Queue::fake();
    $rollout = $r->take($template, ['dos' => 'update']);
    $this->deleteJson($r->url("templates/{$template}"))->assertSuccessful();
    app(RolloutEngine::class)->work(AgencyRollout::findByPublicId($rollout['id'])->id, $r->c['dos']->id);
    expect($r->piece($rollout['id'], 'dos'))->toMatchArray(['status' => 'failed', 'error' => __('agency_rollout.errors.template_gone')])
        ->and(RolloutEdits::one('flow', $r->c['dos'], $p['dos']))->toBe('Cómo aprovecharlo')->and(AgencyInstall::query()->count())->toBe(0);
    // Lo que ya se llevó todavía se puede deshacer.
    $r->act($done['id'], 'undo')->assertStatus(202);
    app(RolloutEngine::class)->work(AgencyRollout::findByPublicId($done['id'])->id, $r->c['uno']->id);
    expect(RolloutEdits::one('flow', $r->c['uno'], $p['uno']))->toBe('Cómo aprovecharlo')->and($r->piece($done['id'], 'uno')['status'])->toBe('undone')
        ->and(AgencyTemplate::query()->count())->toBe(0);
});
