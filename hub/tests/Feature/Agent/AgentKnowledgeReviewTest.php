<?php

use App\Domain\Intelligence\Ai\Agent\Actions\CheckKnowledgeConflicts;
use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Intelligence\Ai\Agent\Jobs\OrganizeKnowledge;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Lote 0.14.0 (inteligencia.md §6.11): el agente ordena lo que sabe. Revisa todo junto (ficha, preguntas frecuentes,
 * textos, reglas, instrucciones y los trozos de documentos que tocan los mismos temas), propone qué unir, qué choca y
 * qué mover, y nada cambia hasta que el dueño elige una opción. Antes de enseñarle algo, avisa si choca o repite.
 */

beforeEach(function () {
    // Miércoles a las 10:00 en Bogotá: horario de oficina.
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de pinturas en Bogotá.', 'shipping' => 'El envío a Bogotá vale $12.000 y llega en 2 días hábiles.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

function reviewFaq($test, string $question, string $answer): KnowledgeSource
{
    return ($test->in)(fn () => KnowledgeSource::query()->create(['workspace_id' => $test->ws->id, 'kind' => 'faq', 'title' => $question, 'question' => $question,
        'body' => $answer, 'status' => KnowledgeSource::STATUS_READY]));
}

function reviewRule($test, string $text): AgentLesson
{
    return ($test->in)(fn () => AgentLesson::query()->create(['workspace_id' => $test->ws->id, 'lesson' => $text, 'lesson_hash' => sha1($text), 'status' => 'active',
        'source' => 'manual', 'kind' => 'rule']));
}

function reviewProposals($test): array
{
    return ($test->in)(fn () => AgentProposal::query()->orderBy('id')->get()->all());
}

it('la IA revisa todo lo que sabe y propone; lo valida antes de guardarlo y avisa', function () {
    $faq = reviewFaq($this, '¿Cuánto vale el envío a Bogotá?', 'El envío a Bogotá vale $15.000.');
    $rule = reviewRule($this, 'Si preguntan por pintura para exteriores, recomienda la línea Fachada.');
    $ai = FakeAiGateway::install()->replyJson(['propuestas' => [
        // r1 = ficha «Quiénes somos», r2 = ficha «Envíos», r3 = la pregunta frecuente, r4 = la regla.
        ['tipo' => 'choque', 'impacto' => 'alto', 'titulo' => 'El envío a Bogotá tiene dos precios', 'por_que' => 'La ficha dice $12.000 y la pregunta frecuente dice $15.000.',
            'pregunta' => '¿Cuánto vale el envío a Bogotá?', 'items' => ['r2', 'r3'], 'opciones' => [
                ['etiqueta' => 'Vale $12.000', 'nota' => '', 'cambios' => [['accion' => 'borrar', 'item' => 'r3', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => '']]],
                ['etiqueta' => 'Vale $15.000', 'nota' => '', 'cambios' => [
                    ['accion' => 'editar', 'item' => 'r2', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'El envío a Bogotá vale $15.000 y llega en 2 días hábiles.'],
                    ['accion' => 'borrar', 'item' => 'r3', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => ''],
                ]],
            ]],
        // Una cifra que no está en lo que toca: se descarta.
        ['tipo' => 'aclarar', 'impacto' => 'bajo', 'titulo' => 'La regla de exteriores no dice el precio de $89.000', 'por_que' => '', 'pregunta' => '', 'items' => ['r4'],
            'opciones' => [['etiqueta' => 'Aclararla', 'nota' => '', 'cambios' => [['accion' => 'editar', 'item' => 'r4', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => 'La línea Fachada vale $89.000.']]]]],
        // Un choque con una sola parte no es un choque.
        ['tipo' => 'choque', 'impacto' => 'medio', 'titulo' => 'Algo raro', 'por_que' => '', 'pregunta' => '', 'items' => ['r1'], 'opciones' => []],
    ]]);

    $created = ($this->in)(fn () => app(ReviewAgentKnowledge::class)->handle($this->ws));

    expect($created)->toHaveCount(1);
    $p = $created[0];
    expect($p->kind)->toBe('conflict')->and($p->impact)->toBe('high')->and($p->origin)->toBe('ai')
        ->and($p->refs)->toBe(['profile:shipping', $faq->publicId()])
        ->and($p->options)->toHaveCount(2)
        ->and($p->options[1]['changes'][0])->toBe(['op' => 'edit', 'ref' => 'profile:shipping', 'text' => 'El envío a Bogotá vale $15.000 y llega en 2 días hábiles.']);
    // Lo que ve la IA: todo con un código, sin datos de clientes.
    $request = end($ai->requests)['request'];
    $prompt = json_encode($request->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->toContain('[r3] Pregunta frecuente: ¿Cuánto vale el envío a Bogotá?')->and($prompt)->toContain('[r4] Regla: Si preguntan');
    // El título, el resumen y las opciones van cifrados.
    expect((string) DB::table('ai_agent_proposals')->value('title'))->not->toContain('Bogotá');
    // Aviso a quien administra la bandeja.
    $notice = ($this->in)(fn () => Notice::query()->where('user_id', $this->owner->id)->where('kind', 'agent.knowledge')->sole());
    expect($notice->title)->toContain('1 cambio para revisar')->and($notice->url)->toContain('bandeja/agente?seccion=revisar&parte=orden');
    // La misma revisión otra vez no repite la propuesta.
    $ai->replyJson(['propuestas' => [['tipo' => 'choque', 'impacto' => 'alto', 'titulo' => 'Otra vez el envío', 'por_que' => '', 'pregunta' => '¿Cuál?', 'items' => ['r2', 'r3'],
        'opciones' => [
            ['etiqueta' => 'Vale $12.000', 'nota' => '', 'cambios' => [['accion' => 'borrar', 'item' => 'r3', 'destino' => '', 'campo_ficha' => '', 'pregunta' => '', 'texto' => '']]],
            ['etiqueta' => 'Vale $15.000', 'nota' => 'Actualiza la ficha', 'cambios' => []],
        ]]]]);
    expect(($this->in)(fn () => app(ReviewAgentKnowledge::class)->handle($this->ws)))->toBe([]);
});

it('sin IA ordena con reglas: preguntas repetidas y respuestas distintas a la misma pregunta', function () {
    FakeAiGateway::install()->enabled = false;
    $a = reviewFaq($this, '¿Hacen envíos a Medellín?', 'Sí, llegan en 3 días.');
    $b = reviewFaq($this, '¿Hacen envíos a Medellín?', 'Sí, llegan en 3 días.');
    $c = reviewFaq($this, '¿Abren los domingos?', 'Sí, de 9 a 1.');
    $d = reviewFaq($this, '¿Abren los domingos?', 'No, solo de lunes a sábado.');

    ($this->in)(fn () => app(ReviewAgentKnowledge::class)->handle($this->ws));

    [$dup, $conflict] = reviewProposals($this);
    expect($dup->kind)->toBe('duplicate')->and($dup->origin)->toBe('rules')->and($dup->refs)->toBe([$a->publicId(), $b->publicId()])
        ->and($dup->options[0]['changes'])->toBe([['op' => 'delete', 'ref' => $b->publicId()]]);
    expect($conflict->kind)->toBe('conflict')->and($conflict->options)->toHaveCount(2)
        ->and($conflict->options[0]['changes'])->toBe([['op' => 'delete', 'ref' => $d->publicId()]]);
});

it('aplicar una opción cambia todo junto y lo que se cambió no dispara otra revisión', function () {
    FakeAiGateway::install()->enabled = false;
    $faq = reviewFaq($this, '¿Cuánto vale el envío a Bogotá?', 'Vale $15.000.');
    $p = ($this->in)(fn () => AgentProposal::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'conflict', 'impact' => 'high', 'title' => 'Dos precios',
        'options' => [
            ['label' => 'Vale $15.000', 'changes' => [
                ['op' => 'edit', 'ref' => 'profile:shipping', 'text' => 'El envío a Bogotá vale $15.000 y llega en 2 días hábiles.'],
                ['op' => 'delete', 'ref' => $faq->publicId()],
                ['op' => 'create', 'target' => 'rule', 'text' => 'Si preguntan por el envío, di el precio de la ficha.'],
                ['op' => 'create', 'target' => 'faq', 'question' => '¿Cuánto tarda el envío?', 'text' => 'Llega en 2 días hábiles.'],
            ]],
            ['label' => 'Vale $12.000', 'changes' => [['op' => 'delete', 'ref' => $faq->publicId()]]],
        ],
        'refs' => ['profile:shipping', $faq->publicId()],
        'versions' => KnowledgeInventory::versions($this->ws, ['profile:shipping', $faq->publicId()]),
        'status' => 'pending', 'origin' => 'ai', 'fingerprint' => sha1('x')]));
    Cache::forever(ReviewAgentKnowledge::fingerprintKey($this->ws->id), ($this->in)(fn () => KnowledgeInventory::fingerprint($this->ws)));

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$p->publicId()}/apply", ['option' => 0])->assertOk();

    expect($res->json('data.status'))->toBe('applied')->and($res->json('data.chosen'))->toBe(0);
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($settings->profile['shipping'])->toBe('El envío a Bogotá vale $15.000 y llega en 2 días hábiles.')
        ->and($settings->profile['about'])->toBe('Tienda de pinturas en Bogotá.');
    expect(($this->in)(fn () => KnowledgeSource::query()->whereKey($faq->id)->exists()))->toBeFalse()
        ->and(($this->in)(fn () => KnowledgeSource::query()->where('kind', 'faq')->sole()->question))->toBe('¿Cuánto tarda el envío?')
        ->and(($this->in)(fn () => AgentLesson::query()->where('source', 'review')->sole()->status))->toBe('active');
    expect(($this->in)(fn () => ReviewAgentKnowledge::due($this->ws)))->toBeFalse();
    expect(DB::table('audit_logs')->where('action', 'agent.proposal_applied')->count())->toBe(1);
    // Ya aplicada: no se aplica dos veces.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$p->publicId()}/apply", ['option' => 1])->assertStatus(422);
});

