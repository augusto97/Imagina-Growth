<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/** Una venta del archivo, ya entendida: los valores como números, las fechas como instantes y la persona con sus teléfonos en E.164. */
final class DealRow
{
    public ?string $id = null;

    public ?string $title = null;

    /** Como los nombra el archivo; vacíos si no los trae. */
    public string $pipeline = '';

    public string $stage = '';

    public string $status = '';

    /** Con dos decimales, en `$currency`; null sin valor. */
    public ?string $value = null;

    public ?string $currency = null;

    /** El valor como venía, si no estaba en la moneda del negocio: va en la nota. */
    public ?string $original = null;

    public string $owner = '';

    public ?string $service = null;

    public string $source = '';

    public ?CarbonImmutable $created = null;

    public ?CarbonImmutable $updated = null;

    /** El cierre: el que fue, si se ganó o se perdió; el que se esperaba, si sigue abierta. */
    public ?CarbonImmutable $closed = null;

    public ?CarbonImmutable $won = null;

    public ?CarbonImmutable $lost = null;

    public string $reason = '';

    public ?string $next = null;

    public ?CarbonImmutable $nextAt = null;

    /** @var list<string> */
    public array $notes = [];

    /** @var list<array{string, string}> las columnas que no tienen un lugar aquí: su título y lo que traen */
    public array $extra = [];

    /** @var list<string> lo que no se entendió de la fila, en palabras */
    public array $problems = [];

    /** En el archivo de contactos hay varias personas con ese nombre: no se sabe cuál es. */
    public bool $ambiguous = false;

    /** Con qué se reconoce esta venta si vuelve a venir (`markFor`). */
    public string $mark = '';

    /** @var array<int, string> como venía, para el archivo de las que hay que revisar */
    public array $cells = [];

    public function __construct(public readonly int $line, public readonly Person $person) {}

    /**
     * La huella de la venta, para no traerla dos veces. En un programa conocido basta su identificador; en una hoja de cálculo la columna
     * «ID» puede ser cualquier cosa (la cédula, un consecutivo), así que cuenta todo lo que dice.
     */
    public function markFor(string $source): string
    {
        if ($this->id !== null && ! in_array($source, ['sheet', 'other'], true)) {
            return $source."\0".$this->id;
        }

        return implode("\0", [$this->id, $this->person->phones[0] ?? $this->person->emails[0] ?? $this->person->ids[0] ?? Words::key($this->person->name()), Words::key((string) $this->title), $this->created?->toDateString(),
            $this->value, Words::key($this->pipeline), Words::key($this->stage), Words::key($this->status), Words::key((string) $this->service)]);
    }

    /**
     * Deja el valor en la moneda del negocio, con la tasa de ese día. Si a esa fecha no la había, queda sin valor y lo que decía va a la
     * nota: con una tasa de otro año la cifra sería inventada (en bolívares, unas semanas la cambian por completo).
     */
    public function in(string $currency, ExchangeRates $rates, CarbonImmutable $when): void
    {
        if ($this->value === null) {
            return;
        }
        if ($this->currency !== null && $this->currency !== $currency) {
            $this->original = $this->currency.' '.rtrim(rtrim(number_format((float) $this->value, 2, ',', '.'), '0'), ',');
            $rate = $rates->rate($this->currency, $currency, $when);
            $this->value = $rate === null ? null : number_format((float) $this->value * $rate, 2, '.', '');
            if ($this->value === null) {
                $this->problems[] = (string) __('El valor venía en :currency y no tenemos la tasa de ese día: quedó escrito en la nota.', ['currency' => $this->currency]);
            }
        }
        $this->currency = $currency;
        if ((float) $this->value > Amounts::MAX) {
            $this->problems[] = (string) __('El valor es demasiado grande para ser un precio: entró sin él.');
            $this->value = null;
        }
    }

    /** Lo último que se sabe de ella: con esto se escoge cuál de dos abiertas de la misma persona sigue. */
    public function latest(): int
    {
        return ($this->updated ?? $this->created)?->getTimestamp() ?? 0;
    }
}
