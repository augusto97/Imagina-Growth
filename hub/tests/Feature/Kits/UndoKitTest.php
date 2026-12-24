<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * «Deshacer» un oficio (0.89.0, docs/diseno/se-mantiene-solo.md §5.1): quita lo que agregó y nadie tocó, durante 7 días, y nada
 * más. Lo que alguien cambió, activó o ya se usa se queda.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->kitWorld();
});

it('un negocio nuevo queda como estaba antes de aplicarlo', function () {
    $before = $this->census();
    $this->applyKit(self::DENTAL);
    expect($this->census())->not->toBe($before);

    $result = $this->undoKit();
    expect($result['failed'])->toBe([])->and($result['kept'])->toBe([])->and($this->census())->toBe($before);
    $draft = $this->agentDraft();
    expect($draft->scope)->toBeNull()->and($draft->skills)->toBeNull()->and($draft->organizeRules()['labels']['enabled'])->toBeFalse()->and($draft->organizeRules()['fields']['enabled'])->toBeFalse()
        ->and($this->inWs(fn () => AgentConfig::changes($this->ws->id)))->toBe([]);
    // Se guarda qué oficio fue y los datos que escribió, para no volver a preguntárselos.
    $row = $this->inWs(fn () => BusinessKit::query()->sole());
    expect($row->undone_at)->not->toBeNull()->and($row->created)->toBe([])->and($row->before())->toBe([])->and($row->values()['direccion'])->toBe(self::DENTAL['direccion']);
    expect(collect($this->previewKit()['blanks'])->firstWhere('key', 'direccion'))->toMatchArray(['value' => self::DENTAL['direccion'], 'source' => 'typed'])
        ->and($this->previewKit()['applied'])->toBeNull();
});

it('lo que ya tenía el negocio vuelve a quedar igual, sin perder una letra', function () {
    $this->inWs(function () {
        AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'profile' => ['offer' => 'Hacemos ortodoncia y limpieza', 'other' => "Atendemos mascotas no\nSomos tres"], 'scope' => 'ortodoncia',
            'organize' => ['labels' => ['enabled' => true, 'list' => [['name' => 'VIP', 'when' => 'Siempre compra']]]]])->save();
        // El embudo de fábrica de su tipo de negocio, sin cambios: el oficio lo mejora y deshacer lo devuelve.
        LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Pacientes', 'is_default' => true, 'stages' => VerticalCatalog::stages('health')]);
    });
    $profile = $this->agentDraft()->profileTexts();
    $labels = $this->agentDraft()->organizeRules()['labels'];
    $this->applyKit(self::DENTAL);
    expect($this->agentDraft()->profileTexts()['offer'])->toStartWith("Hacemos ortodoncia y limpieza\nCómo es la primera cita: ")
        ->and($this->agentDraft()->profileTexts()['other'])->toBe("Atendemos mascotas no\nSomos tres\n".self::DENTAL['seguros'])
        ->and($this->inWs(fn () => LeadPipeline::query()->sole()->stages[1]['label']))->toBe('Conversando');

    expect($this->undoKit()['kept'])->toBe([])->and($this->agentDraft()->profileTexts())->toBe($profile)->and($this->agentDraft()->organizeRules()['labels'])->toBe($labels)
        ->and($this->agentDraft()->scope)->toBe('ortodoncia')
        ->and($this->inWs(fn () => LeadPipeline::query()->sole()->stages))->toBe(VerticalCatalog::stages('health'));
});

