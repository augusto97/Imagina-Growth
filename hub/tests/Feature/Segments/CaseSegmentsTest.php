<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Support\CaseMenu;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Segments\Support\PendingSegmentEvaluation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once dirname(__DIR__).'/Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Grupos por casos (0.94.0, M04 y M19, `type: case`, docs/diseno/casos-pqr-ayuda.md §3): «tiene un caso abierto», para no hablarles de otra cosa, y
 * «abrió un caso en los últimos N días», para buscarlos después. Se recalculan apenas cambia el caso, y solo se ofrecen a quien usa los casos.
 */

beforeEach(function () {
    casSetup($this);
    $this->base = "/api/w/{$this->ws->publicId()}/segments";
    $this->luis = casPerson($this, 'Luis', '+573001112244');
    $this->rosa = casPerson($this, 'Rosa', '+573001112255');
});

function cgPreview($test, string $field, string $operator, mixed $value = null, bool $negate = false): TestResponse
{
    $condition = ['type' => 'case', 'field' => $field, 'operator' => $operator] + ($value !== null ? ['value' => $value] : []);

    return $test->actingAs($test->owner)->postJson($test->base.'/preview', ['definition' => ['op' => 'and', 'conditions' => [['op' => 'and', 'negate' => $negate, 'conditions' => [$condition]]]]]);
}

/** @return list<string> los nombres de quienes cumplen, en orden */
function cgWho($test, string $field, string $operator = 'is_true', mixed $value = null, bool $negate = false): array
{
    $names = array_map(fn (string $n): string => explode(' ', $n)[0], array_column(cgPreview($test, $field, $operator, $value, $negate)->assertOk()->json('sample'), 'name'));
    sort($names);

    return $names;
}

it('encuentra a quienes tienen un caso abierto, de cualquier tipo, y a quienes no', function () {
    casOpen($this, ['kind' => 'claim']);
    $question = casOpen($this, ['kind' => 'request', 'contact' => $this->luis]);
    expect(cgWho($this, 'has_open'))->toBe(['Ana', 'Luis'])->and(cgWho($this, 'has_open', 'is_false'))->toBe(['Rosa'])
        ->and(cgWho($this, 'has_open', negate: true))->toBe(['Rosa']);

    casDo($this, fn (CaseDesk $d) => $d->wait($question, 'customer'));
    expect(cgWho($this, 'has_open'))->toBe(['Ana', 'Luis'], 'esperar algo del cliente no lo cierra');
    casDo($this, fn (CaseDesk $d) => $d->resolve(casNow($this, $question), 'Ya te mandamos la factura.'));
    expect(cgWho($this, 'has_open'))->toBe(['Ana']);
    casDo($this, fn (CaseDesk $d) => $d->reopen(casNow($this, $question), 'customer', 'No me llegó.'));
    expect(cgWho($this, 'has_open'))->toBe(['Ana', 'Luis']);
});

it('«abrió un caso en los últimos N días» cuenta desde que lo dijo, ya resuelto o no; uno anulado no', function () {
    // Ana lo dijo hace 10 días por teléfono y el equipo lo abre hoy; Luis, hoy; el de Rosa se abrió por error.
    $old = casOpen($this, ['receivedAt' => CarbonImmutable::now()->subDays(10)]);
    casOpen($this, ['kind' => 'suggestion', 'contact' => $this->luis]);
    $wrong = casOpen($this, ['contact' => $this->rosa]);
    expect(cgWho($this, 'opened_at', 'within_last_days', 7))->toBe(['Luis', 'Rosa'])->and(cgWho($this, 'opened_at', 'within_last_days', 11))->toBe(['Ana', 'Luis', 'Rosa']);

    casDo($this, fn (CaseDesk $d) => $d->cancel($wrong, 'Lo abrimos por error.'));
    casDo($this, fn (CaseDesk $d) => $d->resolve($old, 'Te mandamos otro.'));
    expect(cgWho($this, 'opened_at', 'within_last_days', 30))->toBe(['Ana', 'Luis'])->and(cgWho($this, 'opened_at', 'within_last_days', 30, negate: true))->toBe(['Rosa']);
    $this->travel(8)->days();
    expect(cgWho($this, 'opened_at', 'within_last_days', 7))->toBe([])->and(cgWho($this, 'opened_at', 'within_last_days', 9))->toBe(['Luis']);
});

