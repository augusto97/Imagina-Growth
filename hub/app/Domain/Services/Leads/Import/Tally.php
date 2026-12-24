<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * La cuenta de una importación (0.92.0): cuántas filas quedaron en cada lado y las que hay que mirar, con su número y qué pasó.
 *
 * @phpstan-type Issue array{row: string, kind: string, message: string}
 */
final class Tally
{
    /** Cuántas de cada clase se listan en la pantalla; todas van en el archivo para corregir. */
    private const LISTED = 50;

    /** Las que se listan una por una: de las demás basta con cuántas son. */
    private const TOLD = [Step::JOINED, Step::KEPT, Step::REPEATED, Step::REJECTED];

    public const ZERO = ['rows' => 0, 'open' => 0, 'won' => 0, 'lost' => 0, 'completed' => 0, 'joined' => 0, 'kept' => 0, 'repeated' => 0, 'known' => 0, 'skipped' => 0, 'rejected' => 0, 'incomplete' => 0, 'new_people' => 0, 'known_people' => 0];

    /**
     * @param  array<string, int>  $totals
     * @param  list<Issue>  $issues
     */
    public function __construct(private readonly SheetFacts $sheet, public array $totals = self::ZERO, public array $issues = []) {}

    /** Suma la fila y, si hay algo que mirar, devuelve qué decir de ella. */
    public function add(Step $step): ?string
    {
        $this->totals['rows']++;
        $this->totals[$step->outcome === Step::CREATED ? $step->state : $step->outcome]++;
        if ($step->enters() && $step->problems !== []) {
            $this->totals['incomplete']++;
        }
        $message = self::message($step, $this->sheet);
        if ($message === null) {
            return null;
        }
        // La que se anotó en otra y además trae algo por revisar sale en las dos listas: cada una cuadra con su número.
        $kinds = [...$step->enters() && $step->problems !== [] ? ['incomplete'] : [], ...in_array($step->outcome, self::TOLD, true) ? [$step->outcome] : []];
        foreach ($kinds as $kind) {
            if (count(array_filter($this->issues, fn (array $issue) => $issue['kind'] === $kind)) < self::LISTED) {
                $this->issues[] = ['row' => $this->sheet->place($step->row->line), 'kind' => $kind, 'message' => $message];
            }
        }

        return $message;
    }

    private static function message(Step $step, SheetFacts $sheet): ?string
    {
        $said = match ($step->outcome) {
            Step::JOINED => (string) __('Esta persona trae otra venta abierta más reciente: esta quedó escrita en ella.'),
            Step::KEPT => (string) __('Esta persona ya tenía una venta abierta aquí: no se tocó.'),
            Step::REPEATED => (string) __('Es la misma venta de la fila :row.', ['row' => $sheet->place((int) $step->of)]),
            default => null,
        };
        $parts = array_values(array_filter([$said, ...array_unique($step->problems)]));

        return $parts === [] ? null : implode(' ', $parts);
    }
}