it('se queda lo que alguien cambió, prendió o ya se usa, y dice cuál es', function () {
    $this->applyKit(self::DENTAL);
    $this->inWs(function () {
        app(SaveAgentProcedure::class)->update($this->ws, AgentProcedure::query()->where('key', 'urgencia_dental')->sole(), ['steps' => 'Llama tú a la persona.'], $this->owner->id);
        KnowledgeSource::query()->where('question', '¿Puedo pagar en cuotas?')->sole()->forceFill(['body' => 'Sí, hasta en tres.'])->save();
        QuickReply::query()->where('shortcut', 'plan')->sole()->forceFill(['body' => 'Mi versión'])->save();
        BookingService::query()->where('name', 'Limpieza dental')->sole()->forceFill(['price' => 90000, 'active' => true])->save();
        $field = ContactField::query()->where('label', 'La cita es para')->sole();
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001112233', 'custom_attributes' => [$field->key => 'Quien escribe']]);
        Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'pipeline_id' => LeadPipeline::query()->sole()->id, 'stage' => 'proposal', 'origin' => 'manual']);
        Flow::query()->where('template_key', 'service_lead')->sole()->forceFill(['name' => 'Mi respuesta al instante'])->save();
        Template::query()->where('library_key', 'wa_gal_news')->sole()->forceFill(['body_text' => 'Mis novedades'])->save();
        $agent = AgentSettings::current($this->ws->id);
        $edited = AgentConfig::overlay($agent);
        $edited->instruction_sections = array_map(fn (array $s): array => $s['key'] === 'limites' ? ['body' => $s['body']."\nNo atendemos los domingos."] + $s : $s, $edited->instructionSections());
        AgentConfig::storeDraft($agent, $edited, $this->owner->id);
        $agent->save();
    });
    $result = $this->undoKit();

    expect($result['kept'])->toEqualCanonicalizing(['Dolor o urgencia', '¿Puedo pagar en cuotas?', 'Seguimiento del plan', 'Limpieza dental', 'La cita es para', 'Pacientes', 'Mi respuesta al instante', 'Novedad', 'Lo que no hace'])
        ->and($this->census())->toMatchArray(['procedures' => 1, 'faqs' => 1, 'quick_replies' => 1, 'services' => 1, 'fields' => 1, 'pipelines' => 1, 'flows' => 1, 'sections' => 1, 'labels' => 0, 'tests' => 0]);
    $this->inWs(function () {
        // La automatización que se queda conserva sus plantillas.
        $flow = Flow::query()->sole();
        $graph = json_encode($flow->draftVersion()->graph);
        expect(Template::query()->pluck('library_key')->filter(fn ($k) => $k !== 'wa_gal_news')->every(fn ($k) => str_contains($graph, $k) || str_contains($graph, Template::query()->where('library_key', $k)->sole()->publicId())))->toBeTrue()
            ->and(KnowledgeSource::query()->sole()->body)->toBe('Sí, hasta en tres.')
            ->and(BookingService::query()->sole()->active)->toBeTrue();
    });
});

it('después de publicar, los chats siguen igual hasta volver a publicar', function () {
    $this->applyKit(self::DENTAL);
    $this->inWs(fn () => app(AgentConfig::class)->publish($this->ws, $this->owner->id));
    $live = $this->agentLive();
    expect($live->scope)->toBe('la clínica dental y sus tratamientos');
    $this->undoKit();

    expect($this->agentLive()->scope)->toBe('la clínica dental y sus tratamientos')->and($this->agentLive()->profileTexts())->toBe($live->profileTexts())
        ->and($this->agentDraft()->scope)->toBeNull()->and($this->agentDraft()->profileTexts())->toBe([])
        ->and($this->inWs(fn () => AgentProcedure::query()->pluck('pending_delete')->unique()->all()))->toBe([true]);
});

