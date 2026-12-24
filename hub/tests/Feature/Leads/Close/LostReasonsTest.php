<?php

require_once __DIR__.'/../LeadsHelpers.php';

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Por qué se pierden (0.92.0, docs/diseno/venta-en-el-chat.md §4): una lista corta que cambia cada negocio, lo escrito a mano que no se pierde y
 * los textos viejos agrupados, que alguien acepta y se pueden deshacer.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->pipeline = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $this->list = fn (array $body = ['on' => true]) => $this->actingAs($this->owner)->putJson("{$this->base}/leads/lost-reasons", $body);
    $this->lose = fn (Lead $lead, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'lost'] + $more);
    $this->lost = fn (?string $text, array $attrs = []) => leadsRow($this, $attrs + ['stage' => 'lost', 'lost_at' => now()->subDays(3), 'lost_reason' => $text]);
});

it('nace apagada con una lista corta; perder un lead sigue igual', function () {
    $res = $this->actingAs($this->owner)->getJson("{$this->base}/leads/lost-reasons")->assertOk()->assertJsonPath('on', false)->assertJsonPath('can_manage', true);
    expect(array_column($res->json('reasons'), 'label', 'key'))->toBe(['price' => 'Es caro', 'competitor' => 'Compró en otro lado', 'no_answer' => 'No volvió a contestar',
        'timing' => 'No era el momento', 'not_offered' => 'No tenemos lo que busca', 'too_far' => 'Estamos lejos', 'other' => 'Otro']);
    ($this->lose)(leadsRow($this), ['lost_reason' => 'Muy caro'])->assertOk()->assertJsonPath('lost_reason', 'Muy caro')->assertJsonPath('lost_reason_key', null)->assertJsonPath('lost_label', null);
});

it('con la lista, el motivo va aparte de lo que se escribe', function () {
    ($this->list)()->assertOk()->assertJsonPath('on', true);
    $lead = leadsRow($this);
    ($this->lose)($lead, ['lost_reason_key' => 'price', 'lost_reason' => 'Pidió 30% de descuento'])->assertOk()
        ->assertJsonPath('lost_reason_key', 'price')->assertJsonPath('lost_label', 'Es caro')->assertJsonPath('lost_reason', 'Pidió 30% de descuento');
    $move = leadsActivities($this, $lead)->last();
    expect($move->data['reason_key'])->toBe('price')->and($move->data['reason'])->toBe('Pidió 30% de descuento');
    expect(json_decode(leadsHubEvents($this, 'lead.lost')[0] ?? '[]', true))->toMatchArray(['reason' => 'Es caro · Pidió 30% de descuento', 'reason_key' => 'price']);

    ($this->lose)(leadsRow($this), ['lost_reason_key' => 'inventado'])->assertStatus(422)->assertJsonValidationErrors('lost_reason_key');
    // Si vuelve al embudo se borra, y «Deshacer» lo devuelve.
    $this->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'contacted'])->assertOk()->assertJsonPath('lost_reason_key', null);
    $this->postJson("{$this->base}/leads/{$lead->publicId()}/stage/undo")->assertOk()->assertJsonPath('lost_reason_key', 'price')->assertJsonPath('lost_reason', 'Pidió 30% de descuento');
});

it('cambiar el nombre conserva los de antes; quitarlo lo guarda para los informes viejos', function () {
    ($this->list)();
    $lead = leadsRow($this);
    ($this->lose)($lead, ['lost_reason_key' => 'too_far'])->assertOk();
    $res = ($this->list)(['on' => true, 'reasons' => [['key' => 'price', 'label' => 'Se le salió del presupuesto'], ['label' => 'Esperaba otra cosa'], ['key' => 'other', 'label' => 'Otro']]])->assertOk();
    expect(array_column(array_filter($res->json('reasons'), fn (array $r) => ! $r['off']), 'label', 'key'))->toBe(['price' => 'Se le salió del presupuesto', 'esperaba_otra_cosa' => 'Esperaba otra cosa', 'other' => 'Otro'])
        ->and(collect($res->json('reasons'))->firstWhere('key', 'too_far'))->toMatchArray(['label' => 'Estamos lejos', 'off' => true, 'used' => 1]);
    $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}")->assertJsonPath('lost_label', 'Estamos lejos');
    // Uno que ya se quitó no se puede elegir; si se vuelve a escribir igual, es el mismo.
    ($this->lose)(leadsRow($this), ['lost_reason_key' => 'too_far'])->assertStatus(422);
    $back = ($this->list)(['on' => true, 'reasons' => [['label' => 'estamos lejos']]])->assertOk();
    expect(collect($back->json('reasons'))->where('off', false)->pluck('key')->values()->all())->toBe(['too_far', 'other']);

    ($this->list)(['on' => true, 'reasons' => [['label' => 'Caro'], ['label' => 'caro']]])->assertStatus(422)->assertJsonValidationErrors('reasons');
    ($this->list)(['on' => true, 'reasons' => array_map(fn (int $i) => ['label' => "Motivo {$i}"], range(1, 16))])->assertStatus(422);
    expect(DB::table('audit_logs')->where('action', 'lead.lost_reasons_saved')->count())->toBe(3);
});