it('si algo de lo que toca cambió, la propuesta ya no aplica', function () {
    FakeAiGateway::install()->enabled = false;
    $faq = reviewFaq($this, '¿Cuánto vale el envío a Bogotá?', 'Vale $15.000.');
    $make = fn () => ($this->in)(fn () => AgentProposal::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'duplicate', 'impact' => 'medium', 'title' => 'Repetido',
        'options' => [['label' => 'Dejar la ficha', 'changes' => [['op' => 'delete', 'ref' => $faq->publicId()]]]],
        'refs' => ['profile:shipping', $faq->publicId()], 'versions' => KnowledgeInventory::versions($this->ws, ['profile:shipping', $faq->publicId()]),
        'status' => 'pending', 'origin' => 'ai', 'fingerprint' => sha1(uniqid())]));
    $p = $make();
    ($this->in)(fn () => $faq->forceFill(['body' => 'Vale $18.000.'])->save());

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$p->publicId()}/apply", ['option' => 0])
        ->assertStatus(422)->assertJsonValidationErrors('proposal');
    expect($p->fresh()->status)->toBe('stale')->and(($this->in)(fn () => KnowledgeSource::query()->whereKey($faq->id)->exists()))->toBeTrue();

    // Al pedir la lista, las que ya no aplican salen de «por revisar».
    $other = $make();
    ($this->in)(fn () => $faq->forceFill(['body' => 'Vale $20.000.'])->save());
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals")->assertOk();
    expect($list->json('counts.pending'))->toBe(0)->and($list->json('counts.stale'))->toBe(2)->and($other->fresh()->status)->toBe('stale');
});

