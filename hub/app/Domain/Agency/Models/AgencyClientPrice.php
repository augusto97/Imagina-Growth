<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que la agencia le cobra a un cliente desde una fecha hasta otra (0.94.0, `Agency\Earnings`). Es de la cuenta de la agencia: el negocio va en
 * `client_id`, no en `workspace_id`, para que nada que recorra los datos de un negocio (exportarlos, sus tableros, su API) lo encuentre. Solo lo
 * ve quien es dueño de la agencia (`EarningsDoor`). Un precio nuevo no cambia el de antes: abre otra fila (`ClientPrices`).
 *
 * @property string $id
 * @property string $account_id
 * @property string $client_id
 * @property string $amount
 * @property string $currency
 * @property string $every month | quarter | year
 * @property int $day
 * @property int|null $month
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on desde ese día ya no vale
 * @property string|null $charged_month «Ya le cobré»: el último mes marcado (AAAA-MM)
 * @property CarbonImmutable|null $told_on el último cobro del que se avisó
 * @property CarbonImmutable|null $created_at
 */
class AgencyClientPrice extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'acp';

    public const MONTH = 'month';

    public const QUARTER = 'quarter';

    public const YEAR = 'year';

    /** Cada cuánto se cobra, en meses. */
    public const EVERY = [self::MONTH => 1, self::QUARTER => 3, self::YEAR => 12];

    protected $fillable = ['account_id', 'client_id', 'amount', 'currency', 'every', 'day', 'month', 'starts_on', 'ends_on', 'charged_month', 'told_on'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'day' => 'integer', 'month' => 'integer', 'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'told_on' => 'immutable_date', 'created_at' => 'immutable_datetime'];
    }

    /** La parte de un mes: lo del trimestre entre tres, lo del año entre doce. */
    public function monthly(): string
    {
        return Decimal::div((string) $this->amount, self::EVERY[$this->every] ?? 1);
    }

    /** El día de cobro en ese mes (AAAA-MM-DD); en un mes más corto, el último. */
    public function dayIn(string $month): string
    {
        $first = CarbonImmutable::parse($month.'-01', 'UTC');

        return $month.'-'.str_pad((string) min($this->day, $first->daysInMonth), 2, '0', STR_PAD_LEFT);
    }

    /** ¿En ese mes se le cobra? Un trimestre o un año, solo en los suyos. */
    public function chargesIn(string $month): bool
    {
        $every = self::EVERY[$this->every] ?? 1;

        return $every === 1 || ((int) substr($month, 5, 2) - (int) $this->month) % $every === 0;
    }

    /** ¿Vale ese día? */
    public function covers(string $date): bool
    {
        return $this->starts_on->toDateString() <= $date && ($this->ends_on === null || $date < $this->ends_on->toDateString());
    }
}
