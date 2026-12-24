<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Projectors;

use App\Domain\Commerce\Models\StoreSubscription;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Proyección de `subscription.*` en `store_subscriptions` (0.93.0). Cada evento trae la suscripción completa; manda el más nuevo: uno que llega
 * tarde no revive la que se canceló.
 *
 * La importación trae la suscripción como está hoy con la fecha en que se creó. Cuenta como de hace un momento: si mientras tanto llegó un
 * aviso de verdad (se renovó, la canceló), gana ese.
 */
final class SubscriptionProjector
{
    private const IMPORT_MARGIN_MINUTES = 10;

    /** @param  array<string, mixed>  $envelope */
    public function project(string $workspaceId, string $siteId, array $envelope, ?string $contactId): void
    {
        $import = ($envelope['source']['type'] ?? '') === 'import';
        $asOf = $import ? CarbonImmutable::now()->subMinutes(self::IMPORT_MARGIN_MINUTES) : CarbonImmutable::parse((string) $envelope['occurred_at']);
        $this->apply($workspaceId, $siteId, (array) ($envelope['properties'] ?? []), $contactId, $asOf);
    }

    /** @param  array<string, mixed>  $props */
    public function apply(string $workspaceId, string $siteId, array $props, ?string $contactId, CarbonImmutable $asOf): void
    {
        $externalId = (string) ($props['subscription_id'] ?? '');
        if ($externalId === '') {
            return;
        }
        $asOf = $asOf->utc()->startOfSecond();
        $row = StoreSubscription::query()->where('site_id', $siteId)->where('external_id', $externalId)->lockForUpdate()->first()
            ?? new StoreSubscription(['workspace_id' => $workspaceId, 'site_id' => $siteId, 'external_id' => $externalId]);
        if ($row->exists && $row->as_of->gt($asOf)) {
            if ($row->contact_id === null && $contactId !== null) {
                $row->forceFill(['contact_id' => $contactId])->save();
            }

            return;
        }
        $next = self::date($props['next_payment_at'] ?? null);
        $row->fill([
            'contact_id' => $contactId ?? $row->contact_id, 'status' => mb_substr((string) ($props['status'] ?? $row->status ?? ''), 0, 40), 'next_payment_at' => $next,
            'dated_at' => $row->exists && $next !== null && $row->next_payment_at?->equalTo($next) === true ? $row->dated_at : $asOf,
            'total' => is_numeric($props['total'] ?? null) ? (string) $props['total'] : $row->total, 'currency' => is_string($props['currency'] ?? null) ? $props['currency'] : $row->currency,
            'billing_period' => is_string($props['billing_period'] ?? null) ? $props['billing_period'] : $row->billing_period, 'as_of' => $asOf,
        ])->save();
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc()->startOfSecond() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
