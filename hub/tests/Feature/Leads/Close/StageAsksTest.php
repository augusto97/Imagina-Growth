<?php

require_once __DIR__.'/../LeadsHelpers.php';

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Los datos que pide cada etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3): a quien mueve la tarjeta le sale lo que falta, ya escrito
 * con lo que dijo el cliente. Solo frena a las personas, nadie se queda trabado y a quien no prende nada no le cambia el embudo.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    Http::fake();
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->pipeline = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $this->ask = fn (array $stages) => $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/asks", ['stages' => $stages]);
    $this->move = fn (Lead $lead, string $to, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => $to] + $more);
    $this->field = fn (array $attrs) => leadsRun($this, fn () => ContactField::query()->create($attrs + ['workspace_id' => $this->ws->id, 'type' => 'text', 'source' => 'manual', 'position' => 1]));
});

/** @return array<string, mixed> la ficha, con lo que leyó la IA */
function asksBrief(array $fields, string $by = 'ai'): array
{
    return array_map(fn (array $f) => ['value' => $f[0], 'quote' => $f[1] ?? null, 'by' => $by, 'at' => now()->toIso8601String()], $fields);
}

it('sin prender nada, mover sigue igual', function () {
    $lead = leadsRow($this);
    ($this->move)($lead, 'proposal')->assertOk()->assertJsonPath('stage', 'proposal');
    $card = collect($this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->assertOk()->json('columns'))->firstWhere('key', 'proposal');
    expect($card['leads'][0]['missing'])->toBe([])->and($this->pipeline->refresh()->stage_rules)->toBeNull();
});

it('a la persona le sale lo que falta y nada se guarda hasta que confirma', function () {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'service', 'must' => true], ['field' => 'city', 'must' => false]]])->assertOk();
    $lead = leadsRow($this, ['service' => 'Diseño del logo']);

    $res = ($this->move)($lead, 'proposal')->assertStatus(422);
    expect($res->json('message'))->toBe('Para pasar a «Propuesta» falta: Valor.')
        ->and($res->json('asks.stage'))->toBe('proposal')->and($res->json('asks.label'))->toBe('Propuesta')
        ->and(array_column($res->json('asks.fields'), 'key'))->toBe(['value'])
        ->and($res->json('asks.fields.0'))->toMatchArray(['label' => 'Valor', 'type' => 'money', 'must' => true, 'value' => null, 'quote' => null]);
    expect($lead->refresh()->stage)->toBe('new');

    // Falta lo mismo si confirma sin escribirlo.
    ($this->move)($lead, 'proposal', ['fill' => ['value' => null]])->assertStatus(422)->assertJsonPath('asks.fields.0.key', 'value');

    ($this->move)($lead, 'proposal', ['fill' => ['value' => 350000]])->assertOk()->assertJsonPath('stage', 'proposal')->assertJsonPath('value', '350000.00')->assertJsonPath('missing', []);
    $done = leadsActivities($this, $lead)->last();
    expect($done->kind)->toBe('stage')->and($done->data['filled'])->toBe(['Valor'])->and($done->data)->not->toHaveKey('without');
});

it('lo que es «por si lo sabes» se pregunta una vez y no frena', function () {
    ($this->ask)(['proposal' => [['field' => 'city', 'must' => false]]])->assertOk();
    $contact = leadsContact($this, ['email' => 'sin@ciudad.co', 'city' => null]);
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'form']));

    ($this->move)($lead, 'proposal')->assertStatus(422)->assertJsonPath('asks.fields.0.must', false)->assertJsonPath('message', 'Antes de pasar a «Propuesta», completa lo que sepas: Ciudad.');
    ($this->move)($lead, 'proposal', ['fill' => []])->assertOk()->assertJsonPath('stage', 'proposal')->assertJsonPath('missing', []);
});

