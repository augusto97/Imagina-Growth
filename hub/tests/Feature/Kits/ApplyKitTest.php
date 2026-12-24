<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Actions\DeleteContactField;
use App\Domain\Contacts\Actions\SaveContactField;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\Parts\FieldsPart;
use App\Domain\Onboarding\Kits\Parts\KitPart;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * Aplicar un oficio (0.89.0, docs/diseno/se-mantiene-solo.md §5): agrega lo que falta y nada más, todo en borrador, apagado o por
 * aprobar. Aquí van el negocio nuevo, el que ya tiene de todo y aplicarlo dos veces.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->kitWorld();
});

it('un negocio nuevo queda con todo lo de su oficio, en borrador o apagado', function () {
    $this->channel();
    $result = $this->applyKit(self::DENTAL);

    expect($result['failed'])->toBe([])
        ->and(array_map(fn (array $d): int => $d['added'], $result['done']))->toMatchArray(['procedures' => 8, 'faqs' => 9, 'labels' => 6, 'fields' => 4, 'pipeline' => 1, 'flows' => 6, 'templates' => 4,
            'quick_replies' => 7, 'services' => 4, 'tests' => 6])
        ->and($result['done']['faqs']['asked'])->toBe(1);

    // El agente: todo en su borrador. Nadie lo prendió ni publicó nada, así que los chats no cambian.
    $draft = $this->agentDraft();
    expect($draft->personalityRules())->toMatchArray(['style' => 'warm', 'address' => 'tu', 'emojis' => 'few', 'length' => 'short'])
        ->and($draft->scope)->toBe('la clínica dental y sus tratamientos')
        ->and(array_column($draft->instructionSections(), 'key'))->toBe(['tono', 'ventas', 'limites', 'casos'])
        ->and($draft->skillRules())->toMatchArray(['cart' => false, 'loyalty' => false, 'booking' => true])
        ->and($draft->profileTexts())->toMatchArray(['contact' => self::DENTAL['direccion'], 'hours' => self::DENTAL['horario'], 'payment_methods' => self::DENTAL['pagos']])
        ->and($draft->profileTexts()['offer'])->toBe("Cómo es la primera cita: Es una valoración, dura media hora y entregan el plan\nPrecios desde: Limpieza desde 90 mil; Blanqueamiento desde 400 mil.")
        ->and($draft->organizeRules()['labels'])->toMatchArray(['enabled' => true])
        ->and($draft->organizeRules()['fields']['enabled'])->toBeTrue();
    $live = $this->agentLive();
    expect($live->enabled)->toBeFalse()->and($live->default_mode)->toBe('off')->and($live->personality)->toBeNull()->and($live->instructionSections())->toBe([])->and($live->profileTexts())->toBe([]);

    $this->inWs(function () {
        expect(AgentProcedure::query()->whereNotNull('published')->count())->toBe(0)
            ->and(AgentProcedure::query()->where('status', 'active')->count())->toBe(8)
            // Ninguna automatización corre, ninguna plantilla salió a Meta y nadie puede reservar todavía.
            ->and(Flow::query()->pluck('status')->unique()->all())->toBe([Flow::DRAFT])
            ->and(Flow::query()->whereNotNull('current_version_id')->orWhereNotNull('waiting_since')->count())->toBe(0)
            ->and(WaTemplate::query()->count())->toBe(0)
            ->and(Template::query()->whereNotNull('wa_template_id')->count())->toBe(0)
            ->and(BookingService::query()->pluck('active')->unique()->all())->toBe([false])
            ->and(BookingService::query()->whereNotNull('price')->count())->toBe(0)
            ->and(LeadPipeline::query()->sole()->stages[2]['label'])->toBe('Primera cita agendada')
            ->and(ContactField::query()->where('is_sensitive', true)->where('ai_fill', true)->count())->toBe(0);
    });
    Http::assertNothingSent();
});