it('se ofrecen solo a quien usa los casos, y piden los días', function () {
    $options = fn (): array => $this->actingAs($this->owner)->getJson($this->base.'/options')->assertOk()->json();
    expect($options()['cases'])->toBeFalse()->and($options()['case_fields'])->toBe([
        ['key' => 'has_open', 'type' => 'bool', 'operators' => ['is_true', 'is_false'], 'values' => null],
        ['key' => 'opened_at', 'type' => 'date', 'operators' => ['within_last_days'], 'values' => null],
    ]);
    casOpen($this);
    expect($options()['cases'])->toBeTrue()->and(CaseMenu::used([$this->ws->id]))->toHaveCount(1);

    foreach ([['opened_at', 'within_last_days', null], ['opened_at', 'within_last_days', 0], ['opened_at', 'before', '2027-01-01'], ['has_open', 'gte', 1], ['kind', 'in', ['claim']]] as [$field, $operator, $value]) {
        cgPreview($this, $field, $operator, $value)->assertUnprocessable();
    }
});

it('abrir, resolver, reabrir y anular uno recalculan el grupo de esa persona; una nota o un responsable, no', function () {
    $segment = casIn($this, function () {
        $s = Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Con un caso abierto', 'kind' => Segment::KIND_DYNAMIC,
            'definition' => ['op' => 'and', 'conditions' => [['type' => 'case', 'field' => 'has_open', 'operator' => 'is_true']]]]);
        app(RecomputeSegment::class)->handle($s, false);

        return $s;
    });
    DependencyIndex::forget($this->ws->id);
    Queue::fake([EvaluateContactSegmentsJob::class]);
    $pending = fn (): array => casIn($this, fn () => PendingSegmentEvaluation::take($this->ws->id, $this->contact->id));
    // Quedó anotada para recalcularse, y así queda.
    $inside = function (string $after) use ($segment, $pending): bool {
        expect($pending())->toBe([$segment->id], $after);

        return cgWho($this, 'has_open') === ['Ana'];
    };

    $case = casOpen($this);
    expect($inside('al abrirlo'))->toBeTrue();
    // La primera nota también lo pone en revisión, que sí es un cambio del caso; desde ahí, lo que hace el equipo por dentro no mueve a nadie.
    casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));
    $pending();
    casDo($this, fn (CaseDesk $d) => $d->note(casNow($this, $case), 'Llamar a bodega.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->assign(casNow($this, $case), null, userId: $this->owner->id));
    expect($pending())->toBe([]);
    casDo($this, fn (CaseDesk $d) => $d->resolve(casNow($this, $case), 'Te mandamos otro.'));
    expect($inside('al resolverlo'))->toBeFalse();
    casDo($this, fn (CaseDesk $d) => $d->reopen(casNow($this, $case), 'customer', 'Llegó roto otra vez.'));
    expect($inside('al reabrirlo'))->toBeTrue();
    casDo($this, fn (CaseDesk $d) => $d->cancel(casNow($this, $case), 'Era el mismo de antes.'));
    expect($inside('al anularlo'))->toBeFalse();

    // Los grupos de otras cosas no se tocan.
    expect(DependencyIndex::isRelevant([['id' => 'x', 'events' => [], 'kinds' => ['attribute', 'lead', 'chat', 'purchase']]], 'case.opened'))->toBeFalse();
});

it('«Descríbelo con tus palabras» los conoce', function () {
    $definition = ['op' => 'and', 'conditions' => [
        ['type' => 'case', 'field' => 'opened_at', 'operator' => 'within_last_days', 'value' => 60],
        ['type' => 'case', 'field' => 'has_open', 'operator' => 'is_false'],
    ]];
    $ai = FakeAiGateway::install()->replyJson(['name' => 'Reclamaron y ya quedó resuelto', 'definition_json' => json_encode($definition), 'left_out' => []]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/segments", ['text' => 'Los que reclamaron hace menos de dos meses y ya les resolvimos'])
        ->assertOk()->assertJsonPath('definition.conditions', $definition['conditions']);
    expect($ai->requests[0]['request']->system)->toContain('"type":"case","field":"has_open"')->toContain('"type":"case","field":"opened_at"');
});