it('viene escrito con lo que dijo el cliente y su frase; al confirmarlo queda de la persona', function () {
    ($this->ask)(['proposal' => [['field' => 'budget', 'must' => true], ['field' => 'value', 'must' => true], ['field' => 'service', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['budget' => ['2 millones', 'tengo 2 millones para eso'], 'need' => ['pintar la fachada', 'necesito pintar la fachada']])]);

    $fields = collect(($this->move)($lead, 'proposal')->assertStatus(422)->json('asks.fields'))->keyBy('key');
    expect($fields['budget'])->toMatchArray(['value' => '2 millones', 'quote' => 'tengo 2 millones para eso', 'from' => 'customer'])
        ->and($fields['value'])->toMatchArray(['value' => '2000000.00', 'quote' => 'tengo 2 millones para eso', 'from' => 'customer'])
        ->and($fields['service'])->toMatchArray(['value' => 'pintar la fachada', 'quote' => 'necesito pintar la fachada', 'from' => 'customer']);

    ($this->move)($lead, 'proposal', ['fill' => ['budget' => '2 millones', 'value' => '2000000', 'service' => 'Pintar la fachada']])->assertOk()
        ->assertJsonPath('brief.budget.by', 'user')->assertJsonPath('brief.budget.quote', 'tengo 2 millones para eso')->assertJsonPath('service', 'Pintar la fachada');
    // Ya confirmado, la etapa siguiente no lo vuelve a pedir.
    ($this->ask)(['qualified' => [['field' => 'budget', 'must' => true]]])->assertOk();
    ($this->move)($lead, 'new')->assertOk();
    ($this->move)($lead, 'qualified')->assertOk();
});

it('con la misma hoja abierta en dos equipos, confirmar lo propuesto no pisa lo que otra persona ya escribió', function () {
    ($this->field)(['key' => 'medidas', 'label' => 'Medidas']);
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'need', 'must' => true], ['field' => 'custom.medidas', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['budget' => ['2 millones', 'tengo 2 millones'], 'need' => ['pintar la casa', 'quiero pintar la casa']])]);
    $values = fn () => [$lead->refresh()->value_ws, $lead->brief['need']['value'], leadsRun($this, fn () => Contact::query()->findOrFail($lead->contact_id))->custom_attributes['medidas'] ?? null];

    ($this->move)($lead, 'proposal', ['fill' => ['value' => 3000000, 'need' => 'pintar la fachada', 'custom' => ['medidas' => '40 m2']]])->assertOk();
    // La otra solo confirmó lo que le salió escrito.
    ($this->move)($lead, 'proposal', ['fill' => ['value' => 2000000, 'need' => 'pintar la casa', 'custom' => ['medidas' => '20 m2'], 'offered' => ['value', 'need', 'custom.medidas']]])->assertOk()->assertJsonPath('value', '3000000.00');
    expect($values())->toBe(['3000000.00', 'pintar la fachada', '40 m2']);
    // Lo que alguien sí escribe cambia, como en la ficha.
    ($this->move)($lead, 'proposal', ['fill' => ['value' => 2500000, 'need' => 'pintar la casa', 'offered' => ['need']]])->assertOk();
    expect($values())->toBe(['2500000.00', 'pintar la fachada', '40 m2']);
});

it('un rango nunca se vuelve un valor: se muestra la frase y lo escribe la persona', function (string $budget, string $quote) {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['budget' => [$budget, $quote]])]);
    ($this->move)($lead, 'proposal')->assertStatus(422)->assertJsonPath('asks.fields.0.value', null)->assertJsonPath('asks.fields.0.quote', $quote);
})->with([
    ['3 palos', 'tengo entre 2 y 3 palos'],
    ['entre 2 y 3 palos', 'tengo entre 2 y 3 palos'],
    ['200 a 300 mil', 'unos 200 a 300 mil'],
    ['200', 'por ahí 200'],
]);

