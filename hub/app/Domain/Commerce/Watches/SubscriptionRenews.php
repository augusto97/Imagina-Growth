<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Watches;

use App\Domain\Commerce\Models\StoreSubscription;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\RemindsMoney;
use App\Domain\Flows\Watches\WatchedHorizon;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Una suscripción que se renueva pronto (0.93.0). Solo las que se van a cobrar: ni en pausa, ni cancelada, ni la que pidió cancelar. Si se
 * cobra antes o cambia su fecha, ya no hace falta.
 *
 * Avisa **por lo menos** con esos días: mira hasta la siguiente vez que se podría escribir en horario legal. Así, lo que cumple cinco días un
 * domingo sale el sábado, y no el lunes con cuatro. En México esos cinco días naturales los pide la ley (docs/cumplimiento.md §6).
 */
final class SubscriptionRenews implements RemindsMoney, WatchedHorizon
{
    public const KEY = 'subscription_renews';

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'subscription';
    }

    public function direction(): string
    {
        return self::BEFORE;
    }

    public function span(): array
    {
        return ['units' => ['days'], 'min' => 86400, 'max' => 30 * 86400, 'value' => 5, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return false;
    }

    public function available(Workspace $workspace): bool
    {
        return StoreSubscription::query()->where('status', 'active')->exists();
    }

    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        return [];
    }

    public function choices(Workspace $workspace): array
    {
        return [];
    }

    public function alongside(Workspace $workspace): array
    {
        return [];
    }

    public function data(): array
    {
        return ['suscripcion'];
    }

    public function reminderTable(): string
    {
        return 'store_subscriptions';
    }

    public function like(): string
    {
        return 'subscription.renewed';
    }

    public function horizon(Workspace $workspace, int $seconds, CarbonImmutable $at): CarbonImmutable
    {
        return self::nextChance((string) ($workspace->country ?: 'CO'), $at)->addSeconds($seconds - 1);
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('store_subscriptions')->where('store_subscriptions.workspace_id', $workspace->id)->where('store_subscriptions.status', 'active')
            ->where('store_subscriptions.next_payment_at', '>', now())->whereNotNull('store_subscriptions.contact_id');
        ContactRelationship::onlyBusiness($query, 'store_subscriptions.contact_id');
        if ($only !== null) {
            $query->whereIn('store_subscriptions.id', $only);
        }

        return $query->select(['store_subscriptions.id as thing_id', 'store_subscriptions.contact_id', 'store_subscriptions.next_payment_at as since', 'store_subscriptions.dated_at as born', 'store_subscriptions.site_id']);
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $out = [];
        foreach (StoreSubscription::query()->whereKey($ids)->get() as $s) {
            $out[$s->id] = ['subscription_id' => $s->external_id, 'status' => $s->status, 'next_payment_at' => $s->next_payment_at?->toIso8601ZuluString(),
                'total' => $s->total, 'currency' => $s->currency, 'billing_period' => $s->billing_period];
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('a una suscripción le falten :time para renovarse', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('La suscripción se renovaba en :time', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('store_subscriptions')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'next_payment_at']);
        if ($row === null) {
            return null;
        }

        return match (true) {
            $row->status === 'active' && $row->next_payment_at !== null && $row->next_payment_at > $since->utc()->toDateTimeString() => ['renewed', null],
            $row->status === 'on-hold' => ['subscription_paused', null],
            $row->status !== 'active' => ['subscription_cancelled', null],
            default => ['renewed', null],
        };
    }

    /** La próxima vez que abre el horario legal del país después de esa hora. */
    private static function nextChance(string $country, CarbonImmutable $at): CarbonImmutable
    {
        $open = LegalWindow::isOpen($country, $at) ? $at->setTimezone(LegalWindow::timezoneFor($country))->addDay()->startOfDay() : $at;

        return LegalWindow::nextOpen($country, $open);
    }
}
