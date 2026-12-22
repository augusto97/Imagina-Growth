<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Loyalty\Jobs\SyncTierToSite;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Loyalty\Support\InStore;
use App\Ingest\HubEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Nivel VIP de un contacto (modulos.md M13): el de mayor rango cuyo umbral
 * alcanza en los últimos 12 meses (gasto neto de reembolsos, puntos ganados o
 * pedidos pagados). Si cambia: guarda `contacts.tier_id`, emite `tier.changed`
 * y manda `customer.set_tier` a cada sitio donde el contacto tiene cuenta. Quien
 * se queda sin nivel no emite el evento, pero la tienda sí se entera (0.78.0).
 */
final class EvaluateTier
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly HubEvents $events) {}

    /**
     * @param  Collection<int, LoyaltyTier>|null  $tiers  los niveles del programa (para recorrer muchos contactos)
     * @return array{changed: bool, tier: LoyaltyTier|null}
     */
    public function handle(string $contactId, ?Collection $tiers = null, ?CarbonImmutable $now = null): array
    {
        $program = LoyaltyProgram::query()->first();
        if ($program === null || ! $program->isActive()) {
            return ['changed' => false, 'tier' => null];
        }
        $tiers ??= LoyaltyTier::query()->where('program_id', $program->id)->orderBy('rank')->get();
        $contact = Contact::query()->whereKey($contactId)->first(['id', 'tier_id', 'merged_into_id']);
        if ($contact === null || $contact->getAttribute('merged_into_id') !== null || $tiers->isEmpty()) {
            return ['changed' => false, 'tier' => null];
        }

        $previous = $contact->getAttribute('tier_id');

        return $this->apply($contactId, $previous !== null ? (string) $previous : null, self::metrics($contactId, $now), $tiers);
    }

    /**
     * Decide y guarda el nivel con las métricas ya calculadas (RecalculateAllTiers las trae por lotes con metricsFor).
     *
     * @param  array{spend_12m: float, points_12m: float, orders_12m: float}  $metrics
     * @param  Collection<int, LoyaltyTier>  $tiers
     * @return array{changed: bool, tier: LoyaltyTier|null}
     */
    public function apply(string $contactId, ?string $previousId, array $metrics, Collection $tiers): array
    {
        $next = null;
        foreach ($tiers->sortByDesc('rank') as $tier) {
            if ($metrics[$tier->threshold_type] >= (float) $tier->threshold) {
                $next = $tier;
                break;
            }
        }
        if (($next?->id) === $previousId) {
            return ['changed' => false, 'tier' => $next];
        }
        $previous = $previousId !== null ? $tiers->firstWhere('id', $previousId) : null;
        DB::table('contacts')->where('id', $contactId)->where('workspace_id', $this->current->id())->update(['tier_id' => $next?->id]);

        if ($next !== null) {
            $direction = $previous === null || $next->rank > $previous->rank ? 'up' : 'down';
            try {
                $this->events->emit($this->current->get(), 'tier.changed', [
                    'from' => $previous?->publicId(), 'to' => $next->publicId(),
                    'from_name' => $previous?->name, 'to_name' => $next->name, 'direction' => $direction,
                ], $contactId);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // También cuando se queda sin nivel (0.78.0): la tienda le quita el rol, y con él los precios VIP.
        $this->tellSites([$contactId], $next?->id);

        return ['changed' => true, 'tier' => $next];
    }

    /**
     * Métricas de los últimos 12 meses.
     *
     * @return array{spend_12m: float, points_12m: float, orders_12m: float}
     */
    public static function metrics(string $contactId, ?CarbonImmutable $now = null): array
    {
        return self::metricsFor([$contactId], $now)[$contactId];
    }

    /**
     * Las mismas métricas para muchos contactos en dos consultas agrupadas (0.42.0): antes eran dos por contacto.
     *
     * @param  list<string>  $contactIds
     * @return array<string, array{spend_12m: float, points_12m: float, orders_12m: float}>
     */
    public static function metricsFor(array $contactIds, ?CarbonImmutable $now = null): array
    {
        if ($contactIds === []) {
            return [];
        }
        $workspaceId = app(CurrentWorkspace::class)->id();
        $since = ($now ?? CarbonImmutable::now())->subMonths(12);
        $out = array_fill_keys($contactIds, ['spend_12m' => 0.0, 'points_12m' => 0.0, 'orders_12m' => 0.0]);
        $orders = DB::table('orders')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)
            ->where('is_paid', true)->whereNotIn('status', ['cancelled', 'refunded', 'failed'])->where('paid_at', '>=', $since)
            ->groupBy('contact_id')
            ->selectRaw('contact_id, COUNT(*) AS n, COALESCE(SUM(CASE WHEN total > 0 THEN total_ws * (total - refunded) / total END), 0) AS spend')
            ->get();
        foreach ($orders as $row) {
            $id = (string) $row->contact_id;
            if (isset($out[$id])) {
                $out[$id]['spend_12m'] = round((float) $row->spend, 2);
                $out[$id]['orders_12m'] = (float) $row->n;
            }
        }
        $points = DB::table('loyalty_ledger')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)
            ->where('kind', 'points')->where('status', 'confirmed')->whereNotIn('reason', ['merge', 'redeem_undo'])
            // Una compra en el local anulada (InStore) deja de contar para el nivel.
            ->where(fn ($q) => $q->where('delta', '>', 0)->orWhere('reason', InStore::VOID_REASON))
            ->where('created_at', '>=', $since)->groupBy('contact_id')
            ->selectRaw('contact_id, SUM(delta) AS points')->get();
        foreach ($points as $row) {
            $id = (string) $row->contact_id;
            if (isset($out[$id])) {
                $out[$id]['points_12m'] = max(0.0, (float) $row->points);
            }
        }

        return $out;
    }

    /**
     * Avisa a cada tienda donde estas personas tienen cuenta cuál es su nivel (null = ninguno).
     *
     * @param  list<string>  $contactIds
     */
    public function tellSites(array $contactIds, ?string $tierId): void
    {
        foreach (self::customerRefs($contactIds) as [$siteId, $ref]) {
            SyncTierToSite::dispatch($this->current->id(), $siteId, $ref, $tierId);
        }
    }

    /**
     * @param  list<string>  $contactIds
     * @return list<array{0: string, 1: string}> sitio y customer_ref («wc:77») de cada cuenta de los contactos
     */
    private static function customerRefs(array $contactIds): array
    {
        $out = [];
        foreach (ContactIdentity::query()->whereIn('contact_id', $contactIds)->where('type', 'customer_ref')->pluck('value') as $value) {
            $parts = explode(':', (string) $value, 2);
            if (count($parts) === 2 && $parts[1] !== '') {
                $out[] = [$parts[0], $parts[1]];
            }
        }

        return $out;
    }
}