it('la lista la cambia quien maneja el embudo', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->base}/leads/lost-reasons")->assertOk()->assertJsonPath('can_manage', false);
    $this->putJson("{$this->base}/leads/lost-reasons", ['on' => true])->assertForbidden();
    $this->getJson("{$this->base}/leads/lost-reasons/groups")->assertForbidden();
});

it('agrupa los textos viejos: propone, alguien acepta y se puede deshacer', function () {
    ($this->list)();
    foreach (['Muy caro', 'muy caro', 'precio alto', 'No contestó más', 'Se fue con la competencia', 'Se mudó de país', null] as $text) {
        ($this->lost)($text, ['value_ws' => '100000']);
    }
    $res = $this->actingAs($this->owner)->getJson("{$this->base}/leads/lost-reasons/groups")->assertOk()->assertJsonPath('total', 6);
    $groups = collect($res->json('groups'))->keyBy('key');
    expect($groups['price'])->toMatchArray(['label' => 'Es caro', 'count' => 3])->and(array_column($groups['price']['texts'], 'text'))->toBe(['Muy caro', 'precio alto'])
        ->and($groups['no_answer']['count'])->toBe(1)->and($groups['competitor']['count'])->toBe(1)
        ->and(array_column($res->json('rest'), 'text'))->toBe(['Se mudó de país'])
        ->and(DB::table('leads')->whereNotNull('lost_reason_key')->count())->toBe(0);

    // «Se mudó de país» lo pone la persona en «Estamos lejos».
    $done = $this->postJson("{$this->base}/leads/lost-reasons/groups", ['groups' => [['key' => 'price', 'texts' => ['Muy caro', 'precio alto']], ['key' => 'too_far', 'texts' => ['Se mudó de país']]]])
        ->assertOk()->assertJsonPath('changed', 4);
    expect(DB::table('leads')->where('lost_reason_key', 'price')->count())->toBe(3)
        ->and(DB::table('leads')->where('lost_reason', 'precio alto')->value('lost_reason_key'))->toBe('price') // lo escrito sigue ahí
        ->and($done->json('batches.0.count'))->toBe(4);

    // Uno que alguien cambió después no se toca al deshacer.
    $kept = Lead::query()->withoutGlobalScopes()->where('lost_reason', 'precio alto')->firstOrFail();
    $this->patchJson("{$this->base}/leads/{$kept->publicId()}/lost-reason", ['lost_reason_key' => 'timing', 'lost_reason' => 'precio alto'])->assertOk()->assertJsonPath('lost_label', 'No era el momento');
    $this->deleteJson("{$this->base}/leads/lost-reasons/groups/{$done->json('batches.0.id')}")->assertOk()->assertJsonPath('changed', 3);
    expect(DB::table('leads')->whereNotNull('lost_reason_key')->pluck('lost_reason_key')->all())->toBe(['timing'])
        ->and(DB::table('leads')->where('lost_reason', 'Se mudó de país')->exists())->toBeTrue();
});

it('por qué se pierden: cuántos, cuánto dinero, de qué etapa y frente al periodo anterior', function () {
    ($this->list)();
    $lose = function (string $key, string $value, string $stage, ?string $detail = null): void {
        $lead = leadsRow($this, ['value_ws' => $value, 'stage' => $stage]);
        ($this->lose)($lead, ['lost_reason_key' => $key, 'lost_reason' => $detail])->assertOk();
    };
    $this->travel(-40)->days();
    $lose('price', '50000', 'proposal');
    $this->travelBack();
    $lose('price', '300000', 'proposal');
    $lose('price', '200000', 'proposal');
    $lose('price', '100000', 'contacted');
    $lose('other', '10000', 'new', 'Se arrepintió');
    ($this->lose)(leadsRow($this, ['value_ws' => '5000']), ['lost_reason' => 'Raro'])->assertOk();

    $res = $this->actingAs($this->owner)->getJson("{$this->base}/leads/lost?days=30")->assertOk();
    expect($res->json('total'))->toBe(['count' => 5, 'value' => '615000.00'])->and($res->json('before'))->toBe(['count' => 1, 'value' => '50000.00']);
    $by = collect($res->json('reasons'))->keyBy(fn (array $r) => $r['key'] ?? '');
    expect(array_column($res->json('reasons'), 'key'))->toBe(['price', 'other', null])
        ->and($by['price'])->toMatchArray(['label' => 'Es caro', 'count' => 3, 'value' => '600000.00', 'before' => ['count' => 1, 'value' => '50000.00'], 'stage' => ['key' => 'proposal', 'label' => 'Propuesta', 'count' => 2]])
        ->and($by['other']['texts'])->toBe([['text' => 'Se arrepintió', 'count' => 1]])
        ->and($by['']['label'])->toBe('Sin clasificar')->and($by['']['texts'])->toBe([['text' => 'Raro', 'count' => 1]]);
});

