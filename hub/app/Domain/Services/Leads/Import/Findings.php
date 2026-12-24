<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * Lo que dicen las columnas ya elegidas (0.92.0): qué etapas hay en cada embudo y cuántas ventas en cada una, quiénes las atienden, con
 * qué motivos se perdieron, en qué monedas están y si las fechas llevan primero el día o el mes.
 *
 * @phpstan-type StageCount array{pipeline: string, name: string, rows: int, open: int}
 * @phpstan-type Count array{name: string, rows: int}
 */
final class Findings
{
    /** Con más etapas distintas que estas, esa columna no es la de las etapas. */
    public const MAX_STAGES = 60;

    private const LISTED = 200;

    /**
     * @param  string|null  $order  `dmy`, `mdy`, o null si no se sabe y hay que preguntar
     * @param  string|null  $example  una fecha que se puede leer de las dos formas
     * @param  string|null  $decimal  con qué signo separa los decimales la columna del valor
     * @param  list<StageCount>  $stages
     * @param  list<Count>  $statuses
     * @param  list<Count>  $owners
     * @param  list<Count>  $reasons
     * @param  list<Count>  $currencies
     */
    public function __construct(
        public readonly ?string $order,
        public readonly ?string $example,
        public readonly ?string $decimal,
        public readonly array $stages,
        public readonly array $statuses,
        public readonly array $owners,
        public readonly array $reasons,
        public readonly array $currencies,
        public readonly bool $manyStages,
    ) {}

    public static function from(mixed $data): ?self
    {
        return is_array($data) && isset($data['stages']) ? new self($data['order'], $data['example'], $data['decimal'], $data['stages'], $data['statuses'], $data['owners'], $data['reasons'], $data['currencies'], $data['manyStages']) : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * Recorre el archivo una vez, sin interpretar cada fila.
     *
     * @param  iterable<int, array<int, string>>  $rows
     */
    public static function in(iterable $rows, Mapping $mapping, string $today): self
    {
        $order = new DateOrder($today);
        $stages = [];
        $lists = ['status' => [], 'owner' => [], 'lost_reason' => [], 'currency' => []];
        $amounts = [];
        foreach ($rows as $cells) {
            foreach (Fields::DATES as $field) {
                $raw = $mapping->one($cells, $field);
                if ($raw !== '') {
                    $order->see($raw, in_array($field, Fields::PAST, true));
                }
            }
            $pipeline = $mapping->one($cells, 'pipeline');
            $stage = $mapping->one($cells, 'stage');
            $status = $mapping->one($cells, 'status');
            $key = Words::group($pipeline)."\0".Words::group($stage);
            if (isset($stages[$key]) || count($stages) <= self::MAX_STAGES) {
                $stages[$key] ??= ['pipeline' => mb_substr($pipeline, 0, 120), 'name' => mb_substr($stage, 0, 120), 'rows' => 0, 'open' => 0];
                $stages[$key]['rows']++;
                // Una ganada o perdida por su estado no necesita etapa: la suya es la de ganado o perdido.
                $stages[$key]['open'] += in_array(Outcomes::of($status), ['won', 'lost'], true) ? 0 : 1;
            }
            foreach (array_keys($lists) as $field) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $mapping->one($cells, $field)));
                // Un valor sin su moneda también cuenta: hay que saber en cuál está.
                if ($value !== '' || ($field === 'currency' && $mapping->one($cells, 'value') !== '')) {
                    $group = Words::group($value);
                    $lists[$field][$group] ??= ['name' => mb_substr($value, 0, $field === 'lost_reason' ? 300 : 120), 'rows' => 0];
                    $lists[$field][$group]['rows']++;
                }
            }
            if (count($amounts) < 500 && ($amount = $mapping->one($cells, 'value')) !== '') {
                $amounts[] = $amount;
            }
        }

        return new self($order->answer(), $order->example, Amounts::style($amounts), self::sorted(array_values($stages)), self::most($lists['status']), self::most($lists['owner']),
            self::most($lists['lost_reason']), self::most($lists['currency']), count($stages) > self::MAX_STAGES);
    }

    /**
     * El embudo con más ventas primero y, en cada uno, sus etapas de la que empieza a la que cierra: el archivo las trae como caigan.
     *
     * @param  list<StageCount>  $stages
     * @return list<StageCount>
     */
    private static function sorted(array $stages): array
    {
        $size = [];
        foreach ($stages as $stage) {
            $size[Words::group($stage['pipeline'])] = ($size[Words::group($stage['pipeline'])] ?? 0) + $stage['rows'];
        }
        $turn = array_flip(array_keys($size));
        $keys = array_map(function (array $stage) use ($size, $turn): array {
            $pipeline = Words::group($stage['pipeline']);

            return [-$size[$pipeline], $turn[$pipeline], match (Outcomes::of($stage['name'])) {
                'won' => 21, 'lost' => 22, default => $stage['name'] === '' ? 0 : (StageNames::turn($stage['name']) ?? 20),
            }];
        }, $stages);
        uksort($stages, fn (int $a, int $b) => $keys[$a] <=> $keys[$b]);

        return array_values($stages);
    }

    /** ¿Todos los valores dicen en qué moneda están? */
    public function currencyKnown(): bool
    {
        return $this->currencies !== [] && array_filter($this->currencies, fn (array $c) => ! Currencies::says($c['name'])) === [];
    }

    /** @return list<string> los embudos del archivo, primero el más grande; uno vacío si no los nombra */
    public function pipelines(): array
    {
        $names = [];
        foreach ($this->stages as $stage) {
            $names[Words::group($stage['pipeline'])] ??= $stage['pipeline'];
        }

        return array_values($names);
    }

    /** @return list<StageCount> las que tienen ventas abiertas: las demás no hay que emparejarlas */
    public function open(): array
    {
        return array_values(array_filter($this->stages, fn (array $stage) => $stage['open'] > 0));
    }

    /**
     * Los que más se repiten, primero.
     *
     * @param  array<string, Count>  $values
     * @return list<Count>
     */
    private static function most(array $values): array
    {
        usort($values, fn (array $a, array $b) => $b['rows'] <=> $a['rows']);

        return array_slice($values, 0, self::LISTED);
    }
}