it('si ya se había publicado, deshacerlo y volver a aplicarlo lo deja todo de vuelta', function () {
    $publish = fn () => $this->inWs(fn () => app(AgentConfig::class)->publish($this->ws->fresh(), $this->owner->id));
    $keys = fn (): array => $this->inWs(fn () => AgentProcedure::query()->where('pending_delete', false)->orderBy('position')->pluck('key')->all());
    $this->applyKit(self::DENTAL);
    $publish();
    $all = $keys();
    // Una la quitó una persona desde el estudio: espera a que publiquen para irse, y para el oficio ya no está.
    $this->inWs(fn () => app(SaveAgentProcedure::class)->delete($this->ws, AgentProcedure::query()->where('key', 'brackets')->sole(), $this->owner->id));
    expect($this->states('procedures')['Interés en brackets o alineadores'])->toBe('gone');

    expect($this->undoKit()['kept'])->toBe([])->and($keys())->toBe([])->and(array_unique($this->states('procedures')))->toBe(['Agendar la primera cita' => 'new']);

    expect($this->applyKit(self::DENTAL))->toMatchArray(['failed' => []])->and($keys())->toBe($all);
    $publish();
    expect($this->inWs(fn () => AgentProcedure::query()->where('status', 'active')->whereNotNull('published')->pluck('key')->all()))->toHaveCount(8);
});

it('solo se puede durante 7 días, y una sola vez', function () {
    expect(fn () => $this->undoKit())->toThrow(ValidationException::class, 'no hay nada que deshacer');
    $this->applyKit(self::DENTAL);
    $before = $this->census();
    $this->travel(7)->days();
    $this->travel(1)->minutes();
    expect($this->previewKit()['applied']['can_undo'])->toBeFalse()
        ->and(fn () => $this->undoKit())->toThrow(ValidationException::class, 'Ya pasaron los 7 días');
    expect($this->census())->toBe($before);

    // Aplicarlo otra vez vuelve a dar los días.
    $this->applyKit(self::DENTAL);
    expect($this->previewKit()['applied']['can_undo'])->toBeTrue();
    $this->undoKit();
    expect(fn () => $this->undoKit())->toThrow(ValidationException::class, 'no hay nada que deshacer');
});

it('después de deshacer se puede volver a aplicar completo', function () {
    $this->applyKit(self::DENTAL);
    $full = $this->census();
    $this->undoKit();
    $this->applyKit(self::DENTAL);
    expect($this->census())->toBe($full)->and($this->inWs(fn () => BusinessKit::query()->count()))->toBe(2);
});

it('una pregunta que el dueño ya respondió se queda con su respuesta', function () {
    $this->applyKit();
    $this->inWs(fn () => AgentQuestion::query()->where('question_hash', AgentLessons::hash('¿Atienden niños?'))->sole()->forceFill(['status' => 'answered', 'answer' => 'Desde los tres años'])->save());
    $this->undoKit();
    expect($this->inWs(fn () => AgentQuestion::query()->get()->pluck('status', 'question')->all()))->toBe(['¿Atienden niños?' => 'answered']);
});

it('con otro oficio encima, cada uno deshace solo lo suyo', function () {
    $raw = json_decode((string) file_get_contents(resource_path('kits/clinica_dental.json')), true);
    $raw['name'] = 'Otro consultorio';
    $raw['agent']['scope'] = 'el otro consultorio';
    $raw['labels'][] = ['name' => 'Convenio', 'when' => 'Llega por un convenio con su empresa.'];
    $raw['procedures'] = [['key' => 'cosa_nueva', 'name' => 'Una situación nueva'] + $raw['procedures'][0]];
    $other = KitCatalog::fromArray('otro_consultorio', $raw, 'CO');

    $this->applyKit(self::DENTAL);
    $first = $this->census();
    expect($this->previewKit($other)['other'])->toMatchArray(['kit' => 'clinica_dental', 'can_undo' => true]);
    $result = $this->applyKit([], null, $other);
    expect($result['done']['labels']['added'])->toBe(1)->and($result['done']['procedures']['added'])->toBe(1)->and($result['done']['faqs'])->toMatchArray(['added' => 0, 'asked' => 0])
        ->and($this->agentDraft()->scope)->toBe('la clínica dental y sus tratamientos');

    $this->undoKit($other);
    expect($this->census())->toBe($first);
    $this->undoKit();
    expect($this->census()['labels'])->toBe(0)->and($this->census()['procedures'])->toBe(0);
});