it('al abrir un motivo del informe, la lista trae los mismos leads que se contaron', function () {
    ($this->list)();
    // Jueves 25 de noviembre a las 10 a. m. en Colombia: los últimos 7 días van del 19 al 25.
    $this->travelTo(CarbonImmutable::parse('2027-11-25 10:00', 'America/Bogota'));
    ($this->lost)(null, ['lost_reason_key' => 'price', 'lost_at' => CarbonImmutable::parse('2027-11-18 18:00', 'America/Bogota')->utc()]);
    $in = ($this->lost)(null, ['lost_reason_key' => 'price', 'lost_at' => CarbonImmutable::parse('2027-11-19 07:00', 'America/Bogota')->utc()]);
    expect($this->actingAs($this->owner)->getJson("{$this->base}/leads/lost?days=7")->assertOk()->json('reasons.0.count'))->toBe(1)
        ->and(array_column($this->getJson("{$this->base}/leads?reason=price&closed=7")->assertOk()->json('data'), 'id'))->toBe([$in->publicId()])
        ->and($this->getJson("{$this->base}/leads?reason=price&closed=30")->assertOk()->json('meta.total'))->toBe(2);
});

it('sugiere el seguimiento automático solo si pesa «no volvió a contestar» y está apagado', function () {
    ($this->list)();
    foreach (range(1, 4) as $i) {
        ($this->lose)(leadsRow($this), ['lost_reason_key' => 'no_answer'])->assertOk();
    }
    $this->actingAs($this->owner)->getJson("{$this->base}/leads/lost")->assertOk()->assertJsonPath('tip.reason', 'no_answer')->assertJsonPath('tip.kind', 'follow_up');
    ($this->lose)(leadsRow($this), ['lost_reason_key' => 'price'])->assertOk();
    expect($this->getJson("{$this->base}/leads/lost?days=90")->json('tip.kind'))->toBe('follow_up');
});

it('está en los filtros, la exportación, la API y los grupos con el mismo nombre', function () {
    ($this->list)();
    [$price, $text, $open] = [leadsRow($this), leadsRow($this), leadsRow($this)];
    ($this->lose)($price, ['lost_reason_key' => 'price', 'lost_reason' => 'pidió descuento'])->assertOk();
    ($this->lose)($text, ['lost_reason' => 'Muy caro'])->assertOk();
    $ids = fn (string $q) => array_column($this->actingAs($this->owner)->getJson("{$this->base}/leads?{$q}")->assertOk()->json('data'), 'id');
    expect($ids('reason=price'))->toBe([$price->publicId()])->and($ids('reason=none'))->toBe([$text->publicId()])->and($ids('reason=too_far'))->toBe([]);

    $csv = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_filter(explode("\n", $this->get("{$this->base}/leads/export?reason=price")->assertOk()->streamedContent())));
    expect(array_slice($csv[0], -2))->toBe(['motivo', 'detalle_motivo'])->and(count($csv))->toBe(2)->and(array_slice($csv[1], -2))->toBe(['Es caro', 'pidió descuento']);
    $every = $this->get("{$this->base}/leads/export?reason=none")->assertOk()->streamedContent();
    expect($every)->toContain($text->publicId())->toContain('Muy caro');

    $people = fn (array $value) => $this->postJson("{$this->base}/segments/preview", ['definition' => ['op' => 'and', 'conditions' => [['type' => 'lead', 'field' => 'lost_reason', 'operator' => 'in', 'value' => $value]]]])->assertOk()->json('count');
    expect($people(['price']))->toBe(1)->and($people(['too_far', 'other']))->toBe(0);
    expect($open->refresh()->lost_reason_key)->toBeNull();
});

