<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use App\Support\Money\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;

/**
 * De dónde sale una cosa que se guarda en una hoja: sus columnas, qué registros hay y qué dice cada uno hoy. Los valores y sus palabras
 * son los de la app: aquí no se vuelve a decidir qué es una venta ni cuánto vale un cliente interesado.
 *
 * Todo se lee por lotes (una consulta por tabla, nunca una por fila) y dentro del contexto del espacio de trabajo.
 *
 * @phpstan-type Part array{record: string, query: Builder, id: literal-string, at: literal-string, contact: literal-string}
 * @phpstan-type Found array{record: string, id: string, contact_id: string|null, at: string}
 */
abstract class ExportSource
{
    /** @return list<ExportColumn> las que se pueden elegir, en el orden en que se ofrecen; la del código va aparte */
    abstract public function columns(ExportScope $scope): array;

    /**
     * Lo que dice hoy cada registro. El que no está en la respuesta ya no existe.
     *
     * @param  array<string, list<string>>  $ids  por clase de registro
     * @return array<array-key, ExportRecord> por el id del registro
     */
    abstract public function values(ExportScope $scope, array $ids): array;

    /**
     * Las columnas que pueden aparecer después de empezar y entran solas al final (`SheetWriter::grow`): las preguntas de un formulario.
     *
     * @return list<string> sus claves
     */
    public function asked(ExportScope $scope): array
    {
        return [];
    }

    /**
     * Las tablas de donde salen los registros que entran, sin la fecha: la columna que la dice va en `at`.
     *
     * @return list<Part>
     */
    abstract protected function parts(ExportScope $scope): array;

    /**
     * Los que entran, de lo más nuevo a lo más viejo.
     *
     * @return list<Found>
     */
    public function find(ExportScope $scope, int $limit): array
    {
        $found = [];
        foreach ($this->parts($scope) as $part) {
            $rows = $this->dated($scope, $part)->selectRaw($part['id'].' as id, '.$part['contact'].' as contact_id, '.$part['at'].' as at')
                ->orderByRaw($part['at'].' DESC')->orderByRaw($part['id'].' DESC')->limit($limit)->get();
            foreach ($rows as $row) {
                $found[] = ['record' => $part['record'], 'id' => (string) $row->id, 'contact_id' => $row->contact_id !== null ? (string) $row->contact_id : null, 'at' => (string) $row->at];
            }
        }
        usort($found, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return array_slice($found, 0, $limit);
    }

    public function count(ExportScope $scope): int
    {
        return array_sum(array_map(fn (array $part): int => $this->dated($scope, $part)->count(), $this->parts($scope)));
    }

    /** @param Part $part */
    protected function dated(ExportScope $scope, array $part): Builder
    {
        return (clone $part['query'])->whereRaw($part['at'].' >= ?', [$scope->since->utc()->format('Y-m-d H:i:s')]);
    }

    /**
     * @param  iterable<int, string|null>  $ids
     * @return array<string, Contact>
     */
    protected static function people(iterable $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            if ($id !== null && $id !== '') {
                $wanted[$id] = true;
            }
        }

        return $wanted === [] ? [] : Contact::query()->whereIn('id', array_keys($wanted))->get()->keyBy('id')->all();
    }

    /** @return array{name: string|null, phone: string|null, email: string|null, city: string|null} */
    protected static function person(?Contact $contact): array
    {
        $city = $contact?->getAttribute('city');

        return [
            'name' => $contact !== null && $contact->displayName() !== '' ? $contact->displayName() : null,
            'phone' => $contact?->phone, 'email' => $contact?->email, 'city' => is_string($city) && $city !== '' ? $city : null,
        ];
    }

    /**
     * Las cuatro columnas de la persona, con el título de cada una.
     *
     * @return array<string, ExportColumn>
     */
    protected static function personColumns(string $name = 'name', bool $email = true, bool $city = false): array
    {
        return [
            'name' => self::column('name', 'text', true, title: $name),
            'phone' => self::column('phone', 'text', true),
            'email' => self::column('email', 'text', $email),
            'city' => self::column('city', 'text', $city),
        ];
    }

    protected static function column(string $key, string $kind = 'text', bool $chosen = false, int $decimals = 0, ?string $title = null): ExportColumn
    {
        return new ExportColumn($key, (string) __('sheets.columns.'.($title ?? $key)), $kind, $chosen, $decimals);
    }

    protected static function time(ExportScope $scope, ?CarbonInterface $at): ?SheetDate
    {
        return $at === null ? null : SheetDate::time($at->toImmutable()->setTimezone($scope->timezone()));
    }

    protected static function day(ExportScope $scope, ?CarbonInterface $at): ?SheetDate
    {
        return $at === null ? null : SheetDate::day($at->toImmutable()->setTimezone($scope->timezone()));
    }

    /** Un valor de dinero de la base (`Decimal`) como número: entero si no tiene centavos. */
    protected static function money(string|int|float|null $amount): int|float|null
    {
        if ($amount === null || $amount === '') {
            return null;
        }
        $value = (float) Decimal::of($amount);

        return floor($value) === $value && abs($value) < 1e15 ? (int) $value : $value;
    }

    protected static function decimals(string $currency): int
    {
        return OrderActions::decimals($currency);
    }

    /** La palabra de la app para una clave (`imagina_base.origin.form`), o la clave si no hay. */
    protected static function word(string $group, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $word = __($group.'.'.$value);

        return is_string($word) && $word !== $group.'.'.$value ? $word : $value;
    }

    /** De qué canal o anuncio llegó, como en Resultados: «Google Ads», «Búsqueda orgánica». */
    protected static function channel(mixed $value): ?string
    {
        return is_string($value) ? mb_ucfirst((string) self::word('insight.channel', $value)) ?: null : null;
    }
}