it('si ya hay una cotización, el valor es su total', function () {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['budget' => ['2 millones', 'tengo 2 millones']])]);
    leadsRun($this, function () use ($lead) {
        $quote = new SalesQuote(['workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'created_via' => 'lead', 'currency' => $this->ws->currency]);
        $quote->forceFill(['number' => 12, 'status' => 'viewed', 'total' => '1850000.00', 'sent_at' => now()->subDay()])->save();
    });
    ($this->move)($lead, 'proposal')->assertStatus(422)->assertJsonPath('asks.fields.0.value', '1850000.00')->assertJsonPath('asks.fields.0.from', 'quote')
        ->assertJsonPath('asks.fields.0.quote', 'Cotización 12');
});

it('«Moverla sin esto» la mueve, queda anotado y la tarjeta lo dice hasta que se complete', function () {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'timing', 'must' => true]]])->assertOk();
    $lead = leadsRow($this);
    ($this->move)($lead, 'proposal', ['fill' => ['timing' => 'antes de diciembre'], 'anyway' => true])->assertOk()->assertJsonPath('missing', ['Valor']);
    $done = leadsActivities($this, $lead)->last();
    expect($done->actor)->toBe($this->owner->id)->and($done->data['without'])->toBe(['Valor'])->and($done->data['filled'])->toBe(['Para cuándo']);

    // En la ficha se completa sin moverla: el mismo envío, en su misma etapa.
    $detail = $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}")->assertOk();
    expect(array_column($detail->json('asks.fields'), 'key'))->toBe(['value']);
    ($this->move)($lead, 'proposal', ['fill' => ['value' => 90000]])->assertOk()->assertJsonPath('missing', [])->assertJsonPath('value', '90000.00')->assertJsonPath('asks', null);
    $filled = leadsActivities($this, $lead)->last();
    expect($filled->kind)->toBe('filled')->and($filled->data['fields'])->toBe(['Valor']);
});

it('hacia atrás, a perdido y al deshacer no se pide nada', function () {
    ($this->ask)(['contacted' => [['field' => 'value', 'must' => true]], 'proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['stage' => 'qualified']);
    ($this->move)($lead, 'contacted')->assertOk();
    ($this->move)($lead, 'lost', ['lost_reason' => 'Muy caro'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage/undo")->assertOk()->assertJsonPath('stage', 'contacted');
    // De perdido otra vez al embudo sí entra de nuevo.
    ($this->move)($lead, 'lost')->assertOk();
    ($this->move)($lead, 'proposal')->assertStatus(422);
});

it('un pago, una automatización, el agente y la API la mueven igual, y la tarjeta queda señalada', function (string $by) {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    $lead = leadsRow($this);
    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead, 'proposal', $by, $by));
    expect($lead->refresh()->stage)->toBe('proposal');
    $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}")->assertOk()->assertJsonPath('missing', ['Valor']);
})->with(['system', 'ai', 'api']);

it('a los que ya estaban en la etapa no se les señala lo que se empezó a pedir después', function () {
    $old = leadsRow($this, ['stage' => 'proposal', 'stage_changed_at' => now()->subDays(3)]);
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    $this->travel(1)->hours();
    $new = leadsRow($this);
    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $new, 'proposal', 'system', 'system'));

    $cards = collect($this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->json('columns'))->firstWhere('key', 'proposal')['leads'];
    expect(collect($cards)->pluck('missing', 'id')->all())->toBe([$new->publicId() => ['Valor'], $old->publicId() => []]);
    // Guardar otra vez lo mismo no vuelve a empezar la cuenta; lo que se agrega, sí.
    $this->travel(1)->hours();
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'timing', 'must' => true]]])->assertOk();
    $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$new->publicId()}")->assertJsonPath('missing', ['Valor']);
});

