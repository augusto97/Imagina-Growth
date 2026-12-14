<?php

declare(strict_types=1);

namespace App\Domain\Segments\OneByOne;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Rfm\RfmSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Models\LeadPipeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * De dónde sale la lista de «Escribirles uno por uno» (0.27.0, K4): un grupo (`sg_…`, sus miembros) o una de las listas
 * de la tienda de «Hoy» (`STORE_KEYS`):
 * - `next_purchase`: la próxima compra que se esperaba (`expected_next_order_at`, de las predicciones) ya pasó, en los
 *   últimos `OVERDUE_DAYS`, y no ha vuelto a comprar.
 * - `vip_risk`: de los que más compran y se están yendo: RFM «No podemos perderlos» o «En riesgo», o riesgo alto de
 *   abandono con gasto alto (`rfm_m` 4 o 5).
 *
 * - `stage:lpl_…:clave` (0.46.0): las personas con un lead abierto en esa etapa del embudo («Escribirles uno por uno»
 *   desde la columna del tablero de leads). Solo etapas abiertas.
 *
 * Solo personas sin fusionar y a las que se les puede escribir algo comercial por su relación (familia, equipo y
 * proveedores, no). Corre con el espacio de trabajo activo: el grupo y los contactos se buscan con su alcance.
 */
final class OneByOneSource
{
    public const NEXT_PURCHASE = 'next_purchase';

    public const VIP_RISK = 'vip_risk';

    public const STORE_KEYS = [self::NEXT_PURCHASE, self::VIP_RISK];

    /** Hasta cuántos días de vencida la próxima compra sigue en «Hoy» (después ya es otra conversación). */
    public const OVERDUE_DAYS = 60;

    /** El prefijo de una etapa del embudo: `stage:lpl_…:clave`. */
    public const STAGE_PREFIX = 'stage:';

    private function __construct(
        public readonly string $key,
        public readonly ?Segment $segment,
        public readonly ?LeadPipeline $pipeline = null,
        public readonly ?string $stage = null,
    ) {}

    /** La fuente por su clave, o null si no existe (o es de otro espacio de trabajo). */
    public static function find(string $key): ?self
    {
        if (in_array($key, self::STORE_KEYS, true)) {
            return new self($key, null);
        }
        if (str_starts_with($key, self::STAGE_PREFIX)) {
            $parts = explode(':', $key, 3);
            $pipeline = count($parts) === 3 ? LeadPipeline::findByPublicId($parts[1]) : null;
            if ($pipeline === null || $pipeline->stage($parts[2]) === null || $pipeline->kindOf($parts[2]) !== 'open') {
                return null;
            }

            return new self($key, null, $pipeline, $parts[2]);
        }
        if (str_starts_with($key, Segment::ID_PREFIX.'_')) {
            $segment = Segment::findByPublicId($key);

            return $segment !== null ? new self($key, $segment) : null;
        }

        return null;
    }

    /** ¿Es una lista de la tienda de «Hoy»? */
    public function isStore(): bool
    {
        return in_array($this->key, self::STORE_KEYS, true);
    }

    /**
     * Las personas de la fuente, en un orden estable para las páginas.
     *
     * @return Builder<Contact>
     */
    public function contacts(?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();
        $query = Contact::query()->whereNull('merged_into_id')
            ->where(fn ($q) => $q->whereNull('relationship')->orWhereNotIn('relationship', ContactRelationship::keysWithout('marketing')));
        $segment = $this->segment;
        if ($segment !== null) {
            $query->whereIn('id', fn ($q) => $q->from('segment_memberships')->select('contact_id')
                ->where('workspace_id', $segment->workspace_id)->where('segment_id', $segment->id))
                ->orderByDesc('last_seen_at');
        } elseif ($this->pipeline !== null) {
            // Las personas con un lead abierto en esa etapa (los del embudo principal pueden no tener `pipeline_id`).
            $pipeline = $this->pipeline;
            $query->whereIn('id', fn ($q) => $q->from('leads')->select('contact_id')
                ->where('workspace_id', $pipeline->workspace_id)->where('stage', $this->stage)->whereNull('won_at')->whereNull('lost_at')
                ->where(fn ($q) => $pipeline->is_default ? $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id') : $q->where('pipeline_id', $pipeline->id)))
                ->orderByDesc('last_seen_at');
        } elseif ($this->key === self::NEXT_PURCHASE) {
            // Se esperaba que volviera (en los últimos días) y no ha comprado desde entonces: lo más reciente, primero.
            $query->where('orders_count', '>=', 1)
                ->whereBetween('expected_next_order_at', [$now->subDays(self::OVERDUE_DAYS), $now])
                ->where(fn ($q) => $q->whereNull('last_order_at')->orWhereColumn('last_order_at', '<', 'expected_next_order_at'))
                ->orderByDesc('expected_next_order_at');
        } else {
            // VIP en riesgo: los que más valen primero.
            $query->where('orders_count', '>=', 1)
                ->where(fn ($q) => $q->whereIn('rfm_segment', [RfmSegment::CantLose->value, RfmSegment::AtRisk->value])
                    ->orWhere(fn ($q) => $q->where('churn_band', 'high')->where('rfm_m', '>=', 4)))
                ->orderByDesc('revenue_total_ws');
        }

        return $query->orderBy('id');
    }

    /** ¿Esta persona está en la lista? (así no se le escribe a cualquiera con la clave de un grupo). */
    public function has(Contact $contact): bool
    {
        return $this->contacts()->reorder()->whereKey($contact->id)->exists();
    }

    public function label(): string
    {
        return match (true) {
            $this->segment !== null => (string) $this->segment->name,
            $this->pipeline !== null => __('Etapa «:stage» · :pipeline', ['stage' => $this->pipeline->stage((string) $this->stage)['label'] ?? (string) $this->stage, 'pipeline' => $this->pipeline->name]),
            $this->key === self::NEXT_PURCHASE => __('Próxima compra vencida'),
            default => __('Clientes VIP en riesgo'),
        };
    }
}