it('los datos quedan puestos en las preguntas y en las respuestas rápidas, sin un solo corchete', function () {
    $this->applyKit(self::DENTAL);
    $this->inWs(function () {
        expect(KnowledgeSource::query()->where('question', '¿Cuánto cuesta una limpieza?')->value('body'))
            ->toBe('Estos son los precios desde: Limpieza desde 90 mil; Blanqueamiento desde 400 mil. Si hace tiempo no te haces una limpieza, primero te revisan para confirmar qué necesitas.')
            ->and(QuickReply::query()->where('shortcut', 'llegar')->value('body'))->toBe('Nos encuentras aquí: Calle 10 número 20, al lado del parque. Atendemos así: Lunes a viernes, mañana y tarde.');
        $texts = [...KnowledgeSource::query()->pluck('body')->all(), ...QuickReply::query()->pluck('body')->all(), ...AgentProcedure::query()->get()->flatMap(fn ($p) => [$p->trigger, $p->steps, $p->cautions, $p->handoff])->all(),
            ...array_column($this->agentDraft()->instructionSections(), 'body'), ...array_values($this->agentDraft()->profileTexts())];
        expect(array_filter($texts, fn ($t) => UnfilledBlanks::in((string) $t) !== []))->toBe([]);
    });
});

it('lo que se deja vacío no se inventa: queda preguntado y lo que lo necesita espera', function () {
    $result = $this->applyKit(['direccion' => self::DENTAL['direccion']]);

    expect($result['done']['faqs'])->toMatchArray(['asked' => 1])->and($result['done']['faqs']['waiting'])->toBeGreaterThan(2)
        ->and($result['done']['quick_replies']['waiting'])->toBeGreaterThan(2);
    $this->inWs(function () {
        expect(KnowledgeSource::query()->where('body', 'like', '%[%')->count())->toBe(0)
            ->and(QuickReply::query()->where('body', 'like', '%[%')->count())->toBe(0)
            ->and(KnowledgeSource::query()->where('question', '¿Cuánto cuesta una limpieza?')->exists())->toBeFalse();
        // Seis datos vacíos y la pregunta que solo sabe el dueño: con para qué sirve cada una.
        $pending = AgentQuestion::query()->where('status', 'pending')->get();
        expect($pending)->toHaveCount(7)->and($pending->where('target', 'profile:contact'))->toHaveCount(0)
            ->and($pending->firstWhere('question', '¿Qué tratamientos haces y desde qué precio?')?->target)->toBe('profile:offer')
            ->and($pending->firstWhere('question', '¿Qué tratamientos haces y desde qué precio?')?->context['why'])->toBe('Con este dato responde «¿Cuánto cuesta una limpieza?».')
            ->and($pending->firstWhere('question', '¿Atienden niños?')?->target)->toBe('faq');
    });
    expect($this->agentDraft()->profileTexts())->toBe(['contact' => self::DENTAL['direccion']]);
});

it('aplicarlo dos veces no repite nada', function () {
    $this->applyKit(self::DENTAL);
    $before = $this->census();
    $again = $this->applyKit(self::DENTAL);

    expect($this->census())->toBe($before)
        ->and(array_sum(array_map(fn (array $d): int => $d['added'] + $d['updated'] + $d['asked'], $again['done'])))->toBe(0)
        ->and($again['failed'])->toBe([])
        ->and($this->inWs(fn () => BusinessKit::query()->count()))->toBe(1);
    foreach ($this->previewKit()['parts'] as $part) {
        expect(array_diff(array_column($part['items'], 'state'), ['have', 'asked']))->toBe([], $part['key']);
    }
});