it('varios a la vez: pasan los completos y se dice cuáles quedaron y qué les falta', function () {
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'budget', 'must' => true], ['field' => 'city', 'must' => false]]])->assertOk();
    $full = leadsRow($this, ['value_ws' => '100000.00', 'brief' => asksBrief(['budget' => ['100 mil', 'tengo 100 mil']])]);
    $half = leadsRow($this, ['value_ws' => '100000.00']);
    $none = leadsRow($this);
    $ids = [$full->publicId(), $half->publicId(), $none->publicId()];

    $res = $this->actingAs($this->owner)->postJson("{$this->base}/leads/bulk", ['ids' => $ids, 'to_stage' => 'proposal'])->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('left_count', 2);
    expect(collect($res->json('left'))->pluck('missing', 'id')->all())->toBe([$half->publicId() => ['Presupuesto'], $none->publicId() => ['Valor', 'Presupuesto']])
        ->and($res->json('left.0.name'))->toBe('Ana Ruiz')
        ->and($full->refresh()->stage)->toBe('proposal')->and($half->refresh()->stage)->toBe('new');

    $this->postJson("{$this->base}/leads/bulk", ['ids' => [$half->publicId(), $none->publicId()], 'to_stage' => 'proposal', 'anyway' => true])->assertOk()->assertJsonPath('changed', 2)->assertJsonPath('left', []);
    expect(leadsActivities($this, $none->refresh())->last()->data['without'])->toBe(['Valor', 'Presupuesto']);
});

it('mover cincuenta a la vez no hace una consulta más por cada uno para saber qué les falta', function () {
    ($this->field)(['key' => 'talla', 'label' => 'Talla']);
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'next_step', 'must' => true], ['field' => 'custom.talla', 'must' => true]]])->assertOk();
    $count = function (int $n): int {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = leadsRow($this)->publicId();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)->postJson("{$this->base}/leads/bulk", ['ids' => $ids, 'to_stage' => 'proposal'])->assertOk()->assertJsonPath('left_count', $n);

        return count(DB::getQueryLog());
    };
    expect($count(12))->toBeLessThanOrEqual($count(3) + 1);
});

it('deshacer deja como estaban los datos que llenó, si nadie los cambió después', function () {
    ($this->field)(['key' => 'talla', 'label' => 'Talla']);
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true], ['field' => 'timing', 'must' => true], ['field' => 'custom.talla', 'must' => true], ['field' => 'next_step', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['timing' => ['en enero', 'lo quiero en enero']])]);
    $fill = ['value' => 80000, 'timing' => 'en febrero', 'custom' => ['talla' => 'M'], 'next_step' => 'Mandarle los colores', 'next_step_at' => now()->addDays(2)->toDateString()];
    ($this->move)($lead, 'proposal', ['fill' => $fill])->assertOk()->assertJsonPath('next_step', 'Mandarle los colores');
    expect(leadsRun($this, fn () => Contact::query()->find($lead->contact_id)->custom_attributes['talla']))->toBe('M');
    // Los datos de la persona no quedan en claro en la historia.
    expect(DB::table('lead_activities')->where('lead_id', $lead->id)->pluck('data')->implode(' '))->not->toContain('febrero')->not->toContain('en enero');

    $this->actingAs($this->owner)->patchJson("{$this->base}/leads/{$lead->publicId()}", ['next_step' => 'Llamarlo'])->assertOk();
    $this->postJson("{$this->base}/leads/{$lead->publicId()}/stage/undo")->assertOk()->assertJsonPath('stage', 'new')->assertJsonPath('value', null)
        ->assertJsonPath('brief.timing.value', 'en enero')->assertJsonPath('brief.timing.by', 'ai')->assertJsonPath('next_step', 'Llamarlo');
    expect(leadsRun($this, fn () => Contact::query()->find($lead->contact_id)->custom_attributes ?? []))->not->toHaveKey('talla');
});

