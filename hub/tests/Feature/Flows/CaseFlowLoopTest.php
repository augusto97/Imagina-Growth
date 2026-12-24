<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Flows\Models\FlowRun;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\WaitingFlows;

require_once __DIR__.'/../Api/ApiHelpers.php';
require_once __DIR__.'/../Cases/CaseFixtures.php';

uses(WaitingFlows::class);

/*
 * Una automatización que empieza con «Se abrió un caso» no se repite sola (0.94.0, docs/diseno/casos-pqr-ayuda.md §3). Por dentro no hay cómo: ningún
 * paso abre ni cambia un caso. Por fuera sí: avisa a otro sistema, ese abre un caso aquí por la API, y vuelve a empezar. Eso se detiene solo.
 */

beforeEach(function () {
    $this->waitingWorld('2027-01-04 08:00:00');
    apiEntitlements();
    [$this->token] = apiToken($this->ws, ['cases:write']);
    Http::fake(['1.1.1.1/*' => Http::response('ok')]);
    // Lo que el otro sistema recibió, en orden.
    $this->notices = fn (): array => Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'https://1.1.1.1/'))->map(fn (array $pair) => json_decode($pair[0]->body(), true))->values()->all();
    // Contesta cada aviso abriendo un caso aquí, hasta que ya no le llegue ninguno. Devuelve lo que se le respondió cada vez.
    $this->copiesThem = function (Closure $what): array {
        $answers = [];
        while (($notice = ($this->notices)()[count($answers)] ?? null) !== null && count($answers) < 40) {
            $answers[] = $this->postJson('/api/v1/cases', ['contact_id' => $notice['contact_id'], 'kind' => $notice['data']['kind'], 'what' => $what(count($answers))], apiHeaders($this->token))->getStatusCode();
        }

        return $answers;
    };
    $this->flow = $this->waitingFlow(['type' => 'event', 'event' => 'case.opened', 'filters' => []], [['id' => 'hook', 'type' => 'webhook', 'config' => ['url' => 'https://1.1.1.1/casos']]], ['reentry_policy' => ['mode' => 'always']]);
    $this->cases = fn (): int => $this->inside(fn () => SupportCase::query()->count());
});

it('un caso entra una sola vez, aunque el aviso se repita o el caso cambie, y otro de la misma persona tiene su propio recorrido', function () {
    $first = casOpen($this);
    [$run] = $this->runs();
    $this->flowEvent('case.opened', $run->context['props'], eventId: str($run->trigger_key)->after('event:')->toString());
    casDo($this, fn (CaseDesk $d) => $d->tell($first, 'Ya lo revisamos.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->resolve($first, 'Te mandamos otro.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->reopen($first, 'team', 'Falta la factura.', userId: $this->owner->id));
    expect($this->runs())->toHaveCount(1);

    casOpen($this, ['kind' => 'return']);
    expect(array_map(fn (FlowRun $r): string => $r->context['props']['kind'], $this->runs()))->toBe(['claim', 'return']);
});

it('ningún paso de una automatización abre ni cambia un caso', function () {
    $touch = array_filter(File::allFiles(app_path('Domain/Flows')), fn (SplFileInfo $f): bool => preg_match('/\bCaseDesk\b|\bOpenCaseFrom/', (string) file_get_contents($f->getPathname())) === 1);

    // Si algún día uno lo hace, su caso no puede empezar otra vez la automatización que lo abrió.
    expect(array_values(array_map(fn (SplFileInfo $f): string => $f->getFilename(), $touch)))->toBe([]);
});

it('si el otro sistema copia aquí el mismo caso, no se abre otro ni vuelve a empezar', function () {
    $case = casOpen($this);

    expect(($this->copiesThem)(fn () => mb_strtoupper((string) $case->what)))->toBe([200])->and(($this->cases)())->toBe(1)->and($this->runs())->toHaveCount(1);
});

it('si lo copia con otras palabras cada vez, se detiene en el tope del día de esa persona', function () {
    config(['igr-public.cases.api_per_person_per_day' => 3]);
    casOpen($this);

    expect(($this->copiesThem)(fn (int $i) => "Ticket {$i} creado en la mesa de ayuda"))->toBe([201, 201, 201, 429])
        ->and(($this->cases)())->toBe(4)->and($this->runs())->toHaveCount(4);
});

it('con «por dónde llegó», la automatización deja por fuera los que abre el otro sistema', function () {
    $flow = $this->waitingFlow(['type' => 'event', 'event' => 'case.opened', 'filters' => [['prop' => 'via', 'operator' => 'neq', 'value' => 'api']]], [$this->waitStep()], ['reentry_policy' => ['mode' => 'always']]);
    casOpen($this);
    casOpen($this, ['via' => 'api', 'by' => null, 'what' => 'Lo abrió la mesa de ayuda']);

    expect(array_values(array_map(fn (FlowRun $r): string => $r->context['props']['via'], array_filter($this->runs(), fn (FlowRun $r): bool => $r->flow_id === $flow->id))))->toBe(['team']);
});