it('a un negocio que ya tiene de todo no le cambia ni una letra', function () {
    $this->inWs(function () {
        $agent = AgentSettings::current($this->ws->id);
        $agent->fill(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'scope' => 'solo ortodoncia', 'personality' => ['style' => 'direct', 'address' => 'usted'], 'skills' => ['cart' => true],
            'instruction_sections' => [['key' => 'reglas', 'title' => 'Lo que NO hace', 'body' => 'Nunca hables de política.'], ['key' => 'tono', 'title' => 'Mi forma de hablar', 'body' => 'Habla como paisa.']],
            'profile' => ['contact' => 'Carrera 7', 'payment_methods' => 'Solo efectivo', 'offer' => 'Hacemos ortodoncia', 'hours' => 'De 8 a 5', 'returns' => 'No se devuelve dinero', 'other' => 'Nada de seguros'],
            'organize' => ['labels' => ['enabled' => false, 'list' => [['name' => 'URGENCIAS', 'when' => 'Cuando yo diga'], ['name' => 'brackets', 'when' => '']]]]])->save();
        app(SaveAgentProcedure::class)->create($this->ws, ['name' => 'Dolor o Urgencia', 'trigger' => 'Alguien con dolor', 'steps' => 'Llámalo ya', 'status' => 'off'], 'own', $this->owner->id);
        app(SaveKnowledgeSource::class)->create($this->ws, 'faq', ['question' => 'Atienden niños', 'body' => 'Sí, desde los tres años'], null, $this->owner->id);
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'seguro_o_convenio', 'label' => 'SEGURO O CONVENIO', 'type' => 'text', 'position' => 0]);
        QuickReply::query()->create(['workspace_id' => $this->ws->id, 'shortcut' => 'pagos', 'title' => 'Cómo pagar', 'body' => 'Mi texto']);
        BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Limpieza Dental', 'slug' => 'limpieza', 'duration_min' => 90, 'price' => 120000, 'active' => true]);
        LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Mi embudo', 'is_default' => true, 'stages' => [['key' => 'new', 'label' => 'Escribió', 'kind' => 'open'], ['key' => 'won', 'label' => 'Vino', 'kind' => 'won'], ['key' => 'lost', 'label' => 'No vino', 'kind' => 'lost']]]);
    });
    $before = $this->inWs(fn () => [KnowledgeSource::query()->get()->toArray(), ContactField::query()->get()->toArray(), QuickReply::query()->get()->toArray(), BookingService::query()->get()->toArray(), LeadPipeline::query()->get()->toArray(),
        AgentProcedure::query()->get()->toArray()]);
    $live = collect($this->agentLive()->getAttributes())->except(['draft', 'updated_at', 'updated_by'])->all();

    // Lo dice antes: qué ya tiene y qué se agrega.
    expect($this->states('agent'))->toMatchArray(['Cómo habla' => 'have', 'De qué temas habla' => 'have', 'Lo que no usa' => 'have', 'Lo que no hace' => 'have', 'Casos especiales' => 'new'])
        ->and($this->states('labels'))->toMatchArray(['URGENCIAS' => 'have', 'Estética dental' => 'new'])
        ->and($this->states('procedures')['Dolor o urgencia'])->toBe('have')
        ->and($this->states('fields')['Seguro o convenio'])->toBe('have')
        ->and($this->states('services')['Limpieza dental'])->toBe('have')
        ->and($this->states('quick_replies')['Formas de pago'])->toBe('have')
        ->and($this->states('faqs')['¿Atienden niños?'])->toBe('have')
        ->and($this->states('pipeline'))->toBe(['Pacientes' => 'have']);

    $this->applyKit();

    $after = $this->inWs(fn () => [KnowledgeSource::query()->get()->toArray(), ContactField::query()->get()->toArray(), QuickReply::query()->get()->toArray(), BookingService::query()->get()->toArray(), LeadPipeline::query()->get()->toArray(),
        AgentProcedure::query()->get()->toArray()]);
    foreach ($before as $i => $rows) {
        foreach ($rows as $row) {
            expect(collect($after[$i])->firstWhere('id', $row['id']))->toBe($row);
        }
    }
    // Con el agente ya atendiendo, los chats siguen exactamente igual: lo nuevo espera en el borrador.
    expect(collect($this->agentLive()->getAttributes())->except(['draft', 'updated_at', 'updated_by'])->all())->toBe($live);
    $draft = $this->agentDraft();
    expect($draft->scope)->toBe('solo ortodoncia')->and($draft->personality)->toBe(['style' => 'direct', 'address' => 'usted'])
        ->and($draft->profileTexts())->toBe($this->agentLive()->profileTexts())
        ->and(array_slice(array_column($draft->instructionSections(), 'title'), 0, 2))->toBe(['Lo que NO hace', 'Mi forma de hablar'])
        ->and($draft->organizeRules()['labels']['enabled'])->toBeFalse()
        ->and(array_slice(array_column($draft->organizeRules()['labels']['list'], 'name'), 0, 2))->toBe(['URGENCIAS', 'brackets']);
    // Y no le pregunta lo que su ficha ya dice.
    expect($this->inWs(fn () => AgentQuestion::query()->where('kind', 'profile')->count()))->toBe(0);
});

