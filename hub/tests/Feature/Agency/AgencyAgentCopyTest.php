<?php

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Agency\AgencyWorld;

/*
 * 0.31.0 (revisión de módulos A3, M22): el agente con IA como pieza portable de la agencia. Lo publicado del cliente A
 * llega al borrador del agente del cliente B sin IDs ni datos personales, sin acciones propias ni cupón, nunca publicado
 * ni prendido; las preguntas frecuentes y los textos de la biblioteca solo si el agente del destino está apagado.
 */

function agkIn(Workspace $ws, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $fn);
}

/** El agente publicado del cliente A: ficha con su correo y teléfono, un procedimiento con una acción propia y un ejemplo
 * real, un agente de ventas con una persona del equipo, cupón y la biblioteca con una pregunta, un texto y un archivo. */
function agkSeedAgent(AgencyWorld $w): void
{
    agkIn($w->a, function () use ($w): void {
        AgentSettings::query()->create(['workspace_id' => $w->a->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Lucía',
            'profile' => ['about' => 'Pinturas en Manizales. Escríbenos a ventas@pinturas14.co o al +57 300 123 4567.', 'returns' => 'Cambios dentro de 30 días con la factura.'],
            'instruction_sections' => [['key' => 'general', 'title' => 'General', 'body' => 'Saluda con calidez y ofrece la carta de colores.']],
            'discount_rules' => ['enabled' => true, 'coupon_code' => 'PINTA10', 'max_pct' => 10],
            'handoff_rules' => AgentSettings::defaultHandoff()]);
        AgentProcedure::query()->create(['workspace_id' => $w->a->id, 'key' => 'devoluciones', 'name' => 'Devoluciones', 'trigger' => 'El cliente quiere devolver un galón.',
            'steps' => "1. Pide el número del pedido.\n2. Explica que tiene 30 días.", 'tools' => ['action_crm', 'search_products'], 'status' => 'active',
            'origin' => 'own', 'reviewed' => true, 'example' => 'Carla: quiero devolver, mi correo es carla@cliente.co', 'position' => 0]);
        AgentProfile::query()->create(['workspace_id' => $w->a->id, 'key' => 'ventas', 'name' => 'Ventas', 'role' => 'sales', 'status' => 'active', 'position' => 0,
            'handoff_assignees' => [$w->clientOwnerA->id], 'actions' => ['crm']]);
        foreach ([
            ['kind' => 'faq', 'title' => 'Envíos', 'question' => '¿Hacen envíos?', 'body' => 'Sí, a todo el Eje Cafetero en 2 días.'],
            ['kind' => 'text', 'title' => 'Garantía', 'question' => null, 'body' => 'La pintura tiene garantía de 5 años. Dudas a garantias@pinturas14.co.'],
            ['kind' => 'file', 'title' => 'Catálogo', 'question' => null, 'body' => null],
        ] as $source) {
            KnowledgeSource::query()->create($source + ['workspace_id' => $w->a->id, 'status' => 'ready', 'words' => 10]);
        }
        app(AgentConfig::class)->publish($w->a, $w->clientOwnerA->id);
    });
}

beforeEach(function () {
    $this->w = AgencyWorld::make($this);
    agkSeedAgent($this->w);
});