it('la lista muestra el antes y el después de cada cambio, y descartar la deja resuelta', function () {
    FakeAiGateway::install()->enabled = false;
    $rule = reviewRule($this, 'El envío a Bogotá vale $15.000.');
    $p = ($this->in)(fn () => AgentProposal::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'move', 'impact' => 'medium', 'title' => 'Esto es un dato, no una regla',
        'summary' => 'Va mejor en la ficha.',
        'options' => [['label' => 'Pasarlo a la ficha', 'changes' => [
            ['op' => 'delete', 'ref' => $rule->publicId()],
            ['op' => 'create', 'target' => 'profile', 'key' => 'returns', 'text' => 'Cambios dentro de 30 días.'],
        ]]],
        'refs' => [$rule->publicId()], 'versions' => KnowledgeInventory::versions($this->ws, [$rule->publicId()]),
        'status' => 'pending', 'origin' => 'ai', 'fingerprint' => sha1('m')]));

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals")->assertOk();
    expect($res->json('organize'))->toBeTrue()->and($res->json('pending_by_kind.move'))->toBe(1)
        ->and($res->json('data.0.items.0'))->toMatchArray(['ref' => $rule->publicId(), 'type' => 'rule', 'exists' => true])
        ->and($res->json('data.0.options.0.changes.0'))->toMatchArray(['op' => 'delete', 'type' => 'rule', 'before' => 'El envío a Bogotá vale $15.000.', 'after' => null])
        ->and($res->json('data.0.options.0.changes.1'))->toMatchArray(['op' => 'create', 'type' => 'profile', 'label' => 'Cambios, devoluciones y garantías', 'before' => null, 'after' => 'Cambios dentro de 30 días.']);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/{$p->publicId()}/dismiss")->assertOk()->assertJsonPath('data.status', 'dismissed');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals?status=resolved")->assertOk()->assertJsonPath('data.0.id', $p->publicId());
    expect(($this->in)(fn () => AgentLesson::query()->whereKey($rule->id)->value('status')))->toBe('active');
});

