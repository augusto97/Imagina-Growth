<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * La primera vez de 10 minutos (0.15.0 «Enfoque», docs/diseno/enfoque-v3.md §5): el orden de los pasos por tipo de
 * negocio, «Tu agente aprende» (la web y los chats → ficha y preguntas frecuentes que la persona aprueba, sin cifras ni
 * datos de clientes inventados) y «Pruébalo y elige cómo atiende» (el agente queda atendiendo).
 */

beforeEach(function () {
    $this->ai = FakeAiGateway::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->api = "/api/w/{$this->ws->publicId()}/onboarding";
});

function onboardingWeb(): void
{
    $html = fn (string $title, string $body) => Http::response("<html><head><title>{$title}</title></head><body><main><h1>{$title}</h1><p>{$body}</p></main></body></html>", 200, ['Content-Type' => 'text/html']);
    Http::fake([
        'tienda.co/wp-sitemap.xml' => Http::response('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://tienda.co/</loc></url><url><loc>https://tienda.co/blog/colores-2026/</loc></url><url><loc>https://tienda.co/envios/</loc></url></urlset>', 200, ['Content-Type' => 'application/xml']),
        'tienda.co/envios/' => $html('Envíos', 'Hacemos envíos a todo Colombia. El envío cuesta $12.000 y llega en 3 días hábiles. Envío gratis en compras desde $150.000 a cualquier ciudad del país.'),
        'tienda.co/' => $html('Pinturas La 14', 'Pinturas La 14 vende pinturas, brochas y rodillos para tu casa en Manizales. Escríbenos al +57 300 555 1234 o a ventas@tienda.co y te asesoramos con el color.'),
        '*' => Http::response('', 404),
    ]);
}

function onboardingChat($test, string $in, string $out): void
{
    $test->inWs(function () use ($test, $in, $out) {
        $account = (string) DB::table('channel_accounts')->where('workspace_id', $test->ws->id)->where('channel', 'whatsapp')->value('id');
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Ana', 'phone' => '+57310'.random_int(1000000, 9999999)]);
        $conversation = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert(['id' => $conversation, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account,
            'status' => 'closed', 'created_at' => now()->subDays(3), 'updated_at' => now()]);
        foreach ([['in', $in, 'inbox', 'received'], ['out', $out, 'history', 'sent']] as $i => [$direction, $text, $source, $status]) {
            (new Message)->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $conversation, 'channel_account_id' => $account,
                'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => $source, 'status' => $status,
                'payload' => ['type' => 'text', 'text' => $text], 'created_at' => now()->subDays(3)->addMinutes($i)])->save();
        }
    });
}

function onboardingProposal(): array
{
    return [
        'ficha' => [
            'about' => 'Pinturas La 14 vende pinturas, brochas y rodillos para tu casa en Manizales.',
            'offer' => 'Pinturas para interiores desde $45.000 el galón.',                       // cifra que no está en ninguna parte
            'shipping' => 'Envíos a todo Colombia por $12.000; llegan en 3 días hábiles y son gratis desde $150.000.',
            'hours' => '',
            'contact' => 'Escríbenos al +57 300 555 1234 o a ventas@tienda.co.',                  // el contacto del negocio, en la web
            'payment_methods' => 'Recibimos Nequi y PSE.',
            'returns' => '',
        ],
        'preguntas_frecuentes' => [
            ['pregunta' => '¿Reciben Nequi?', 'respuesta' => 'Sí, recibimos Nequi y PSE.', 'fuente' => 'chats'],
            ['pregunta' => '¿Cuánto cuesta el envío?', 'respuesta' => 'Cuesta $12.000 y es gratis desde $150.000.', 'fuente' => 'web'],
            ['pregunta' => '¿Me pueden llamar?', 'respuesta' => 'Claro, te llamamos al 310 444 5566.', 'fuente' => 'chats'],   // el teléfono de un cliente
        ],
        'no_sabe' => ['¿Hacen cambios si el color no me gusta?'],
    ];
}