it('el agente se guarda en la biblioteca de la agencia sin IDs del cliente ni datos personales', function () {
    $w = $this->w;
    $this->actingAs($w->member)->getJson($w->api($w->a, 'agency/clients/'.$w->a->publicId().'/items?kind=agent'))->assertOk()
        ->assertJsonPath('items.0', ['id' => 'agent', 'name' => 'Lucía', 'detail' => 'on']);

    $res = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/templates'), ['source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent'])
        ->assertCreated();
    expect($res->json('template.name'))->toBe('Agente «Lucía»');

    $payload = AgencyTemplate::query()->firstOrFail()->payload;
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    expect($payload['kind'])->toBe('agent')
        ->and($json)->not->toContain($w->a->id)
        ->and($json)->not->toContain($w->clientOwnerA->id)
        ->and($json)->not->toContain('pinturas14.co')
        ->and($json)->not->toContain('carla@cliente.co')
        ->and($json)->not->toContain('300 123 4567')
        ->and($json)->not->toContain('PINTA10')
        ->and($json)->not->toContain('action_crm')
        ->and(preg_match('/\b[a-z]{1,5}_[0-9A-HJKMNP-TV-Z]{26}\b/', $json))->toBe(0)
        ->and(preg_match('/\b[0-9A-HJKMNP-TV-Z]{26}\b/', $json))->toBe(0)
        // La ficha, los cobros y el descuento son de cada negocio: ya no viajan (0.94.0, docs/diseno/para-la-agencia.md §2).
        ->and($payload['item']['settings'])->not->toHaveKeys(['profile', 'charges', 'discount_rules', 'follow_up', 'attention'])
        ->and($payload['item']['procedures'][0])->toMatchArray(['key' => 'devoluciones', 'tools' => ['search_products']])->not->toHaveKey('example')
        ->and($payload['item']['agents'][0])->toMatchArray(['key' => 'ventas'])->not->toHaveKeys(['handoff_assignees', 'actions'])
        ->and(collect($payload['item']['knowledge'])->pluck('title')->all())->toBe(['Envíos', 'Garantía'])
        ->and($payload['item']['knowledge'][1]['body'])->toBe('La pintura tiene garantía de 5 años. Dudas a [correo].')
        ->and(implode(' ', $payload['warnings']))->toContain('acciones propias')->toContain('cupón')->toContain('archivo')->toContain('ficha');
});

it('copia el agente al borrador de otro cliente: nunca publicado ni prendido, con sus preguntas frecuentes', function () {
    $w = $this->w;
    $res = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/copy'), [
        'source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->b->publicId()],
    ])->assertOk();
    expect($res->json('results.0'))->toMatchArray(['ok' => true, 'kind' => 'agent', 'id' => 'agent'])
        ->and(implode(' ', $res->json('results.0.warnings')))->toContain('borrador')->toContain('Lo que sabe')->toContain('«Garantía» no se agregó');

    agkIn($w->b, function () use ($w): void {
        $published = AgentSettings::current($w->b->id);
        $draft = AgentConfig::draft($w->b->id)->settings;
        expect($published->enabled)->toBeFalse()
            ->and($published->persona_name)->not->toBe('Lucía')
            ->and($draft->persona_name)->toBe('Lucía')
            // La ficha no viaja (0.94.0): los cambios de otra tienda no son los de esta.
            ->and($draft->profileTexts()['returns'] ?? null)->toBeNull()
            ->and(AgentConfig::hasDraft($w->b->id))->toBeTrue()
            ->and(AgentVersion::query()->where('workspace_id', $w->b->id)->count())->toBe(0);
        $procedure = AgentProcedure::query()->where('workspace_id', $w->b->id)->sole();
        expect($procedure->published)->toBeNull()
            ->and($procedure->tools)->toBe(['search_products'])
            ->and($procedure->example)->toBeNull();
        $agent = AgentProfile::query()->where('workspace_id', $w->b->id)->sole();
        expect($agent->published)->toBeNull()->and($agent->handoff_assignees)->toBe([])->and($agent->actions)->toBe([]);
        // «Dudas a [correo]» no se sabe con qué llenar: se dice cuál fue y no entra (0.94.0).
        expect(KnowledgeSource::query()->where('workspace_id', $w->b->id)->orderBy('title')->pluck('title')->all())->toBe(['Envíos']);
    });
    // En el registro del cliente, qué recibió y nunca de quién.
    expect(DB::table('audit_logs')->where('workspace_id', $w->b->id)->where('action', 'agent.config_imported')->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('workspace_id', $w->b->id)->pluck('changes')->implode(' '))->not->toContain('Pinturas')->not->toContain('from');

    // Otra vez: el destino ya tiene cambios sin publicar y no se pisan.
    $again = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/copy'), [
        'source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->b->publicId()],
    ])->assertOk();
    expect($again->json('results.0.ok'))->toBeFalse()->and($again->json('results.0.error'))->toContain('sin publicar');
});

it('si el agente del destino ya atiende, la biblioteca no se toca', function () {
    $w = $this->w;
    agkIn($w->b, fn () => AgentSettings::query()->create(['workspace_id' => $w->b->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6]));
    $res = $this->actingAs($w->owner)->postJson($w->api($w->a, 'agency/copy'), [
        'source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->b->publicId()],
    ])->assertOk();
    expect($res->json('results.0.ok'))->toBeTrue()
        ->and(implode(' ', $res->json('results.0.warnings')))->toContain('ya atiende')
        ->and(KnowledgeSource::query()->withoutGlobalScopes()->where('workspace_id', $w->b->id)->count())->toBe(0);
});

