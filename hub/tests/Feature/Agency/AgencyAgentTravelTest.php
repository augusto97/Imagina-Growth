<?php

use App\Domain\Agency\Portable\AgentTravel;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Portable\PortableImporter;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Agency\AgencyWorld;

/*
 * 0.94.0, docs/diseno/para-la-agencia.md §2: «Lo que es de cada negocio no viaja nunca». Campo por campo, con un negocio lleno. Si le agregas
 * una sección al agente, dilo en `AgentTravel`: viaja, se queda como la tiene cada cliente o es de ese negocio.
 */

function agrTvIn(Workspace $ws, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $fn);
}

it('cada campo del agente dice si viaja: uno nuevo que no lo diga detiene esta prueba', function () {
    $ws = $this->workspaceFor($this->userWith2fa(), 'Clínica Sonrisa');
    $fresh = new AgentSettings(['workspace_id' => $ws->id]);
    $fields = array_values(array_diff($fresh->getFillable(), ['workspace_id', 'draft', 'updated_by']));
    expect(array_diff($fields, array_keys(AgentTravel::SETTINGS)))->toBe([], 'Di en AgentTravel::SETTINGS si estos campos viajan a otro cliente.')
        ->and(array_diff(array_keys(AgentTravel::SETTINGS), $fields))->toBe([]);
    $says = [AgentTravel::GO, AgentTravel::KEPT, AgentTravel::OWN];
    foreach (AgentTravel::SETTINGS as $field => $parts) {
        if (! is_array($parts)) {
            expect($says)->toContain($parts);

            continue;
        }
        $read = array_keys((array) ($field === 'handoff_rules' ? $fresh->handoffRules() : AgentConfig::read($fresh, $field)));
        expect(array_diff($read, array_keys($parts)))->toBe([], "Di en AgentTravel::SETTINGS['{$field}'] si estas partes viajan a otro cliente.");
    }
    expect(array_diff(AgentProfile::SNAPSHOT_FIELDS, array_keys(AgentTravel::PROFILE)))->toBe([], 'Di en AgentTravel::PROFILE si estos campos de un agente viajan.');
    $procedure = new AgentProcedure(['key' => 'x', 'name' => 'x', 'trigger' => 'x', 'steps' => 'x', 'agents' => ['ventas'], 'status' => 'off']);
    expect(array_diff([...array_keys($procedure->snapshot()), 'origin', 'template_key', 'example'], array_keys(AgentTravel::PROCEDURE)))->toBe([], 'Di en AgentTravel::PROCEDURE si estos campos viajan.')
        ->and(array_diff(KnowledgeSource::KINDS, array_keys(AgentTravel::KNOWLEDGE)))->toBe([], 'Di en AgentTravel::KNOWLEDGE si esta clase de fuente viaja.');
});