it('se ordena solo una vez al día, en horario, si algo cambió y si está encendido', function () {
    Queue::fake();
    FakeAiGateway::install()->enabled = false;
    $due = fn () => ($this->in)(fn () => ReviewAgentKnowledge::due($this->ws));
    reviewFaq($this, '¿Abren los domingos?', 'No.');
    expect($due())->toBeTrue();
    $this->artisan('igr:agent:organize')->assertSuccessful();
    Queue::assertPushed(OrganizeKnowledge::class, 1);

    ($this->in)(fn () => app(ReviewAgentKnowledge::class)->handle($this->ws, false));
    expect($due())->toBeFalse();
    // Al día siguiente, sin cambios, tampoco.
    $this->travel(25)->hours();
    expect($due())->toBeFalse();
    reviewFaq($this, '¿Tienen parqueadero?', 'Sí.');
    expect($due())->toBeTrue();
    // A las 8 de la noche, no.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 01:00:00', 'UTC'));
    expect($due())->toBeFalse();

    // Apagado en «Cómo aprende», el programador no lo encola.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 15:00:00', 'UTC'));
    $settings = $this->actingAs($this->owner)->getJson("{$this->api}/agent/settings")->assertOk()->json('settings');
    $payload = array_merge($settings, ['learning' => ['mode' => 'auto', 'memory' => true, 'ask' => true, 'organize' => false]]);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/settings", $payload)->assertOk()->assertJsonPath('settings.learning.organize', false);
    Queue::fake();
    $this->artisan('igr:agent:organize')->assertSuccessful();
    Queue::assertNotPushed(OrganizeKnowledge::class);
});

it('«Revisar ahora» encola la revisión y no deja pedirla dos veces seguidas', function () {
    Queue::fake();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/review")->assertStatus(202);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/proposals/review")->assertStatus(429);
    Queue::assertPushed(OrganizeKnowledge::class, 1);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/proposals")->assertOk()->assertJsonPath('reviewing', true);
});

it('solo quien administra la bandeja ve y aplica propuestas, y cada negocio ve las suyas', function () {
    FakeAiGateway::install()->enabled = false;
    $p = ($this->in)(fn () => AgentProposal::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'clarify', 'impact' => 'low', 'title' => 'Aclarar',
        'options' => [['label' => 'Aclarar', 'note' => 'Revisa la ficha', 'changes' => []]], 'refs' => ['profile:about'],
        'versions' => KnowledgeInventory::versions($this->ws, ['profile:about']), 'status' => 'pending', 'origin' => 'ai', 'fingerprint' => sha1('c')]));
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/agent/proposals")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/proposals/{$p->publicId()}/apply", ['option' => 0])->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/knowledge/check", ['text' => 'Hola'])->assertForbidden();
    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other);
    $this->actingAs($other)->postJson("/api/w/{$ws2->publicId()}/agent/proposals/{$p->publicId()}/dismiss")->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/agent/proposals")->assertOk()->assertJsonPath('counts.pending', 0);
});