it('una situación que ya tiene de las plantillas del estudio no se repite con otro nombre', function () {
    $this->inWs(function () {
        $save = app(SaveAgentProcedure::class);
        $save->update($this->ws, $save->fromTemplate($this->ws, 'agendar', $this->owner->id), ['steps' => 'Ofrece los horarios del día que pidió.', 'status' => 'active'], $this->owner->id);
        // La de urgencias la dejó a medias: apagada y con sus [corchetes]. El agente no la usa, así que la del oficio sí entra.
        $save->fromTemplate($this->ws, 'urgencias', $this->owner->id);
    });
    $items = collect(collect($this->previewKit()['parts'])->firstWhere('key', 'procedures')['items'])->keyBy('key');
    expect($items['agendar_valoracion'])->toMatchArray(['state' => 'have', 'reason' => 'Ya tienes «Agendar una cita» para lo mismo y se queda la tuya. Esta es la del oficio, por si quieres sumarle algo.'])
        ->and($items['urgencia_dental'])->toMatchArray(['state' => 'new', 'reason' => null]);

    expect($this->applyKit()['done']['procedures']['added'])->toBe(7);
    $active = $this->inWs(fn () => AgentProcedure::query()->where('status', 'active')->pluck('key')->all());
    expect($active)->toHaveCount(8)->toContain('agendar')->and(in_array('agendar_valoracion', $active, true))->toBeFalse();
});

it('con el agente ya atendiendo, las respuestas quedan por aprobar y no entran solas', function () {
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto'])->save());
    expect(collect($this->previewKit()['parts'])->firstWhere('key', 'faqs')['notice'])->toContain('Por revisar');
    $this->applyKit(self::DENTAL);
    $this->inWs(function () {
        expect(KnowledgeSource::query()->count())->toBe(0);
        $confirm = AgentQuestion::query()->where('kind', 'confirm')->get();
        expect($confirm)->toHaveCount(9)->and($confirm->pluck('status')->unique()->all())->toBe(['pending'])
            ->and($confirm->firstWhere('question', '¿Puedo pagar en cuotas?')->proposed_answer)->toStartWith('Puedes pagar así: Efectivo, tarjeta y transferencia.');
    });
    expect($this->states('faqs')['¿Puedo pagar en cuotas?'])->toBe('asked');
    $before = $this->census();
    $this->applyKit(self::DENTAL);
    expect($this->census())->toBe($before);
});

it('una etiqueta que el equipo ya usa se deja como la escribe', function () {
    $this->inWs(function () {
        $contact = strtoupper((string) Str::ulid());
        DB::table('contacts')->insert(['id' => $contact, 'workspace_id' => $this->ws->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $this->channel(), 'status' => 'open',
            'labels' => json_encode(['BRACKETS']), 'created_at' => now(), 'updated_at' => now()]);
    });
    $this->applyKit();
    expect(array_column($this->agentDraft()->organizeRules()['labels']['list'], 'name'))->toContain('BRACKETS')->not->toContain('Brackets');
});

it('respeta los topes: agrega lo que cabe y dice cuál es', function () {
    $list = array_map(fn (int $i): array => ['name' => 'Etiqueta '.chr(64 + $i), 'when' => 'x'], range(1, ChatOrganizing::LABELS_MAX - 2));
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'organize' => ['labels' => ['enabled' => true, 'list' => $list]]])->save());
    config(['igr-ai.tests.max_saved' => 2]);

    $labels = collect(collect($this->previewKit()['parts'])->firstWhere('key', 'labels')['items']);
    expect($labels->pluck('state')->countBy()->all())->toBe(['new' => 2, 'full' => 4])->and($labels->firstWhere('state', 'full')['reason'])->toBe('No cabe: el agente usa hasta 20 etiquetas.');
    $result = $this->applyKit();
    expect($result['failed'])->toBe([])->and($result['done']['labels']['added'])->toBe(2)->and($result['done']['tests']['added'])->toBe(2)
        ->and($this->inWs(fn () => AgentTestCase::query()->count()))->toBe(2)
        ->and($this->agentDraft()->organizeRules()['labels']['list'])->toHaveCount(ChatOrganizing::LABELS_MAX);
});