it('con un negocio lleno, lo suyo no aparece en ninguna parte de lo que sale', function () {
    $w = AgencyWorld::make($this);
    $w->a->forceFill(['settings' => ['business_profile' => ['name' => 'Clínica Dental Alegra', 'address' => 'Carrera 15 #88-21, consultorio 304', 'contact' => 'citas@alegra.co', 'whatsapp' => '+57 311 222 3344']]])->save();
    $this->connectedSite($w->a, 'alegra.co');
    agrTvIn($w->a, function () use ($w): void {
        AgentSettings::query()->create([
            'workspace_id' => $w->a->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 7, 'persona_name' => 'Lucía', 'avatar' => '🦷', 'tone' => 'Cercano', 'scope' => 'Todo sobre la clínica',
            'personality' => ['style' => 'warm', 'address' => 'usted', 'emojis' => 'none', 'length' => 'short', 'greeting' => 'Hola, soy Lucía de Clínica Dental Alegra. ¿En qué te ayudo?'],
            'instruction_sections' => [['key' => 'general', 'title' => 'General', 'body' => 'Atendemos de lunes a viernes de 8:00 a. m. a 6:00 p. m. en la Carrera 15 #88-21, consultorio 304. La limpieza vale $120.000. Más en https://alegra.co/limpieza o al 311 222 3344. Pregunta por Carla Cliente.']],
            'profile' => ['about' => 'FICHA-ACERCA', 'offer' => 'FICHA-OFRECE', 'hours' => 'FICHA-HORARIO', 'contact' => 'FICHA-CONTACTO', 'payment_methods' => 'FICHA-PAGOS', 'returns' => 'FICHA-CAMBIOS', 'faq' => 'FICHA-PREGUNTAS', 'other' => 'FICHA-OTROS', 'shipping' => 'FICHA-ENVIOS'],
            'policies' => ['returns' => 'POLITICA-VIEJA'],
            'handoff_rules' => ['keywords' => ['urgencia'], 'hours' => ['mon' => ['HORARIO-DEL-EQUIPO']], 'on_sale' => true] + AgentSettings::defaultHandoff(),
            'attention' => ['when' => 'out_of_hours', 'who' => 'new'], 'follow_up' => ['enabled' => true, 'steps' => [1, 2, 3], 'paid_templates' => true],
            'discount_rules' => ['enabled' => true, 'coupon_code' => 'ALEGRA15', 'min_subtotal' => 98765, 'description' => 'DESCUENTO-DE-ALEGRA'],
            'charges' => ['enabled' => true, 'currency' => 'COP', 'items' => [['key' => 'valoracion', 'name' => 'COBRO-VALORACION', 'amount' => 45678]]],
            'review' => ['enabled' => true, 'topics' => ['health' => true], 'custom' => [['key' => 'embarazo', 'title' => 'Embarazo', 'description' => 'Preguntan por anestesia']], 'on_timeout' => 'handoff'],
            'organize' => ['labels' => ['enabled' => true, 'list' => [['name' => 'Ortodoncia', 'when' => 'Pregunta por brackets']]]],
            'permissions' => ['charge' => 'team'], 'learning' => ['enabled' => true, 'note' => 'APRENDIZAJE'],
        ]);
        AgentProcedure::query()->create(['workspace_id' => $w->a->id, 'key' => 'cambiar_cita', 'name' => 'Cambiar una cita', 'trigger' => 'Quiere otra fecha', 'steps' => '1. Pregunta qué día le sirve.', 'tools' => ['action_historia', 'book_appointment'],
            'status' => 'active', 'origin' => 'own', 'reviewed' => true, 'example' => 'EJEMPLO-DE-UN-CHAT: soy Carla', 'position' => 0]);
        AgentProfile::query()->create(['workspace_id' => $w->a->id, 'key' => 'cobranza', 'name' => 'Cobranza', 'role' => 'custom', 'status' => 'active', 'position' => 0, 'description' => 'Pagos',
            'handoff_assignees' => [$w->clientOwnerA->id], 'actions' => ['historia'], 'follow_up' => ['enabled' => true, 'steps' => [9]], 'discount_rules' => ['enabled' => true, 'coupon_code' => 'COBRA20']]);
        AgentAction::query()->forceCreate(['workspace_id' => $w->a->id, 'key' => 'historia', 'name' => 'ACCION-HISTORIA', 'kind' => 'read', 'when' => 'Preguntan por su historia', 'fields' => [], 'response_fields' => [], 'request' => ['method' => 'GET', 'url' => 'https://historias.alegra.co/x'], 'status' => 'active', 'version_hash' => str_repeat('a', 40)]);
        foreach ([
            ['kind' => 'faq', 'title' => 'Duele', 'question' => '¿Duele la limpieza?', 'body' => 'No: usamos anestesia local si la necesitas.'],
            ['kind' => 'faq', 'title' => 'Seguro', 'question' => '¿Reciben mi seguro?', 'body' => 'LO-APRENDIDO-EN-UN-CHAT', 'from_chat' => true],
            ['kind' => 'file', 'title' => 'ARCHIVO-PORTAFOLIO', 'question' => null, 'body' => 'TEXTO-DEL-ARCHIVO'],
            ['kind' => 'web', 'title' => 'PAGINA-WEB', 'question' => null, 'body' => 'TEXTO-DE-LA-PAGINA', 'url' => 'https://alegra.co'],
        ] as $source) {
            KnowledgeSource::query()->forceCreate($source + ['workspace_id' => $w->a->id, 'status' => 'ready', 'words' => 10]);
        }
        app(AgentConfig::class)->publish($w->a, $w->clientOwnerA->id);
    });

    $bundle = app(PortableExporter::class)->export($w->a, 'agent', 'agent');
    $json = (string) json_encode(array_diff_key($bundle, ['warnings' => true]), JSON_UNESCAPED_UNICODE);
    foreach (['FICHA-', 'POLITICA-VIEJA', 'HORARIO-DEL-EQUIPO', 'ALEGRA15', 'DESCUENTO-DE-ALEGRA', '98765', 'COBRO-VALORACION', '45678', 'APRENDIZAJE', 'EJEMPLO-DE-UN-CHAT', 'action_historia', 'ACCION-HISTORIA', 'historias.alegra',
        'COBRA20', 'LO-APRENDIDO', 'ARCHIVO-', 'PAGINA-WEB', 'TEXTO-DE', 'Clínica Dental Alegra', 'alegra.co', '222 3344', '120.000', '8:00', 'Carrera 15', 'Carla Cliente', $w->clientOwnerA->id, $w->a->id] as $own) {
        expect(str_contains($json, $own))->toBeFalse("«{$own}» es del negocio y salió");
    }
    $settings = $bundle['item']['settings'];
    expect($settings['personality']['greeting'])->toBe('Hola, soy Lucía de [negocio]. ¿En qué te ayudo?')
        ->and($settings['instruction_sections'][0]['body'])->toBe('Atendemos [horario] en la [dirección]. La limpieza vale [precio]. Más en [enlace] o al [teléfono]. Pregunta por [persona].')
        ->and($settings['handoff_rules'])->toMatchArray(['keywords' => ['urgencia'], 'on_sale' => true])
        ->and($settings['review'])->toHaveKeys(['topics', 'custom'])->not->toHaveKey('enabled')
        ->and($settings['organize']['labels']['list'][0]['name'])->toBe('Ortodoncia')
        ->and($bundle['item']['procedures'][0]['tools'])->toBe(['book_appointment'])
        ->and(collect($bundle['item']['knowledge'])->pluck('title')->all())->toBe(['Duele']);

    // En otro cliente queda lo suyo: el saludo con su nombre, y su ficha, su horario, sus cobros y lo que cuesta, como los tenía.
    agrTvIn($w->b, fn () => AgentSettings::query()->create(['workspace_id' => $w->b->id, 'enabled' => false, 'default_mode' => 'auto', 'max_steps' => 6, 'profile' => ['about' => 'Café de la Sierra'],
        'follow_up' => ['enabled' => false], 'charges' => ['enabled' => false, 'items' => []], 'attention' => ['when' => 'always'], 'handoff_rules' => AgentSettings::defaultHandoff()]));
    $result = app(PortableImporter::class)->import($w->b, $bundle, $w->member);
    $draft = agrTvIn($w->b, fn () => AgentConfig::draft($w->b->id)->settings);
    expect($draft->personalityRules()['greeting'])->toBe('Hola, soy Lucía de Café Sierra. ¿En qué te ayudo?')
        ->and($draft->profileTexts()['about'])->toBe('Café de la Sierra')
        ->and($draft->followUpRules()['enabled'])->toBeFalse()
        ->and($draft->chargeRules()['enabled'])->toBeFalse()
        ->and($draft->attentionRules()['when'])->toBe('always')
        ->and($draft->reviewRules())->toMatchArray(['enabled' => false])
        ->and(array_column($draft->reviewRules()['custom'], 'title'))->toBe(['Embarazo'])
        ->and(array_keys($result['pending']))->toEqualCanonicalizing(['[horario]', '[dirección]', '[precio]', '[enlace]', '[teléfono]', '[persona]'])
        ->and(implode(' ', $result['warnings']))->toContain('Falta completar');
});