it('antes de enseñarle algo, avisa si choca o repite lo que ya sabe (con IA)', function () {
    $faq = reviewFaq($this, '¿Cuánto vale el envío a Bogotá?', 'El envío a Bogotá vale $15.000.');
    $ai = FakeAiGateway::install()->replyJson(['resultados' => [
        ['item' => 'c1', 'relacion' => 'choca', 'motivo' => 'Lo nuevo dice $15.000 y además 2 días.'],
        ['item' => 'c2', 'relacion' => 'choca', 'motivo' => 'Aquí dice otro precio: $99.000.'],
    ]]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/check", ['text' => 'El envío a Bogotá vale $15.000 y tarda 2 días.'])->assertOk();

    $conflicts = $res->json('conflicts');
    expect($conflicts)->toHaveCount(2);
    $byRef = collect($conflicts)->keyBy('ref');
    expect($byRef->keys()->all())->toContain('profile:shipping')->toContain($faq->publicId());
    expect(collect($conflicts)->pluck('relation')->unique()->all())->toBe(['conflict'])
        ->and(collect($conflicts)->pluck('reason')->all())->toContain('Lo nuevo dice $15.000 y además 2 días.')
        // Una cifra inventada en el motivo se cambia por el texto sin IA.
        ->and(collect($conflicts)->pluck('reason')->all())->toContain('Habla de lo mismo y dice algo distinto.');
    // Lo que se está editando no choca consigo mismo.
    $ai->replyJson(['resultados' => []]);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/check", ['text' => 'El envío a Bogotá vale $15.000.', 'ref' => $faq->publicId()])->assertOk();
    expect(json_encode(end($ai->requests)['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('Pregunta frecuente: ¿Cuánto vale');
});

it('sin IA, el aviso de choques usa reglas: mismas palabras con otras cifras', function () {
    FakeAiGateway::install()->enabled = false;
    $conflicts = ($this->in)(fn () => app(CheckKnowledgeConflicts::class)->handle($this->ws, 'El envío a Bogotá vale $15.000 y llega en 2 días hábiles.'));
    expect($conflicts)->toHaveCount(1)->and($conflicts[0])->toMatchArray(['ref' => 'profile:shipping', 'relation' => 'conflict', 'replaceable' => false]);
    expect(($this->in)(fn () => app(CheckKnowledgeConflicts::class)->handle($this->ws, '¿Tienen parqueadero para clientes?')))->toBe([]);
});

it('lo nuevo puede reemplazar lo que chocaba: regla, pregunta frecuente y respuesta a una pregunta', function () {
    FakeAiGateway::install()->enabled = false;
    $oldRule = reviewRule($this, 'Si piden factura electrónica, pide el NIT por correo.');
    $oldFaq = reviewFaq($this, '¿Cuánto vale el envío?', 'Vale $15.000.');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/lessons", ['lesson' => 'Las facturas las envía contabilidad: pásale el chat al equipo.', 'replaces' => [$oldRule->publicId()]])->assertCreated();
    expect($oldRule->fresh()->status)->toBe('dismissed');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/knowledge/sources", ['kind' => 'faq', 'question' => '¿Cuánto vale el envío a Bogotá?',
        'body' => 'Vale $12.000.', 'replaces' => [$oldFaq->publicId()]])->assertCreated();
    expect(($this->in)(fn () => KnowledgeSource::query()->whereKey($oldFaq->id)->exists()))->toBeFalse();

    $q = ($this->in)(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => '¿Hacen envíos a Medellín?', 'kind' => 'unknown',
        'target' => 'faq', 'status' => 'pending', 'origin' => 'rules', 'question_hash' => sha1('medellin'), 'refs' => []]));
    $dupe = reviewFaq($this, '¿Envían a Medellín?', 'No.');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/questions/{$q->publicId()}/answer", ['answer' => 'Sí, en 3 días.', 'save_as' => 'faq',
        'replaces' => [$dupe->publicId()]])->assertOk();
    expect(($this->in)(fn () => KnowledgeSource::query()->whereKey($dupe->id)->exists()))->toBeFalse();
    expect(DB::table('audit_logs')->where('action', 'agent.knowledge_replaced')->count())->toBe(3);

    // De otro negocio no se puede quitar nada.
    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other);
    $foreign = app(CurrentWorkspace::class)->run($ws2, fn () => KnowledgeSource::query()->create(['workspace_id' => $ws2->id, 'kind' => 'faq', 'title' => 'x',
        'question' => '¿x?', 'body' => 'y', 'status' => KnowledgeSource::STATUS_READY]));
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/lessons", ['lesson' => 'Saluda siempre por el nombre.', 'replaces' => [$foreign->publicId()]])->assertCreated();
    expect(app(CurrentWorkspace::class)->run($ws2, fn () => KnowledgeSource::query()->whereKey($foreign->id)->exists()))->toBeTrue();
});

it('las propuestas resueltas se borran a los 180 días', function () {
    FakeAiGateway::install()->enabled = false;
    $make = fn (string $status) => ($this->in)(fn () => AgentProposal::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'clarify', 'impact' => 'low',
        'title' => 'x', 'options' => [], 'refs' => [], 'versions' => [], 'status' => $status, 'origin' => 'ai', 'fingerprint' => sha1($status.uniqid())]));
    $old = $make('applied');
    $pending = $make('pending');
    DB::table('ai_agent_proposals')->update(['updated_at' => now()->subDays(181)]);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(DB::table('ai_agent_proposals')->pluck('id')->all())->toBe([$pending->id]);
});