it('nadie de fuera de la agencia copia el agente, ni hacia un cliente de otra agencia', function () {
    $w = $this->w;
    // Quien no es de la agencia: 403.
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'agency/copy'), [
        'source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->b->publicId()],
    ])->assertForbidden();
    // Un cliente de otra agencia, como origen o destino: 404.
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/copy'), [
        'source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->c->publicId()],
    ])->assertNotFound();
    $this->actingAs($w->member)->getJson($w->api($w->a, 'agency/clients/'.$w->c->publicId().'/items?kind=agent'))->assertNotFound();
    expect(AgentSettings::query()->withoutGlobalScopes()->where('workspace_id', $w->c->id)->exists())->toBeFalse();
});

it('los permisos de lo que hace el agente viajan, pero nunca aflojan los del otro cliente ni cambian uno que ya atiende', function () {
    $w = $this->w;
    $permissions = fn (Workspace $ws): ?array => agkIn($ws, fn () => AgentSettings::query()->where('workspace_id', $ws->id)->value('permissions'));
    $copy = fn (): string => implode(' ', $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/copy'), ['source_workspace' => $w->a->publicId(), 'kind' => 'agent', 'id' => 'agent', 'workspaces' => [$w->b->publicId()]])
        ->assertOk()->json('results.0.warnings'));
    $clear = fn () => agkIn($w->b, fn () => app(AgentConfig::class)->discard($w->b, null));
    // Sin elegir nada, no hay nada que copiar.
    expect($copy())->not->toContain('permiso')->and($permissions($w->b))->toBeNull();
    $clear();

    agkIn($w->a, fn () => AgentSettings::query()->sole()->forceFill(['permissions' => ['coupon' => 'team', 'charge' => 'customer', 'cancel_appointment' => 'alone', 'reschedule_appointment' => 'off', 'coupon_from' => ['ventas']]])->save());
    // El otro cliente ya pide permiso para cobrar: sigue así. Y que la IA cancele sola lo decide alguien de ese negocio.
    agkIn($w->b, fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $w->b->id], ['enabled' => false, 'default_mode' => 'auto', 'max_steps' => 6, 'policies' => [], 'permissions' => ['charge' => 'team']]));
    expect($copy())->toContain('Mandar un cobro, Cancelar una cita quedaron con el permiso que ya tenía este cliente, que es más estricto: cámbialos en Agente → Acciones.')
        ->and($permissions($w->b))->toEqual(['charge' => 'team', 'coupon' => 'team', 'reschedule_appointment' => 'off']);
    $clear();

    // Cotizar (0.92.0) manda algo que ese negocio no mandaba: no se prende por copiar el agente, ni con el permiso ni con el valor.
    agkIn($w->a, fn () => AgentSettings::query()->sole()->forceFill(['permissions' => ['quote' => 'alone', 'quote_limit' => ['amount' => '900000.00', 'currency' => 'COP']]])->save());
    agkIn($w->b, fn () => AgentSettings::query()->sole()->forceFill(['enabled' => false, 'permissions' => null])->save());
    expect($copy())->toContain('«Cotizar» quedó con el permiso que ya tenía este cliente')->and($permissions($w->b))->toBeNull();
    $clear();

    // Abrir casos (0.93.0) promete una respuesta con fecha que ese negocio no ha ofrecido: tampoco, ni con su «cuándo».
    agkIn($w->a, fn () => AgentSettings::query()->sole()->forceFill(['permissions' => ['open_case' => 'customer', 'case_when' => 'Cuando algo llegó dañado.']])->save());
    expect($copy())->toContain('«Abrir un caso» quedó con el permiso que ya tenía este cliente')->and($permissions($w->b))->toBeNull();
    $clear();

    // Si ya atiende, no cambia nada sin que alguien lo mire.
    agkIn($w->b, fn () => AgentSettings::query()->sole()->forceFill(['enabled' => true, 'permissions' => null])->save());
    expect($copy())->toContain('Los permisos de lo que hace el agente no se copiaron porque el de este cliente ya atiende: revísalos en Agente → Acciones.')->and($permissions($w->b))->toBeNull();
});
