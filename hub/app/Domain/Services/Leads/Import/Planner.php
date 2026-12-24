<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Qué se hace con cada fila del archivo de otro programa (0.92.0). Con lo mismo se muestra «cómo queda» y se trae: lo que se ve antes es
 * lo que entra. No guarda nada; eso lo hace `BringRows`.
 *
 * Las reglas, en orden:
 * 1. Lo que se eligió no traer y lo que repite otra fila se cuenta y no entra.
 * 2. Sin teléfono ni correo no hay cómo contactar a la persona: la fila queda en la lista para corregir.
 * 3. El estado manda sobre la etapa: una ganada va a «Ganado» aunque su última etapa fuera «Contrato».
 * 4. Una persona tiene una sola venta abierta. De varias en el archivo sigue la más reciente y las demás se anotan en ella; si ya tenía
 *    una aquí, se completa esa o no se toca, según se eligió. Las cerradas entran todas: son la historia.
 * 5. Toda fecha del archivo queda antes de la hora en que llegó: así nada de lo viejo suma en las cifras (`BroughtLeads`).
 */
final class Planner
{
    /** Filas que se buscan y se guardan juntas. */
    private const BATCH = 200;

    /** El segundo recorrido (las otras abiertas de una persona) numera desde aquí: el avance de los dos se guarda en un solo número. */
    private const SECOND = 1_000_000_000;

    private ?PeopleBook $book = null;

    private Ledger $ledger;

    /** Lo último que pudo pasar en el archivo: un segundo antes de llegar. */
    private readonly CarbonImmutable $before;

    /** @var array<int, true> al revisar, a quién ya se le habría abierto una venta (`assume`) */
    private array $opened = [];

    /** ¿Trae alguna columna que diga cuándo se cerró cada venta? */
    private readonly bool $dated;

    /** ¿Hay ventas ganadas o perdidas? */
    private bool $closed = false;

    /** @var array<string, string|null> */
    private readonly array $statuses;

    /** @var array<string, string|null> */
    private readonly array $owners;

    /** @var array<string, string|null> */
    private readonly array $reasons;

    private readonly LostReasons $lost;

    private function __construct(
        private readonly LeadImport $import,
        private readonly Workspace $workspace,
        private readonly Choices $choices,
        private readonly SheetFacts $deals,
        private readonly ?SheetFacts $people,
        private readonly RowReader $reader,
        private readonly ?RowReader $peopleReader,
        public StagePlan $stages,
        private readonly CarbonImmutable $at,
        private readonly ExchangeRates $rates,
    ) {
        $this->before = $at->subSecond();
        $this->statuses = Choices::index($choices->statuses);
        $this->owners = Choices::index($choices->owners);
        $this->reasons = Choices::index($choices->reasons);
        $this->lost = LostReasons::for($workspace->id);
        $this->ledger = new Ledger;
        $this->dated = array_intersect(['closed', 'won_at', 'lost_at'], $choices->columns) !== [];
    }

    /**
     * @param  Collection<int, LeadPipeline>  $pipelines
     * @param  CarbonImmutable  $at  la hora de llegada
     */
    public static function for(LeadImport $import, Workspace $workspace, Collection $pipelines, CarbonImmutable $at): self
    {
        $choices = Choices::from($import->choices);
        $deals = SheetFacts::from($import->facts['deals'] ?? null);
        $found = Findings::from($import->facts['found'] ?? null);
        if ($choices === null || $deals === null || $found === null) {
            throw new LogicException('La importación no tiene lo que se leyó ni lo que se decidió.');
        }
        $people = SheetFacts::from($import->facts['people'] ?? null);
        $order = $choices->order ?? Moments::DAY_FIRST;

        return new self($import, $workspace, $choices, $deals, $people,
            new RowReader(Mapping::from($choices->columns), $deals->headers(), $order, $workspace->timezone, $choices->currency, $choices->country, $found->decimal),
            $people !== null ? new RowReader(Mapping::from($choices->people), $people->headers(), $order, $workspace->timezone, $choices->currency, $choices->country, null) : null,
            StagePlan::placed($import->facts['placed'] ?? null, $pipelines) ?? StagePlan::build($choices, $pipelines), $at->startOfSecond(), app(ExchangeRates::class));
    }

    /** La primera vuelta: quién es quién en todo el archivo. */
    public function survey(): self
    {
        if ($this->people !== null && $this->peopleReader !== null) {
            $this->book = new PeopleBook($this->cells(), $this->reader, StoredRows::read($this->import, 'people', $this->people->parts), $this->peopleReader);
        }
        foreach ($this->cells() as $line => $cells) {
            $row = $this->read($line, $cells);
            [, , $state] = $this->destination($row);
            if ($state !== null) {
                $this->ledger->add($row, $state === 'open', $row->mark);
            }
        }
        $this->ledger->close();

        return $this;
    }