it('un campo propio se guarda con su tipo, y si se borra deja de pedirse', function () {
    $size = ($this->field)(['key' => 'talla', 'label' => 'Talla', 'type' => 'enum', 'options' => ['S', 'M', 'L']]);
    ($this->ask)(['proposal' => [['field' => 'custom.talla', 'must' => true]]])->assertOk();
    $lead = leadsRow($this);
    ($this->move)($lead, 'proposal')->assertStatus(422)->assertJsonPath('asks.fields.0.type', 'enum')->assertJsonPath('asks.fields.0.options', ['S', 'M', 'L'])->assertJsonPath('asks.fields.0.label', 'Talla');
    ($this->move)($lead, 'proposal', ['fill' => ['custom' => ['talla' => 'XXL']]])->assertStatus(422)->assertJsonValidationErrors('fill.custom.talla');
    expect($lead->refresh()->stage)->toBe('new');
    leadsRun($this, fn () => $size->delete());
    ($this->move)($lead, 'proposal')->assertOk()->assertJsonPath('missing', []);
    expect($this->getJson("{$this->base}/leads/asks")->json('pipelines.0.stages.3.asks'))->toBe([]);
});

it('el próximo paso también es una tarea abierta; uno vencido no cuenta', function () {
    ($this->ask)(['proposal' => [['field' => 'next_step', 'must' => true]]])->assertOk();
    $late = leadsRow($this, ['next_step' => 'Llamar', 'next_step_at' => now()->subDays(4)]);
    ($this->move)($late, 'proposal')->assertStatus(422);
    $task = leadsRow($this);
    leadsRun($this, fn () => LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $task->id, 'contact_id' => $task->contact_id, 'title' => 'Llamar', 'due_at' => now()->addDay(), 'kind' => 'call']));
    ($this->move)($task, 'proposal')->assertOk();
});

it('va con la etapa aunque cambie el orden del embudo, y se va si la etapa se quita', function () {
    ($this->ask)(['contacted' => [['field' => 'value', 'must' => true]], 'qualified' => [['field' => 'service', 'must' => true]]])->assertOk();
    $stages = [['key' => 'new', 'label' => 'Nuevo', 'kind' => 'open'], ['key' => 'proposal', 'label' => 'Propuesta', 'kind' => 'open'], ['key' => 'contacted', 'label' => 'Contactado', 'kind' => 'open'],
        ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost']];
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}", ['name' => 'Ventas', 'stages' => $stages])->assertOk();
    // «Contactado» quedó después de «Propuesta»: ahora es hacia adelante.
    ($this->move)(leadsRow($this, ['stage' => 'proposal']), 'contacted')->assertStatus(422)->assertJsonPath('asks.fields.0.key', 'value');
    ($this->move)(leadsRow($this, ['stage' => 'contacted']), 'proposal')->assertOk();
    expect(array_keys($this->pipeline->refresh()->stage_rules['asks']))->toBe(['contacted']);
});