it('solo aplica las partes elegidas, y los datos siempre', function () {
    $this->applyKit(self::DENTAL, ['labels', 'quick_replies']);
    expect($this->census())->toMatchArray(['labels' => 6, 'quick_replies' => 7, 'procedures' => 0, 'faqs' => 0, 'flows' => 0, 'templates' => 0, 'services' => 0, 'pipelines' => 0, 'fields' => 0, 'tests' => 0, 'sections' => 0])
        ->and($this->agentDraft()->profileTexts())->toHaveKeys(['offer', 'contact', 'hours']);
});

it('un embudo que ya tiene personas no se cambia sin pedirlo', function () {
    $stages = fn (): array => $this->inWs(fn (): array => array_column(LeadPipeline::query()->sole()->stages, 'label'));
    $part = fn (): array => collect($this->previewKit()['parts'])->firstWhere('key', 'pipeline');
    $this->inWs(fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Pacientes', 'is_default' => true, 'stages' => VerticalCatalog::stages('health')]));
    // Vacío y de fábrica: viene elegido.
    expect($part())->toMatchArray(['optional' => false, 'notice' => null]);

    $this->inWs(function () {
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001112233']);
        Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'pipeline_id' => LeadPipeline::query()->sole()->id, 'stage' => 'contacted', 'origin' => 'manual']);
    });
    $before = $stages();
    expect($part()['optional'])->toBeTrue()->and($part()['notice'])->toBe('Tu embudo ya tiene personas. Si eliges esta parte, cambian los nombres de las etapas y cada persona sigue en la suya.')
        ->and(collect($this->previewKit()['parts'])->where('optional', true)->pluck('key')->all())->toBe(['pipeline']);

    $result = $this->applyKit(self::DENTAL);
    expect($result['done'])->not->toHaveKey('pipeline')->and($stages())->toBe($before);

    // Si la persona la marca, sí.
    expect($this->applyKit([], ['pipeline'])['done']['pipeline']['added'])->toBe(1)->and($stages()[1])->toBe('Conversando')
        ->and($this->inWs(fn () => Lead::query()->sole()->stage))->toBe('contacted')->and($part())->toMatchArray(['optional' => false, 'notice' => null]);
});

it('si una parte falla, las demás quedan y se dice cuál faltó', function () {
    $this->app->bind(FieldsPart::class, fn () => new class(app(SaveContactField::class), app(DeleteContactField::class)) extends KitPart
    {
        public function __construct(private readonly SaveContactField $save) {}

        public function key(): string
        {
            return 'fields';
        }

        public function items(KitRun $run): array
        {
            return [];
        }

        public function apply(KitRun $run): array
        {
            $this->save->handle($run->workspace->id, ['label' => 'A medias', 'type' => 'text'], null, null);
            $run->ledger->put('fields', 'x', 'fields', 'x', 'x');
            throw new RuntimeException('se cayó');
        }

        public function undo(KitRun $run, array $entries): array
        {
            return [];
        }
    });
    $result = $this->applyKit(self::DENTAL);
    expect($result['failed'])->toHaveCount(1)->and($result['failed'][0]['part'])->toBe('fields')->and($result['failed'][0]['message'])->toContain('lo demás quedó listo')
        ->and($this->census())->toMatchArray(['fields' => 0, 'labels' => 6, 'flows' => 6, 'tests' => 6]);
    // De la que falló no queda nada anotado: al volver a intentarlo, entra completa.
    expect(array_column($this->inWs(fn () => BusinessKit::query()->sole()->created), 'part'))->not->toContain('fields');
    $this->app->forgetInstance(FieldsPart::class);
    $this->app->offsetUnset(FieldsPart::class);
    expect($this->applyKit(self::DENTAL)['done']['fields']['added'])->toBe(4);
});
