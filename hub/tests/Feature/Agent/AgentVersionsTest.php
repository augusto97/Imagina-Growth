<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * 0.18.0 «Calidad medible» (inteligencia.md §6.14): el historial de versiones del agente. Cada publicación con quién,
 * cuándo y lo que cambió en palabras; lo que trae una versión frente a lo publicado; «Volver a esta versión» la carga en
 * el borrador; «Deshacer» justo después de publicar vuelve a la anterior como una publicación nueva. Todo por AgentConfig.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 30 días con la etiqueta.'],
        'handoff_rules' => AgentSettings::defaultHandoff() + ['hours' => ['mon' => ['09:00', '18:00']]], 'discount_rules' => ['enabled' => false]]));
});

/** @param  array<string, mixed>  $extra */
function versionsProcedure(array $extra = []): array
{
    return $extra + [
        'name' => 'Devoluciones', 'key' => 'devoluciones', 'trigger' => 'El cliente quiere devolver un producto.',
        'steps' => "1. Pide el número del pedido.\n2. Explica que tiene 30 días.", 'tools' => [], 'status' => 'active',
    ];
}

/** @param  array<string, mixed>  $values */
function versionsSettings($test, array $values): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/agent/settings", $values + ['draft' => true, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6])->assertOk();
}

function versionsPublish($test): array
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/agent/config/publish")->assertOk()->json('version');
}

it('el historial muestra cada publicación con quién, cuándo y lo que cambió, y lo que trae una versión frente a lo publicado', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure())->assertCreated();
    $v1 = versionsPublish($this);
    versionsSettings($this, ['personality' => ['style' => 'direct'], 'instruction_sections' => [['key' => 'tono', 'title' => 'Tono', 'body' => 'Habla corto.']]]);
    $this->travel(5)->minutes();
    $v2 = versionsPublish($this);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions")->assertOk()
        ->assertJsonPath('can_manage', true)->assertJsonPath('undo_minutes', AgentConfig::UNDO_MINUTES)->json('versions');
    expect(collect($list)->pluck('number')->all())->toBe([2, 1, 0])
        ->and($list[0])->toMatchArray(['current' => true, 'source' => 'publish', 'published_by' => $this->owner->name, 'can_undo' => true])
        ->and(collect($list[0]['changes'])->map(fn ($c) => $c['kind'].':'.$c['key'])->all())->toBe(['setting:personality', 'section:tono'])
        ->and($list[0]['changes'][0]['fields'])->toBe(['style'])
        ->and($list[1])->toMatchArray(['current' => false, 'can_undo' => false])
        ->and($list[1]['changes'][0])->toMatchArray(['kind' => 'procedure', 'name' => 'Devoluciones', 'change' => 'added'])
        ->and($list[2]['changes'])->toBe([]);

    // Lo que trae la 1 frente a lo publicado (la 2): la personalidad de antes y sin la sección «Tono».
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions/{$v1['id']}")->assertOk()->json();
    expect($detail['version'])->toMatchArray(['number' => 1, 'current' => false])
        ->and(collect($detail['diff'])->map(fn ($c) => $c['kind'].':'.$c['key'].':'.$c['change'])->all())->toBe(['setting:personality:changed', 'section:tono:removed'])
        ->and($detail['diff'][0])->toMatchArray(['before' => ['style' => 'direct'], 'after' => ['style' => 'warm']]);
    // La 0 no tenía el procedimiento.
    $v0 = collect($list)->firstWhere('number', 0);
    $diff0 = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions/{$v0['id']}")->assertOk()->json('diff');
    expect(collect($diff0)->firstWhere('kind', 'procedure'))->toMatchArray(['key' => 'devoluciones', 'change' => 'removed', 'after' => null]);
    // La publicada no trae nada nuevo.
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions/{$v2['id']}")->assertOk()->assertJsonPath('diff', [])->assertJsonPath('version.current', true);
});

it('«Volver a esta versión» la carga en el borrador; al publicar queda como restaurada y se audita', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure())->assertCreated();
    $v1 = versionsPublish($this);
    versionsSettings($this, ['personality' => ['style' => 'direct'], 'instruction_sections' => [['key' => 'tono', 'title' => 'Tono', 'body' => 'Habla corto.']]]);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/knowledge/profile", ['draft' => true,
        'profile' => ['about' => 'Tienda de ropa en Medellín.', 'returns' => 'Cambios dentro de 15 días.']])->assertOk();
    versionsPublish($this);
    // El horario de los traspasos se guarda al instante y no vuelve con la versión.
    ($this->in)(function () {
        $s = AgentSettings::current($this->ws->id);
        $s->handoff_rules = ['hours' => ['mon' => ['08:00', '17:00']]] + $s->handoffRules();
        $s->save();
    });
    // Algo a medio editar se reemplaza.
    versionsSettings($this, ['personality' => ['style' => 'cheerful']]);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/restore")->assertOk()
        ->assertJsonPath('pending', 3)->assertJsonPath('number', 1)->assertJsonPath('draft.restored_from', 1);

    // Lo publicado no cambia hasta publicar; el borrador es la versión 1.
    $published = ($this->in)(fn () => AgentConfig::published($this->ws->id)->settings);
    $draft = ($this->in)(fn () => AgentConfig::draft($this->ws->id)->settings);
    expect($published->personalityRules()['style'])->toBe('direct')
        ->and($draft->personalityRules()['style'])->toBe('warm')
        ->and($draft->instructionSections())->toBe([])
        ->and($draft->profileTexts()['returns'])->toBe('Cambios dentro de 30 días con la etiqueta.');

    $v3 = versionsPublish($this);
    expect($v3['number'])->toBe(3);
    $row = ($this->in)(fn () => AgentVersion::query()->where('number', 3)->firstOrFail());
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect($row->source)->toBe('restore')->and($row->restored_from)->toBe(1)
        ->and($settings->personalityRules()['style'])->toBe('warm')
        ->and($settings->instructions)->toBeNull()
        ->and($settings->handoffRules()['hours'])->toBe(['mon' => ['08:00', '17:00']])
        ->and($settings->draft)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'agent.config_restored')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'agent.config_published')->count())->toBe(3);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions")->assertJsonPath('versions.0.source', 'restore')->assertJsonPath('versions.0.restored_from', 1);
});