it('los pasos van por tipo de negocio y el agente no espera al canal', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json();
    $steps = collect($res['steps'])->keyBy('key');
    expect(array_column($res['steps'], 'key'))->toBe(['business', 'connect', 'channels', 'agent', 'try', 'strategies', 'done'])
        ->and($steps['agent'])->toMatchArray(['done' => false, 'available' => true, 'ai' => true, 'profile_filled' => 0, 'faqs' => 0, 'learn' => 'idle', 'has_site' => true])
        ->and($steps['agent']['templates'][0])->toMatchArray(['key' => 'seller', 'name' => 'Vendedor', 'recommended' => true])
        ->and($steps['try'])->toMatchArray(['done' => false, 'channel_connected' => true, 'whatsapp_number' => '573001234567'])
        ->and($steps['try']['practice'])->toHaveCount(3);

    // Servicios de salud: los canales antes que la web y la recepcionista primero; sin canal, el agente igual se prueba.
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->delete();
    $res = $this->actingAs($this->owner)->putJson($this->api, ['vertical' => 'health'])->assertOk()->json();
    $steps = collect($res['steps'])->keyBy('key');
    expect(array_column($res['steps'], 'key'))->toBe(['business', 'channels', 'connect', 'agent', 'try', 'strategies', 'done'])
        ->and($steps['agent']['templates'][0])->toMatchArray(['key' => 'receptionist', 'recommended' => true])
        ->and($steps['try'])->toMatchArray(['channel_connected' => false, 'whatsapp_number' => null])
        ->and($steps['try']['practice'][0])->toBe('¿Cuánto cuesta y qué incluye?');

    // Un paso guardado de antes («history») se lee como «connect».
    DB::table('workspace_onboarding')->where('workspace_id', $this->ws->id)->update(['current_step' => 'history']);
    expect($this->actingAs($this->owner)->getJson($this->api)->json('current_step'))->toBe('connect');
});

it('«Tu agente aprende» lee la web y los chats y propone la ficha y las preguntas sin inventar cifras ni datos de clientes', function () {
    onboardingWeb();
    onboardingChat($this, 'Hola, soy Ana, mi número es 3104445566, ¿reciben Nequi?', 'Sí, recibimos Nequi y PSE.');
    $this->ai->replyJson(onboardingProposal());

    $start = $this->actingAs($this->owner)->postJson("{$this->api}/agent/learn")->assertStatus(202)->json('learn');
    $learn = $this->actingAs($this->owner)->getJson("{$this->api}/agent/learn")->assertOk()->json('learn');
    expect($start['status'])->toBeIn(['running', 'ready'])
        ->and($learn['status'])->toBe('ready')
        ->and($learn['sources'])->toBe(['pages' => 2, 'chats' => 1])
        // La cifra que no está en la web ni en los chats no pasa; el contacto del negocio sí.
        ->and(array_keys($learn['profile']))->toBe(['about', 'shipping', 'contact', 'payment_methods'])
        ->and($learn['profile']['contact'])->toContain('ventas@tienda.co')
        ->and(array_column($learn['faqs'], 'question'))->toBe(['¿Reciben Nequi?', '¿Cuánto cuesta el envío?'])
        ->and($learn['faqs'][0]['source'])->toBe('chats')
        // Lo que no encontró queda como pregunta para después: lo que vende, el horario y lo que dijo que no sabe.
        ->and(array_column($learn['questions'], 'key'))->toBe(['offer', 'hours', null])
        ->and($learn['questions'][2]['text'])->toBe('¿Hacen cambios si el color no me gusta?');

    // Al modelo nunca le llega el teléfono ni el nombre del cliente; sí lo que respondió el negocio.
    $request = $this->ai->requests[0]['request'];
    $prompt = (string) $request->messages[0]['content'];
    expect($request->feature)->toBe('agent_setup')
        ->and($prompt)->not->toContain('3104445566')->toContain('[teléfono]')->toContain('Sí, recibimos Nequi y PSE.')
        ->and($prompt)->not->toContain('colores-2026');
    // Nada se guardó todavía.
    expect($this->inWs(fn () => AgentSettings::current($this->ws->id)->profileWords()))->toBe(0)
        ->and($this->inWs(fn () => KnowledgeSource::query()->count()))->toBe(0);
});

