<?php

declare(strict_types=1);

namespace App\Domain\Payments\Console;

use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinkEvents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Los enlaces de cobro pendientes (0.51.0), cada 10 minutos:
 *
 * - Si el aviso no llegó, se busca el pago en la pasarela (Mercado Pago: por `external_reference`; Wompi, desde 0.69.9:
 *   las transacciones aprobadas entre la creación y el vencimiento del enlace, por `payment_link_id`).
 *   Cada enlace se revisa cada 10 minutos en sus primeras 2 horas, luego cada hora hasta el día 7 y después cada
 *   `SLOW_HOURS` hasta que vence, otra vez apenas vence y todavía un día más (0.84.0): los enlaces duran hasta 30 días y uno
 *   pagado al final, o que quedó en proceso y se aprobó después, también cuenta.
 * - Una pasarela que no responde se deja para la próxima vuelta tras la primera falla (0.84.0): esperar enlace por enlace
 *   frenaba los pagos de la otra y las tareas que vienen detrás. Cada pasarela tiene su propio cupo por vuelta.
 * - Un enlace pendiente que venció hace más de una hora y ya se buscó queda `expired` (si después llega su pago, igual se
 *   registra). El de una cita con un pago en proceso (un PSE) se sigue revisando hasta `PROCESSING_DAYS` días (0.79.0).
 */
final class CheckPaymentLinksCommand extends Command
{
    /** Hasta este día se busca cada hora; después, cada `SLOW_HOURS`. */
    public const HOURLY_DAYS = 7;

    private const SLOW_HOURS = 6;

    /** Cuánto se sigue buscando el pago de un enlace que ya venció. */
    public const AFTER_EXPIRED_HOURS = 24;

    /** Lo que se le da a un pago en proceso antes de dejar de buscarlo. */
    public const PROCESSING_DAYS = 3;

    /** Cuántos vence por vuelta; lo que falte, en la siguiente (cada 10 minutos). */
    private const EXPIRE_PER_RUN = 1000;

    protected $signature = 'igr:payments:check {--limit=200 : Enlaces por pasarela}';

    protected $description = 'Busca los pagos de los enlaces de cobro sin aviso y vence los enlaces sin pagar';

    public function handle(CurrentWorkspace $current, CheckPaymentLink $check): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $paid = 0;
        $checked = 0;
        foreach (PaymentAccount::PROVIDERS as $provider) {
            $due = $this->due($provider, $limit);
            $checked += $due->count();
            $paid += $this->check($current, $check, $due);
        }
        // Después de buscar: a ninguno se le dice que venció sin haber mirado si lo pagaron.
        $expired = $this->expire($current);
        $this->info("expired={$expired} checked={$checked} paid={$paid}");

        return self::SUCCESS;
    }

    /** @return Collection<int, PaymentLink> los que toca revisar ahora, primero los que llevan más tiempo sin revisar */
    private function due(string $provider, int $limit): Collection
    {
        return PaymentLink::withoutWorkspaceScope()->where('provider', $provider)->whereNotNull('external_id')
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'expired')->where('expires_at', '>=', now()->subHours(self::AFTER_EXPIRED_HOURS))))
            ->where(fn ($q) => $q->whereNull('checked_at')
                ->orWhere('checked_at', '<=', now()->subHours(self::SLOW_HOURS))
                ->orWhere(fn ($q) => $q->where('expires_at', '<=', now())->whereColumn('checked_at', '<', 'expires_at'))
                ->orWhere(fn ($q) => $q->where('status', 'pending')->where('created_at', '>=', now()->subDays(self::HOURLY_DAYS))->where('checked_at', '<=', now()->subHour()))
                ->orWhere(fn ($q) => $q->where('created_at', '>=', now()->subHours(2))->where('checked_at', '<=', now()->subMinutes(10))))
            ->orderBy('checked_at')->limit($limit)->get();
    }

    /** @param Collection<int, PaymentLink> $due de una sola pasarela */
    private function check(CurrentWorkspace $current, CheckPaymentLink $check, Collection $due): int
    {
        $paid = 0;
        $down = false;
        $workspaces = Workspace::query()->whereIn('id', $due->pluck('workspace_id')->unique()->all())->get()->keyBy('id');
        foreach ($due->groupBy('workspace_id') as $workspaceId => $links) {
            $workspace = $workspaces->get($workspaceId);
            if ($workspace === null || $down) {
                continue;
            }
            $current->run($workspace, function () use ($links, $check, &$paid, &$down): void {
                $accounts = PaymentAccount::query()->whereIn('id', $links->pluck('payment_account_id')->unique()->all())->get()->keyBy('id');
                $rejected = [];
                foreach ($links as $link) {
                    /** @var PaymentLink $link */
                    if ($down || isset($rejected[(string) $link->payment_account_id])) {
                        continue;
                    }
                    // Uno que falla por otra cosa no deja a los demás sin revisar: queda anotado y sigue el siguiente.
                    KeepGoing::run('payments.check', function () use ($link, $check, $accounts, &$paid, &$down, &$rejected): void {
                        try {
                            $paid += (int) $check->handle($link, $accounts->get($link->payment_account_id));
                        } catch (PaymentGatewayException $e) {
                            $down = $e->reason === 'unreachable';
                            if ($e->reason === 'invalid_keys') {
                                $rejected[(string) $link->payment_account_id] = true;
                            }
                        }
                    }, ['workspace' => $link->workspace_id, 'link' => $link->id]);
                }
            });
        }

        return $paid;
    }

    /** Vence los que pasaron su hora y ya se buscaron después; si la pasarela no respondió en todo un día, también. */
    private function expire(CurrentWorkspace $current): int
    {
        $expired = 0;
        $overdue = PaymentLink::withoutWorkspaceScope()->where('status', 'pending')->where('expires_at', '<=', now()->subHour())
            ->where(fn ($q) => $q->whereNull('processing_at')->orWhere('processing_at', '<=', now()->subDays(self::PROCESSING_DAYS)))
            ->where(fn ($q) => $q->whereColumn('checked_at', '>=', 'expires_at')->orWhereNull('external_id')->orWhereNotIn('provider', PaymentAccount::PROVIDERS)
                ->orWhere('expires_at', '<=', now()->subHours(self::AFTER_EXPIRED_HOURS)))
            ->orderBy('expires_at')->limit(self::EXPIRE_PER_RUN)->get();
        $workspaces = Workspace::query()->whereIn('id', $overdue->pluck('workspace_id')->unique()->all())->get()->keyBy('id');
        foreach ($overdue->groupBy('workspace_id') as $workspaceId => $links) {
            $workspace = $workspaces->get($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $links, &$expired): void {
                foreach ($links as $link) {
                    // Uno por uno para avisar (0.80.0) y con el candado de `SettlePaymentLink`: si el pago entra ahora, gana él.
                    $done = Cache::lock(RedisKey::for($workspace->id, 'paylink:'.$link->id), 30)->get(function () use ($link): bool {
                        $link->refresh();

                        return $link->isPending() && $link->forceFill(['status' => 'expired'])->save();
                    });
                    if ($done === true) {
                        $expired++;
                        rescue(fn () => PaymentLinkEvents::expired($workspace, $link));
                    }
                }
            });
        }

        return $expired;
    }
}
