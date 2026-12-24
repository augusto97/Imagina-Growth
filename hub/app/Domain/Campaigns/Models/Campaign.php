<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Envío puntual a una audiencia (modulos.md M10, modelo-de-datos.md §5).
 *
 * Estados: draft → scheduled (aprobada) → preparing (0.84.0, arma la lista en segundo plano) → sending → sent; paused y
 * cancelled. Una de WhatsApp puede quedar en awaiting_meta (0.28.0): espera que Meta apruebe su plantilla y se programa sola
 * (`ReleaseAwaitingCampaigns`). Quien cambia el estado usa `moveTo`: la base decide si todavía está donde se cree.
 * `meta_wait`: {since, by} mientras espera; {rejected_at, template, code, message, advice} si volvió a borrador.
 * `audience`: {segments_include[], segments_exclude[], all_contacts, rules_include[], rules_exclude[]}
 * `variants`: [{key: A|B|C|D, template_id, weight}] (A/B); sin variantes usa `template_id`.
 * `ab_config`: {sample_pct, metric: clicks|revenue, wait_hours}.
 * `coupon` (0.34.0): {kind, amount, expires_in_days, minimum_amount, prefix} del cupón único de cada persona
 * (`CampaignCoupon`); null = sin cupón. `stats.coupon`: {failures, paused_until, paused_at} si la tienda no lo crea.
 * `coupon_need` (0.94.0): el cupón solo para quien lo necesita, con su regla y el mensaje de los demás (`WithoutCoupon\CouponNeed`); null = el
 * cupón va para todas las personas.
 * `stats.prepare` (0.84.0): {id, tries} de quien está armando la lista (`CampaignSender::materialize`).
 * `pace` (0.93.0): el ritmo por tandas que eligió la persona (`Pace\Pace`); null = sale de una vez, como siempre. `pace_state`: en qué va
 * (`Pace\CampaignPace`), aparte de `stats` porque varios procesos lo escriben entero.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $channel
 * @property string|null $channel_account_id el número de WhatsApp elegido (0.77.0); null = automático (`WhatsAppSender`)
 * @property string $status
 * @property array<string, mixed> $audience
 * @property string|null $template_id
 * @property list<array{key: string, template_id: string|null, weight?: int}>|null $variants
 * @property array{sample_pct?: int, metric?: string, wait_hours?: int}|null $ab_config
 * @property string|null $winner_variant
 * @property int $holdout_pct
 * @property array<string, mixed>|null $coupon
 * @property array<string, mixed>|null $coupon_need
 * @property CarbonInterface|null $send_at
 * @property string $send_mode
 * @property CarbonInterface|null $send_until «No enviar después de…» (0.78.0); null = sin límite
 * @property int|null $daily_cap a cuántas personas por día (0.78.0); null = a todas de una vez
 * @property array<string, mixed>|null $pace
 * @property array<string, mixed>|null $pace_state
 * @property array<string, mixed>|null $cost_estimate
 * @property array<string, mixed>|null $compliance_check
 * @property array<string, mixed>|null $meta_wait
 * @property array<string, mixed>|null $stats
 * @property string|null $created_by
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Campaign extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cmp';

    public const DRAFT = 'draft';

    public const SCHEDULED = 'scheduled';

    /** «Preparando…» (0.84.0): se arma la lista de personas en segundo plano. Todavía se puede editar, pausar o cancelar. */
    public const PREPARING = 'preparing';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const PAUSED = 'paused';

    public const CANCELLED = 'cancelled';

    /** Espera que Meta apruebe la plantilla de WhatsApp para programarse sola (0.28.0). */
    public const AWAITING_META = 'awaiting_meta';

    public const CHANNELS = ['email', 'whatsapp', 'sms'];

    public const SEND_MODES = ['now', 'scheduled', 'contact_timezone', 'best_time'];

    protected $fillable = [
        'workspace_id', 'name', 'channel', 'channel_account_id', 'status', 'audience', 'template_id', 'variants', 'ab_config', 'winner_variant',
        'holdout_pct', 'coupon', 'coupon_need', 'send_at', 'send_mode', 'send_until', 'daily_cap', 'pace', 'pace_state', 'cost_estimate', 'compliance_check', 'meta_wait', 'stats', 'created_by', 'started_at', 'finished_at',
    ];

    protected $attributes = ['status' => self::DRAFT, 'send_mode' => 'now', 'holdout_pct' => 0, 'audience' => '{}'];

    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'variants' => 'array',
            'ab_config' => 'array',
            'cost_estimate' => 'array',
            'compliance_check' => 'array',
            'meta_wait' => 'array',
            'stats' => 'array',
            'coupon' => 'array',
            'coupon_need' => 'array',
            'holdout_pct' => 'integer',
            'send_at' => 'datetime',
            'send_until' => 'datetime',
            'daily_cap' => 'integer',
            'pace' => 'array',
            'pace_state' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SCHEDULED, self::PREPARING, self::AWAITING_META], true) && $this->started_at === null;
    }

    /** ¿Se puede borrar? Un borrador, o una cancelada que no alcanzó a enviar nada (0.84.0, revisión M29). */
    public function isDeletable(): bool
    {
        return $this->status === self::DRAFT || ($this->status === self::CANCELLED && $this->started_at === null);
    }

    /** ¿Se puede archivar? Solo las que ya terminaron: lo que está en curso tiene que estar a la vista. */
    public function isArchivable(): bool
    {
        return in_array($this->status, [self::SENT, self::CANCELLED], true);
    }

    /**
     * Cambia de estado solo si sigue en uno de estos (0.84.0): lo decide la base, no la copia que alguien leyó hace un rato. Así
     * cancelar, pausar, editar y empezar a enviar nunca se pisan. Deja el modelo al día y devuelve si cambió.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $changes  otras columnas que cambian a la vez
     */
    public function moveTo(string $to, array $from, array $changes = []): bool
    {
        $values = array_map(fn (mixed $v): mixed => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $v, $changes);
        $moved = self::query()->whereKey($this->id)->whereIn('status', $from)->update(['status' => $to, 'updated_at' => now()] + $values) === 1;
        $this->refresh();

        return $moved;
    }

    /** ¿Ya pasó la hora límite de la campaña (o la pasaría a esa hora)? */
    public function isLate(CarbonInterface $at): bool
    {
        return $this->send_until !== null && $at->greaterThan($this->send_until);
    }

    /** ¿Tiene A/B con muestra (el resto espera al ganador)? */
    public function hasAbTest(): bool
    {
        return count($this->variantList()) > 1;
    }

    /**
     * Variantes efectivas: las de A/B o una sola con la plantilla principal.
     *
     * @return list<array{key: string, template_id: string|null, weight: int}>
     */
    public function variantList(): array
    {
        $out = [];
        foreach ((array) $this->variants as $v) {
            if (is_array($v) && isset($v['key'])) {
                $out[] = ['key' => (string) $v['key'], 'template_id' => isset($v['template_id']) ? (string) $v['template_id'] : null, 'weight' => max(1, (int) ($v['weight'] ?? 1))];
            }
        }

        return $out !== [] ? $out : [['key' => 'A', 'template_id' => $this->template_id, 'weight' => 1]];
    }

    public function templateFor(?string $variant): ?string
    {
        foreach ($this->variantList() as $v) {
            if ($v['key'] === $variant) {
                return $v['template_id'];
            }
        }

        return $this->template_id ?? ($this->variantList()[0]['template_id'] ?? null);
    }
}