it('sin IA explica y deja lo que hay que responder a mano', function () {
    $this->ai->enabled = false;
    onboardingWeb();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/learn")->assertStatus(202);
    $learn = $this->actingAs($this->owner)->getJson("{$this->api}/agent/learn")->json('learn');
    expect($learn)->toMatchArray(['status' => 'unavailable', 'reason' => 'disabled', 'profile' => [], 'faqs' => []])
        ->and(array_column($learn['questions'], 'key'))->toBe(['about', 'offer', 'shipping', 'payment_methods', 'hours'])
        ->and(collect($this->actingAs($this->owner)->getJson($this->api)->json('steps'))->firstWhere('key', 'agent')['ai'])->toBeFalse();
});

it('guarda lo aprobado: la plantilla, la ficha, las preguntas frecuentes sin repetir y lo que no sabe para después', function () {
    $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'profile' => ['returns' => 'Cambios hasta 30 días.']]));
    $body = [
        'template' => 'receptionist',
        'profile' => ['about' => 'Pinturas La 14, en Manizales.', 'hours' => 'De lunes a sábado de 8 a 6.'],
        'faqs' => [['question' => '¿Reciben Nequi?', 'answer' => 'Sí, y también PSE.'], ['question' => '¿Reciben nequi', 'answer' => 'Repetida.']],
        'questions' => [['text' => '¿Qué vendes y desde qué precio?', 'key' => 'offer'], ['text' => '¿Hacen cambios si el color no me gusta?']],
    ];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", $body)->assertOk()->json();
    expect($res['result'])->toMatchArray(['template' => 'receptionist', 'profile' => 2, 'faqs' => 1, 'questions' => 2])
        ->and(collect($res['onboarding']['steps'])->firstWhere('key', 'agent')['done'])->toBeTrue();

    $settings = $this->inWs(fn () => AgentSettings::current($this->ws->id));
    expect($settings->profileTexts())->toMatchArray(['about' => 'Pinturas La 14, en Manizales.', 'hours' => 'De lunes a sábado de 8 a 6.', 'returns' => 'Cambios hasta 30 días.'])
        ->and($settings->personalityRules()['style'])->toBe('professional')
        ->and($settings->skillRules()['cart'])->toBeFalse()
        ->and($settings->instructions)->toContain('agendar la cita')
        ->and($this->inWs(fn () => KnowledgeSource::query()->where('kind', 'faq')->pluck('question')->all()))->toBe(['¿Reciben Nequi?'])
        ->and($this->inWs(fn () => AgentQuestion::query()->orderBy('target')->pluck('target', 'origin')->all()))->toBe(['setup' => 'profile:offer'])
        ->and($this->inWs(fn () => AgentQuestion::query()->where('origin', 'setup')->count()))->toBe(2)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'agent.setup_applied')->exists())->toBeTrue();

    // Las instrucciones que ya escribió la persona no se pisan y repetir no duplica.
    $this->inWs(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['instructions' => 'Mis reglas.']));
    $again = $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", $body)->assertOk()->json('result');
    expect($again)->toMatchArray(['faqs' => 0, 'questions' => 0])
        ->and($this->inWs(fn () => AgentSettings::current($this->ws->id)->instructions))->toBe('Mis reglas.');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", ['template' => 'pirata'])->assertUnprocessable()->assertJsonValidationErrors('template');
});

