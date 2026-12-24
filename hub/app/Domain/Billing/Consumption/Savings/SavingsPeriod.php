<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Segments\Compiler\CompileContext;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los últimos 30 días de un negocio para «Cómo pagar menos» (0.94.0): los mensajes de WhatsApp que Meta le cobró en sus números oficiales, con
 * lo que costó cada uno (`MessageCosts`, la misma cuenta de Consumo). Lo que salió gratis —la ventana de un anuncio, los primeros mensajes del
 * chat del mes— no está: no hay nada que ahorrar ahí.
 */
final class SavingsPeriod
{
    public const DAYS = 30;

    public readonly CarbonImmutable $since;

    public readonly SavingRates $rates;

    public readonly string $currency;

    /** @var list<string> números de la API oficial: solo ellos le pagan a Meta por mensaje */
    public readonly array $accounts;

    private ?CompileContext $compile = null;

    /** @var array<string, string> la tabla temporal con las personas de cada grupo */
    private array $tables = [];

    public function __construct(
        public readonly Workspace $workspace,
        public readonly CarbonImmutable $now,
        private readonly MessageCosts $costs,
        private readonly SegmentCompiler $compiler,
    ) {
        $this->since = $now->subDays(self::DAYS);
        $this->rates = new SavingRates($now);
        $this->currency = strtoupper((string) ($workspace->currency ?: 'USD'));
        $this->accounts = array_values(array_map('strval', ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)
            ->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->pluck('id')->all()));
    }

    /** Lo que Meta cobró (`messages as m`), con la persona (`contacts as c`): la tarifa es la de su país. */
    public function billed(): Builder
    {
        return DB::table('messages as m')->leftJoin('contacts as c', fn ($j) => $j->on('c.id', '=', 'm.contact_id')->on('c.workspace_id', '=', 'm.workspace_id'))
            ->where('m.workspace_id', $this->workspace->id)->where('m.direction', 'out')->where('m.channel', 'whatsapp')
            ->whereIn('m.channel_account_id', $this->accounts)->whereNotIn('m.source_type', OtherAssistant::ELSEWHERE)
            ->where('m.created_at', '>=', $this->since->utc())->where('m.created_at', '<', $this->now->utc())
            ->where('m.cost_estimated', '>', 0)->where(fn (Builder $q) => $q->whereNotNull('m.delivered_at')->orWhereIn('m.status', ['delivered', 'read']));
    }

    /**
     * Cuántos mensajes son y cuánto costaron, por clave y país. El país va al final de la clave.
     *
     * @param  literal-string  $key  expresión SQL sobre `m` (y `c`)
     * @return list<array{key: string, country: string, messages: int, usd: float, local: float|null}>
     */
    public function totals(Builder $messages, string $key): array
    {
        $by = "CONCAT({$key}, '|', UPPER(COALESCE(c.country, '')))";
        $costs = $this->costs->sum($messages, $this->currency, $by);
        $out = [];
        foreach ((clone $messages)->selectRaw("{$by} AS cost_key, COUNT(*) AS n")->groupBy('cost_key')->get() as $row) {
            $cut = (int) strrpos((string) $row->cost_key, '|');
            $cost = $costs[(string) $row->cost_key] ?? ['usd' => 0.0, 'local' => 0.0];
            // Sin país, el del negocio: así se cobró (`DefaultMessageDispatcher`).
            $out[] = ['key' => substr((string) $row->cost_key, 0, $cut), 'country' => substr((string) $row->cost_key, $cut + 1) ?: strtoupper((string) ($this->workspace->country ?: 'CO')),
                'messages' => (int) $row->n, ...$cost];
        }

        return $out;
    }

    /**
     * Una tabla temporal (`contact_id`) con las personas que cumplen esas condiciones, para cruzarla con sus mensajes. Se arma una vez.
     *
     * @param  array<string, mixed>  $definition  condiciones de un grupo de personas
     */
    public function people(string $name, array $definition): string
    {
        $this->compile ??= new CompileContext($this->workspace);

        return $this->tables[$name] ??= $this->compile->materializeIds($this->compiler->query($definition, $this->compile))[0];
    }

    public function close(): void
    {
        $this->compile?->cleanup();
        $this->tables = [];
    }
}