it('pasarlo a otro embudo pide lo de la etapa a la que llega', function () {
    $other = leadsRun($this, fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Empresas', 'is_default' => false, 'stages' => [
        ['key' => 'demo', 'label' => 'Demostración', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost']]]));
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$other->publicId()}/asks", ['stages' => ['demo' => [['field' => 'value', 'must' => true]]]])->assertOk();
    $lead = leadsRow($this);
    ($this->move)($lead, 'demo', ['pipeline' => $other->publicId()])->assertStatus(422)->assertJsonPath('asks.label', 'Demostración');
    ($this->move)($lead, 'demo', ['pipeline' => $other->publicId(), 'fill' => ['value' => 5000]])->assertOk()->assertJsonPath('stage', 'demo');
});

it('al ganarlo cuenta el valor que se acaba de escribir', function () {
    ($this->ask)(['won' => [['field' => 'value', 'must' => true], ['field' => 'service', 'must' => true]]])->assertOk();
    $lead = leadsRow($this, ['stage' => 'proposal']);
    $res = ($this->move)($lead, 'won', ['value' => 70000])->assertStatus(422);
    expect(array_column($res->json('asks.fields'), 'key'))->toBe(['service']);
    ($this->move)($lead, 'won', ['value' => 70000, 'fill' => ['service' => 'Asesoría']])->assertOk()->assertJsonPath('value', '70000.00');
});

it('la ciudad que la IA leyó se confirma y queda en el contacto; la que ya tenía no se cambia', function () {
    ($this->ask)(['proposal' => [['field' => 'city', 'must' => true]]])->assertOk();
    $read = leadsRow($this, ['brief' => ['city' => ['value' => 'Cali', 'quote' => 'estoy en Cali', 'by' => 'ai', 'at' => now()->toIso8601String(), 'contact' => true]]]);
    leadsRun($this, fn () => Contact::query()->find($read->contact_id)->forceFill(['city' => 'Cali'])->save());
    ($this->move)($read, 'proposal')->assertStatus(422)->assertJsonPath('asks.fields.0.value', 'Cali')->assertJsonPath('asks.fields.0.quote', 'estoy en Cali');
    ($this->move)($read, 'proposal', ['fill' => ['city' => 'Palmira']])->assertOk()->assertJsonPath('contact.city', 'Palmira')->assertJsonPath('brief.city.value', 'Palmira');

    $theirs = leadsRow($this);
    leadsRun($this, fn () => Contact::query()->find($theirs->contact_id)->forceFill(['city' => 'Medellín'])->save());
    ($this->move)($theirs, 'proposal')->assertOk()->assertJsonPath('contact.city', 'Medellín');
});

it('borrar lo que leyó la IA cuenta como que falta', function () {
    ($this->ask)(['proposal' => [['field' => 'budget', 'must' => true], ['field' => 'timing', 'must' => false]]])->assertOk();
    $lead = leadsRow($this, ['brief' => asksBrief(['budget' => ['2 millones', 'tengo 2 millones']])]);
    ($this->move)($lead, 'proposal', ['fill' => ['budget' => '', 'timing' => '']])->assertStatus(422)->assertJsonPath('asks.fields.0.key', 'budget')->assertJsonPath('asks.fields.0.value', null);
    ($this->move)($lead, 'proposal', ['fill' => ['budget' => '', 'timing' => ''], 'anyway' => true])->assertOk()->assertJsonPath('brief.budget.value', null)->assertJsonPath('brief.budget.by', 'user')
        ->assertJsonPath('brief.timing', null);
});

it('propone un juego por etapa según el negocio, sin prenderlo', function () {
    $this->ws->forceFill(['vertical' => 'real_estate'])->save();
    $res = $this->actingAs($this->owner)->getJson("{$this->base}/leads/asks")->assertOk();
    expect($res->json('pipelines.0.stages.3.asks'))->toBe([])
        ->and($res->json('pipelines.0.suggested.contacted'))->toContain(['field' => 'budget', 'must' => true])
        ->and($res->json('pipelines.0.suggested.proposal'))->toContain(['field' => 'value', 'must' => true])
        ->and($res->json('pipelines.0.suggested'))->not->toHaveKeys(['new', 'lost'])
        ->and($this->pipeline->refresh()->stage_rules)->toBeNull();
});

it('lo cambia quien maneja el embudo; perdido no pide datos y un campo que no existe se rechaza', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $url = "{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/asks";
    $this->actingAs($agent)->putJson($url, ['stages' => ['proposal' => []]])->assertForbidden();
    ($this->ask)(['lost' => [['field' => 'value', 'must' => true]]])->assertStatus(422)->assertJsonValidationErrors('stages');
    ($this->ask)(['proposal' => [['field' => 'cedula', 'must' => true]]])->assertStatus(422)->assertJsonValidationErrors('stages');
    ($this->ask)(['proposal' => [['field' => 'value', 'must' => true]]])->assertOk();
    expect(DB::table('audit_logs')->where('action', 'lead.stage_asks_saved')->count())->toBe(1);
    // Lo que hace la IA en la etapa y lo que pide se guardan por separado.
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/stages/proposal", ['goal' => 'Mandar la propuesta'])->assertOk();
    expect($this->pipeline->refresh()->stage_rules['asks']['proposal'][0]['field'])->toBe('value')->and($this->pipeline->stage_rules['stages']['proposal']['goal'])->toBe('Mandar la propuesta');
});