it('los procedimientos vuelven por su clave: los que no estaban se borran al publicar y una propuesta sin revisar cede su clave', function () {
    $a = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure())->assertCreated()->json('procedure.id');
    $v1 = versionsPublish($this);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/procedures/{$a}")->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure(['key' => 'envios', 'name' => 'Envíos', 'trigger' => 'Pregunta por el envío.']))->assertCreated();
    versionsPublish($this);
    // La IA propone uno con la misma clave que el de la versión 1 (sin revisar: no es del borrador).
    ($this->in)(fn () => AgentProcedure::query()->create(versionsProcedure(['workspace_id' => $this->ws->id, 'origin' => 'ai', 'reviewed' => false, 'status' => 'off'])));

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/restore")->assertOk()->assertJsonPath('pending', 2);
    $changes = $this->actingAs($this->owner)->getJson("{$this->api}/agent/config")->json('changes');
    expect(collect($changes)->map(fn ($c) => $c['name'].':'.$c['change'])->sort()->values()->all())->toBe(['Devoluciones:added', 'Envíos:removed']);
    $rows = ($this->in)(fn () => AgentProcedure::query()->orderBy('created_at')->get());
    expect($rows->where('reviewed', false)->first()->key)->toBe('devoluciones_2')
        ->and($rows->where('reviewed', true)->pluck('key')->sort()->values()->all())->toBe(['devoluciones', 'envios']);

    // «Pruébalo» y las simulaciones ya ven la versión 1 en el borrador; los chats todavía no.
    expect(collect(($this->in)(fn () => AgentConfig::draft($this->ws->id)->procedures))->pluck('key')->all())->toBe(['devoluciones'])
        ->and(collect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures))->pluck('key')->all())->toBe(['envios']);
    versionsPublish($this);
    expect(collect(($this->in)(fn () => AgentConfig::published($this->ws->id)->procedures))->pluck('key')->all())->toBe(['devoluciones'])
        ->and(($this->in)(fn () => AgentProcedure::query()->where('reviewed', false)->count()))->toBe(1);

    // «Descartar cambios» después de volver deja todo como estaba publicado.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/restore")->assertOk()->assertJsonPath('pending', 0);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/discard")->assertOk();
    expect(($this->in)(fn () => AgentSettings::current($this->ws->id)->draft))->toBeNull();
});

it('«Deshacer» justo después de publicar vuelve a la anterior como una publicación nueva', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure())->assertCreated();
    versionsPublish($this);
    versionsSettings($this, ['personality' => ['style' => 'direct']]);
    $v2 = versionsPublish($this);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v2['id']}/undo")->assertOk()
        ->assertJsonPath('version.number', 3)->assertJsonPath('version.source', 'undo')->assertJsonPath('draft.pending', 0);
    $row = ($this->in)(fn () => AgentVersion::query()->where('number', 3)->firstOrFail());
    expect($row->restored_from)->toBe(1)
        ->and(($this->in)(fn () => AgentSettings::current($this->ws->id)->personalityRules()['style']))->toBe('warm')
        ->and(DB::table('audit_logs')->where('action', 'agent.config_undone')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'agent.config_restored')->count())->toBe(0);

    // Solo la última: la 2 ya no se deshace.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v2['id']}/undo")->assertStatus(422);

    // Con cambios sin publicar, no: primero publicar o descartar.
    versionsSettings($this, ['personality' => ['style' => 'cheerful']]);
    $v4 = versionsPublish($this);
    versionsSettings($this, ['personality' => ['style' => 'professional']]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v4['id']}/undo")->assertStatus(422)
        ->assertJsonPath('message', 'Tienes cambios sin publicar. Publícalos o descártalos antes de deshacer.');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/discard")->assertOk();

    // Pasado el tiempo, tampoco.
    $this->travel(AgentConfig::UNDO_MINUTES + 1)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/config/versions/{$v4['id']}/undo")->assertStatus(422);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/config/versions")->assertJsonPath('versions.0.can_undo', false);
});

it('quien atiende ve el historial pero no vuelve atrás; cada negocio ve sus versiones', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", versionsProcedure())->assertCreated();
    $v1 = versionsPublish($this);

    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($agent)->getJson("{$this->api}/agent/config/versions")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($agent)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/restore")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/config/versions/{$v1['id']}/undo")->assertForbidden();

    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/config/versions/{$v1['id']}")->assertNotFound();
    $this->actingAs($other)->postJson("/api/w/{$otherWs->publicId()}/agent/config/versions/{$v1['id']}/restore")->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/config/versions")->assertJsonPath('versions', []);
});