    /** @return list<string> lo que le falta al archivo entero: se dice una vez, no en cada fila */
    public function notices(): array
    {
        return $this->dated || ! $this->closed ? [] : [(string) __('El archivo no dice cuándo se ganó o se perdió cada venta: quedan con la última fecha que trae cada una.')];
    }

    /** Las personas del archivo de contactos que no tienen un negocio. */
    public function unusedPeople(): int
    {
        return $this->book->unused ?? 0;
    }

    /**
     * Las filas en lotes, después de donde iba.
     *
     * @return Generator<int, non-empty-list<DealRow>> hasta dónde llega el lote → sus filas
     */
    public function batches(int $after = 0): Generator
    {
        foreach ($this->ledger->hasSeconds() ? [0, self::SECOND] : [0] as $turn) {
            if ($after >= $turn + self::SECOND) {
                continue;
            }
            $batch = [];
            $line = 0;
            foreach ($this->cells(max(0, $after - $turn)) as $line => $cells) {
                if ($this->ledger->second($line) !== ($turn > 0)) {
                    continue;
                }
                $batch[] = $this->read($line, $cells);
                if (count($batch) === self::BATCH) {
                    yield $turn + $line => $batch;
                    $batch = [];
                }
            }
            if ($batch !== []) {
                yield $turn + $line => $batch;
            }
        }
    }

    /**
     * Lo que ya hay aquí de las personas de esas filas.
     *
     * @param  non-empty-list<DealRow>  $rows
     */
    public function here(array $rows): Here
    {
        $who = [];
        $refs = [];
        foreach ($rows as $row) {
            $person = $this->ledger->who($row->line);
            if ($person !== null) {
                $who[] = $person;
                $refs[] = $this->ref($row);
            }
        }

        return new Here($this->workspace->id, $this->ledger, $who, $refs);
    }

    public function decide(DealRow $row, Here $here): Step
    {
        $row = clone $row; // si el lote se repite, la fila tiene que estar como venía
        $step = new Step($row, $this->ledger->who($row->line) ?? -1, $this->before);
        [$step->pipeline, $step->stage, $state, $problem] = $this->destination($row);
        if ($state === null) {
            $step->outcome = Step::SKIPPED;

            return $step;
        }
        $step->state = $state;
        $step->of = $this->ledger->repeats($row->line);
        if ($step->of !== null) {
            $step->outcome = Step::REPEATED;

            return $step;
        }
        [, $phones, $emails] = $this->ledger->reach($step->who);
        if ($phones === [] && $emails === []) {
            $step->outcome = Step::REJECTED;
            $step->problems = [...$row->problems, (string) ($row->ambiguous ? __('En el archivo de contactos hay varias personas que se llaman así: no supimos cuál es. Escribe su teléfono en esta fila.')
                : __('No trae un teléfono ni un correo que sirva: no habría cómo contactar a esta persona.'))];

            return $step;
        }
        if ($here->brought($this->ref($row))) {
            $step->outcome = Step::KNOWN;

            return $step;
        }

        $step->contact = $here->contact($step->who);
        $this->dates($step, $row);
        $row->in($this->workspace->currency, $this->rates, $step->state === 'open' ? $this->at : ($step->closedAt ?? $this->before));
        $step->owner = $this->owners[Words::group($row->owner)] ?? null;
        if ($step->state === 'lost' && $row->reason !== '') {
            [$step->reasonKey, $step->reason] = $this->lost->brought($this->reasons[Words::group($row->reason)] ?? null, $row->reason);
            $step->why = $this->lost->text($step->reasonKey, $step->reason);
        }
        $step->problems = [...$row->problems, ...($problem !== null ? [$problem] : []), ...$this->shared($step, $here, $phones, $emails), ...$step->problems];
        if ($step->state !== 'open') {
            return $step;
        }

        $step->lead = $step->contact !== null ? $here->open($step->contact) : null;
        $step->outcome = match (true) {
            $step->lead?->import_id === $this->import->id, $step->lead === null && isset($this->opened[$step->who]) => Step::JOINED,
            $step->lead === null => Step::CREATED,
            $this->choices->existing === Choices::KEEP => Step::KEPT,
            default => Step::COMPLETED,
        };

        return $step;
    }

    /** Al revisar no se guarda nada: esa persona ya tendría su venta abierta, y las que siguen se anotarían en ella. */
    public function assume(Step $step): void
    {
        if ($step->outcome === Step::CREATED && $step->state === 'open') {
            $this->opened[$step->who] = true;
        }
    }

    /** La huella con la que se recuerda esa venta. */
    public function ref(DealRow $row): string
    {
        return BlindIndex::value($this->workspace->id, 'lead_import', $row->mark);
    }

