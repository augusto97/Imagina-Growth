<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Billing\Consumption\Savings\Tips\EmailReaders;
use App\Domain\Billing\Consumption\Savings\Tips\NeverRead;
use App\Domain\Billing\Consumption\Savings\Tips\OpenChat;
use App\Domain\Billing\Consumption\Savings\Tips\SplitReplies;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\RoundDown;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * «Cómo pagar menos» en Consumo (0.94.0, modulos.md M21, docs/diseno/reglas-y-ritmo.md §7): lo que pasó en el negocio en los últimos 30 días, lo
 * que se ahorraría al mes y de dónde sale.
 *
 * - Las cifras son las de Consumo: lo que costó cada mensaje entregado (`MessageCosts`) y las tarifas de Meta (`WaRateCard`).
 * - **Nunca promete de más.** El ahorro toma la tarifa que menos ahorra de las que rigen en el mes que viene, baja en la misma proporción si Meta
 *   cobró menos de lo estimado (`MetaShare`) y se redondea hacia abajo. Cada mensaje cuenta en un solo consejo y no se da una suma.
 * - Lo que es poca plata no sale: menos de un dólar al mes o del 2 % de lo que se gasta en WhatsApp.
 * - Solo dice. Nada cambia hasta que alguien toca el botón (`UseSavingTip`).
 */
final class SavingsReport
{
    /** @var array<string, class-string<SavingTip>> */
    public const TIPS = ['open_chat' => OpenChat::class, 'never_read' => NeverRead::class, 'email_readers' => EmailReaders::class, 'split_replies' => SplitReplies::class];

    /** Al mes, en dólares. */
    private const WORTH = 1.0;

    /** De lo que se gasta en WhatsApp. */
    private const WORTH_SHARE = 0.02;

    private const TTL = 3600;

    /** Contárselo al equipo una vez basta por estos días. */
    private const TOLD_DAYS = 30;

    public function __construct(private readonly MessageCosts $costs, private readonly SegmentCompiler $compiler, private readonly MetaShare $meta) {}

    /** @return array{days: int, currency: string, meta_check: array{month: string, pct: int}|null, tips: list<array<string, mixed>>} */
    public function handle(Workspace $workspace): array
    {
        /** @var array{days: int, currency: string, meta_check: array{month: string, pct: int}|null, tips: list<array<string, mixed>>} $report */
        $report = Cache::remember(self::key($workspace), self::TTL, fn (): array => $this->build($workspace));
        // Lo que cambia con un botón se mira cada vez: el grupo ya guardado y cuándo se le contó al equipo.
        $report['tips'] = array_map(fn (array $tip): array => $tip + match ($tip['key']) {
            'never_read', 'email_readers' => ['group' => ($group = SavingGroups::existing($tip['key'], $workspace)) !== null ? ['id' => $group->publicId(), 'name' => $group->name] : null],
            'split_replies' => ['told_at' => self::toldAt($workspace)],
            default => [],
        }, $report['tips']);

        return $report;
    }

    public static function forget(Workspace $workspace): void
    {
        Cache::forget(self::key($workspace));
    }

    /** Cuándo se le contó al equipo que un mensaje rinde más que tres, si fue hace poco. */
    public static function toldAt(Workspace $workspace): ?string
    {
        $at = Cache::get("ws:{$workspace->id}:consumption:told");

        return is_string($at) ? $at : null;
    }

    public static function told(Workspace $workspace): void
    {
        Cache::put("ws:{$workspace->id}:consumption:told", now()->toIso8601String(), now()->addDays(self::TOLD_DAYS));
    }

    private static function key(Workspace $workspace): string
    {
        return "ws:{$workspace->id}:consumption:savings:".strtoupper((string) ($workspace->currency ?: 'USD'));
    }

    /** @return array{days: int, currency: string, meta_check: array{month: string, pct: int}|null, tips: list<array<string, mixed>>} */
    private function build(Workspace $workspace): array
    {
        $period = new SavingsPeriod($workspace, CarbonImmutable::now(), $this->costs, $this->compiler);
        $out = ['days' => SavingsPeriod::DAYS, 'currency' => $period->currency, 'meta_check' => null, 'tips' => []];
        $spent = $period->accounts === [] ? 0.0 : ($this->costs->sum($period->billed(), $period->currency)['']['usd'] ?? 0.0);
        if ($spent <= 0.0) {
            return $out;
        }
        $check = $this->meta->of($workspace, $period->now);
        $charged = $check['share'] ?? 1.0;
        try {
            foreach (self::TIPS as $key => $class) {
                try {
                    $found = app($class)->find($period);
                } catch (Throwable $e) {
                    report($e); // los demás consejos sí salen

                    continue;
                }
                $saving = $found === null ? 0.0 : $found['cost']['usd'] * $found['share'] * $charged;
                if ($found === null || $saving < max(self::WORTH, $spent * self::WORTH_SHARE)) {
                    continue;
                }
                $local = $found['cost']['local'];
                $out['tips'][] = [
                    'key' => $key, 'messages' => $found['messages'],
                    'cost' => ['usd' => round($found['cost']['usd'], 2), 'local' => $local === null ? null : round($local, 2)],
                    'saving' => ['usd' => RoundDown::twoFigures($saving), 'local' => $local === null ? null : RoundDown::twoFigures($local * $found['share'] * $charged)],
                    'rates' => $found['rates'],
                ] + $found['facts'];
            }
        } finally {
            $period->close();
        }
        usort($out['tips'], fn (array $a, array $b): int => $b['saving']['usd'] <=> $a['saving']['usd']);
        // Se dice solo si cambió la cuenta.
        $out['meta_check'] = $check !== null && $out['tips'] !== [] && $charged < 0.995 ? ['month' => $check['month'], 'pct' => (int) floor($charged * 100)] : null;

        return $out;
    }
}