it('«Elige cómo atiende» deja el agente atendiendo, con permiso y en el plan', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'no_reply'])->assertOk()->json();
    expect($res['agent'])->toBe(['enabled' => true, 'mode' => 'auto', 'when' => 'no_reply', 'follow_up' => false])
        ->and(collect($res['onboarding']['steps'])->firstWhere('key', 'try')['done'])->toBeTrue()
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'agent.started')->exists())->toBeTrue();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'nunca'])->assertUnprocessable();

    // «Retomar a quien deja de responder» (0.73.0): los tiempos de fábrica; sin decir nada, no cambia lo que haya.
    expect($this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always', 'follow_up' => true])->assertOk()->json('agent.follow_up'))->toBeTrue()
        ->and($this->inWs(fn () => AgentSettings::current($this->ws->id)->followUpRules()))->toMatchArray(['enabled' => true, 'steps' => [4, 24, 72], 'team' => true])
        ->and($this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always'])->assertOk()->json('agent.follow_up'))->toBeTrue()
        ->and($this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always', 'follow_up' => false])->assertOk()->json('agent.follow_up'))->toBeFalse();

    // Marketing no administra la bandeja; quien solo ve no ve cómo va.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson("{$this->api}/agent/start", ['when' => 'always'])->assertForbidden();
    $this->actingAs($marketing)->postJson("{$this->api}/agent/learn")->assertForbidden();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/agent/learn")->assertForbidden();

    // Sin el agente en el plan, el paso lo dice y no se puede prender.
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);
    expect(collect($this->actingAs($this->owner)->getJson($this->api)->json('steps'))->firstWhere('key', 'agent')['available'])->toBeFalse();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/start", ['when' => 'always'])->assertForbidden();

    // Otro negocio no ve la propuesta de este.
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    expect($this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/onboarding/agent/learn")->json('learn'))->toBe(['status' => 'idle']);
});

it('guarda el borrador de lo que se escribe del negocio, por persona, y lo suelta al guardar', function () {
    $draft = ['template' => 'seller', 'profile' => ['about' => ['text' => 'Vendemos pinturas.', 'base' => ''], 'hours' => ['text' => '', 'base' => 'De 8 a 5']],
        'faq_off' => ['¿Hacen envíos?'], 'answers' => [['question' => '¿Reciben Nequi?', 'answer' => 'Sí.'], ['question' => '¿Abren domingos?', 'answer' => '']]];
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/draft", $draft)->assertNoContent();
    $saved = $this->actingAs($this->owner)->getJson("{$this->api}/agent/draft")->assertOk()->json('draft');
    expect($saved['template'])->toBe('seller')
        ->and($saved['profile']['about'])->toBe(['text' => 'Vendemos pinturas.', 'base' => null])
        ->and($saved['profile']['hours'])->toBe(['text' => '', 'base' => 'De 8 a 5'])
        ->and($saved['faq_off'])->toBe(['¿Hacen envíos?'])
        ->and($saved['answers'])->toBe([['question' => '¿Reciben Nequi?', 'answer' => 'Sí.']])
        // El borrador no es lo que sabe el agente.
        ->and($this->inWs(fn () => AgentSettings::current($this->ws->id)->profileTexts()['about'] ?? ''))->toBe('');

    // Otra persona del equipo no lo ve ni lo pierde.
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    expect($this->actingAs($admin)->getJson("{$this->api}/agent/draft")->assertOk()->json('draft'))->toBeNull();
    $this->actingAs($admin)->postJson("{$this->api}/agent/apply", ['profile' => ['offer' => 'Pinturas para interiores.']])->assertOk();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/draft")->json('draft.profile.about.text'))->toBe('Vendemos pinturas.');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/apply", ['profile' => ['about' => 'Vendemos pinturas.']])->assertOk();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/draft")->json('draft'))->toBeNull();

    // Un tema que no existe, o quien no administra la bandeja: no.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/draft", ['profile' => ['otro_tema' => ['text' => 'x']]])->assertUnprocessable();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->putJson("{$this->api}/agent/draft", [])->assertForbidden();
});