    /** @return array{string, list<string>, list<string>} el nombre, los teléfonos y los correos de esa persona en todo el archivo */
    public function reach(int $who): array
    {
        return $this->ledger->reach($who);
    }

    /** @return Generator<int, array<int, string>> */
    private function cells(int $after = 0): Generator
    {
        return StoredRows::read($this->import, 'deals', $this->deals->parts, $after);
    }

    /** @param  array<int, string>  $cells */
    private function read(int $line, array $cells): DealRow
    {
        $row = $this->reader->deal($line, $cells);
        $row->mark = $row->markFor($this->import->source);
        $row->cells = $cells;
        $row->ambiguous = $this->book !== null && ! $this->book->complete($row->person);

        return $row;
    }

    /**
     * A qué embudo y etapa va, y cómo queda: abierta, ganada, perdida o null si no se trae.
     *
     * @return array{string, string, 'open'|'won'|'lost'|null, string|null}
     */
    private function destination(DealRow $row): array
    {
        $target = $this->stages->pipeline($row->pipeline);
        $status = $row->status === '' ? null : ($this->statuses[Words::group($row->status)] ?? Outcomes::of($row->status));
        if ($status === Choices::SKIP) {
            return [$target, '', null, null];
        }
        if ($status === 'won' || $status === 'lost') {
            return [$target, $this->stages->first($target, $status), $status, null];
        }
        $stage = $this->stages->stage($row->pipeline, $row->stage);
        if ($stage === Choices::SKIP) {
            return [$target, '', null, null];
        }
        $first = $this->stages->first($target, 'open');
        if ($stage === null) {
            return [$target, $first, 'open', $row->stage === '' ? null : (string) __('La etapa «:stage» no quedó emparejada: la venta entró en «:first».', ['stage' => $row->stage, 'first' => $this->stages->label($target, $first)])];
        }
        $kind = $this->stages->kind($target, $stage);
        if ($kind === 'won' || $kind === 'lost') {
            return $status === 'open' ? [$target, $first, 'open', null] : [$target, $stage, $kind, null];
        }

        return [$target, $stage, 'open', null];
    }

    /** Cuándo empezó, cuándo se cerró y qué sigue. */
    private function dates(Step $step, DealRow $row): void
    {
        $past = fn (?CarbonImmutable $at): ?CarbonImmutable => $at !== null && $at <= $this->before ? $at : null;
        $step->born = $past($row->created) !== null;
        if ($step->state === 'open') {
            $step->createdAt = $past($row->created) ?? $past($row->updated) ?? $this->before;
            $step->activeAt = $step->createdAt->max($past($row->updated) ?? $step->createdAt);
            $step->next = $row->next;
            if ($row->nextAt !== null) {
                $today = $row->nextAt->setTimezone($this->workspace->timezone)->isSameDay($this->at->setTimezone($this->workspace->timezone));
                $step->nextAt = $row->nextAt >= $this->at ? $row->nextAt : ($today ? $this->at->addHour() : null);
                // Uno que ya pasó no se le pone a nadie como tarea vencida: queda escrito en la nota.
                $step->next = $step->nextAt !== null ? $row->next : null;
            }

            return;
        }
        $said = $past($step->state === 'won' ? $row->won : $row->lost) ?? $past($row->closed);
        $step->dated = $said !== null;
        $step->closedAt = $said ?? $past($row->updated) ?? $past($row->created) ?? $this->before;
        $step->createdAt = ($past($row->created) ?? $step->closedAt)->min($step->closedAt);
        $step->activeAt = $step->closedAt;
        $this->closed = true;
        if ($said === null && $this->dated) {
            $day = $step->closedAt->setTimezone($this->workspace->timezone)->format('d/m/Y');
            $step->problems[] = (string) ($step->state === 'won' ? __('No dice cuándo se ganó: quedó con la fecha :date.', ['date' => $day]) : __('No dice cuándo se perdió: quedó con la fecha :date.', ['date' => $day]));
        }
    }

    /**
     * El teléfono o el correo de la fila que ya es de otra persona, del archivo o de aquí.
     *
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @return list<string>
     */
    private function shared(Step $step, Here $here, array $phones, array $emails): array
    {
        $taken = fn (array $values, array $own, callable $index): bool => array_filter($values, fn (string $value) => ! in_array($value, $own, true) || $here->takenBy($index($value), $step->contact)) !== [];

        return array_values(array_filter([
            $taken($step->row->person->phones, $phones, $here->phoneIndex(...)) ? (string) __('Ese teléfono ya es de otra persona: aquí no se guardó.') : null,
            $taken($step->row->person->emails, $emails, $here->emailIndex(...)) ? (string) __('Ese correo ya es de otra persona: aquí no se guardó.') : null,
        ]));
    }
}