it('una automatización pierde el lead con un motivo de la lista', function () {
    ($this->list)(['on' => true, 'reasons' => [['key' => 'price', 'label' => 'Es caro'], ['key' => 'no_answer', 'label' => 'No contesta']]]);
    // El editor ofrece la lista con sus nombres, y no deja guardar uno que nunca existió.
    expect(array_column($this->actingAs($this->owner)->getJson("{$this->base}/flows/options")->assertOk()->json('lost_reasons'), 'name', 'id'))->toMatchArray(['price' => 'Es caro', 'no_answer' => 'No contesta']);
    $errors = fn (string $key) => leadsRun($this, fn () => app(GraphValidator::class)->validate(Graph::fromArray(['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 's', 'type' => 'lead_stage', 'config' => ['stage' => 'lost', 'lost_reason_key' => $key]]],
        'edges' => [['from' => 'trigger', 'to' => 's']]]), $this->ws->id));
    expect($errors('no_answer'))->toBe([])->and($errors('too_far'))->toBe([])->and($errors('inventado')['s'])->toContain('Ese motivo ya no está en tu lista: elige otro.');
    $lead = leadsRow($this);
    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead, 'lost', 'system', 'system', lostKey: 'no_answer'));
    expect($lead->refresh()->lost_reason_key)->toBe('no_answer');
    // Uno que ya no está en la lista no frena la automatización: se pierde sin motivo.
    $other = leadsRow($this);
    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $other, 'lost', 'system', 'system', lostKey: 'ya_no_existe'));
    expect($other->refresh()->lost_at)->not->toBeNull()->and($other->lost_reason_key)->toBeNull();
});

it('varios a la vez y el informe del lunes usan el mismo motivo', function () {
    ($this->list)();
    [$one, $two] = [leadsRow($this), leadsRow($this)];
    $bulk = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->base}/leads/bulk", ['ids' => [$one->publicId(), $two->publicId()], 'to_stage' => 'lost'] + $body);
    $bulk(['lost_reason_key' => 'inventado'])->assertStatus(422)->assertJsonValidationErrors('lost_reason_key');
    $bulk(['lost_reason_key' => 'timing', 'lost_reason' => 'Después de enero'])->assertOk()->assertJsonPath('changed', 2);
    expect($one->refresh()->lost_reason_key)->toBe('timing')->and($two->refresh()->lost_reason)->toBe('Después de enero');
    ($this->lose)(leadsRow($this), ['lost_reason' => 'Raro'])->assertOk();
    $week = $this->getJson("{$this->base}/leads/funnel?week=current")->assertOk()->json('lost.reasons');
    expect($week)->toBe([['reason' => 'No era el momento', 'count' => 2], ['reason' => 'Raro', 'count' => 1]]);
});

it('lo que contestó en la página de su cotización ya viene marcado', function () {
    $lead = leadsRow($this);
    $quote = leadsRun($this, function () use ($lead) {
        $q = new SalesQuote(['workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'currency' => 'COP', 'created_via' => 'lead']);
        $q->forceFill(['number' => 7, 'status' => 'declined', 'sent_at' => now()->subDay(), 'declined_at' => now(), 'decline_reason' => 'price', 'decline_note' => 'Encontré algo más económico', 'total' => '90000'])->save();

        return $q;
    });
    $hint = fn () => $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}")->assertOk()->json('lost_hint');
    expect($hint())->toBeNull(); // con la lista apagada no se marca nada
    ($this->list)();
    expect($hint())->toBe(['key' => 'price', 'label' => 'Es caro', 'quote' => 'Encontré algo más económico', 'from' => 'quote']);
    $quote->forceFill(['decline_reason' => 'no_existe'])->save();
    expect($hint())->toBeNull();
});

it('el texto junto no repite el motivo', function () {
    leadsRun($this, function () {
        LeadSettings::query()->create(['workspace_id' => $this->ws->id, 'lost_reasons' => ['on' => true, 'list' => []]]);
        $list = LostReasons::for($this->ws->id);
        expect($list->text('price', null))->toBe('Es caro')->and($list->text('price', 'pidió descuento'))->toBe('Es caro · pidió descuento')->and($list->text(null, 'Muy caro'))->toBe('Muy caro')
            ->and($list->text('price', 'es caro'))->toBe('Es caro')->and($list->detail('price', 'Es caro · pidió descuento'))->toBe('pidió descuento')->and($list->detail('price', 'Es caro'))->toBeNull();
    });
    expect(Contact::query()->withoutGlobalScopes()->count())->toBe(0);
});
