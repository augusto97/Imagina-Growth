<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Http;

use App\Domain\Approvals\Http\ApprovalPresenter;
use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;

/** Forma JSON de una campaña para la SPA. */
final class CampaignPresenter
{
    public const TEMPLATE_PREFIX = 'tpl';

    /** @return array<string, mixed> */
    public static function make(Campaign $c, bool $detail = false): array
    {
        $data = [
            'id' => $c->publicId(),
            'name' => $c->name,
            'channel' => $c->channel,
            'status' => $c->status,
            // Qué se puede hacer con ella en la lista (0.84.0, revisión M29).
            'archived' => $c->archived_at !== null,
            'can_archive' => $c->isArchivable(),
            'can_delete' => $c->isDeletable(),
            'send_mode' => $c->send_mode,
            'send_at' => $c->send_at?->toIso8601String(),
            'send_until' => $c->send_until?->toIso8601String(),
            'daily_cap' => $c->daily_cap,
            // Por tandas, al ritmo del equipo (0.93.0): el elegido; en qué va lo dice `GET campaigns/{id}/pace`.
            'pace' => $c->pace,
            'started_at' => $c->started_at?->toIso8601String(),
            'finished_at' => $c->finished_at?->toIso8601String(),
            'holdout_pct' => $c->holdout_pct,
            'is_ab' => $c->hasAbTest(),
            'winner_variant' => $c->winner_variant,
            // Un empate no es una ganadora (0.78.0): `winner`, `tie` o `no_data`; null en las de antes.
            'ab_outcome' => $c->stats['ab']['outcome'] ?? null,
            // Una revisión guardada antes de la 0.84.0 no trae `will_receive`.
            'recipients_estimate' => $c->compliance_check['will_receive'] ?? $c->compliance_check['will_send'] ?? null,
            'cost_estimate_usd' => ($c->cost_estimate['unpriced'] ?? false) ? null : ($c->cost_estimate['total_usd'] ?? null),
            'summary' => $c->stats['summary'] ?? null,
            'meta_wait' => $c->meta_wait,
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $data += [
                'audience' => $c->audience,
                'template_id' => self::template($c->template_id),
                // El número de WhatsApp elegido (0.77.0); null = automático.
                'channel_account_id' => $c->channel_account_id === null ? null : PrefixedId::encode(ChannelAccount::ID_PREFIX, $c->channel_account_id),
                'variants' => array_map(fn (array $v) => ['key' => $v['key'], 'template_id' => self::template($v['template_id']), 'weight' => $v['weight']], $c->variants === null ? [] : $c->variantList()),
                'ab_config' => $c->ab_config,
                // Cupón único por persona (0.34.0): las reglas y, si la tienda falló, `{failures, paused_until, paused_at}`.
                'coupon' => $c->coupon,
                'coupon_state' => $c->stats['coupon'] ?? null,
                // El cupón solo para quien lo necesita (0.94.0): la regla, si salen ya los del cupón y quiénes esperan su mensaje.
                'coupon_need' => CouponNeed::enabled($c) ? CouponNeed::rule($c)->toArray() + ['later' => CouponNeed::later($c), 'waiting' => PlainGroup::present($c)] : null,
                // Detenida por el canal, la plantilla o el plan (0.77.0): `{reason, message, at, auto, ready}`.
                'hold' => $c->status === Campaign::PAUSED ? HoldCampaign::present($c) : null,
                'cost_estimate' => $c->cost_estimate,
                'compliance_check' => $c->compliance_check === null ? null : self::compliance($c->compliance_check),
                'editable' => $c->isEditable(),
                // El mensaje de cada variante (0.62.0): `owned` = es de la campaña; false = una plantilla de Plantillas de antes.
                'messages' => CampaignMessages::present($c),
                // Cómo va la aprobación del cliente y qué le toca a quien mira (0.94.0). En la lista y el calendario, el estado va en lote.
                ...ApprovalPresenter::detail(app(CurrentWorkspace::class)->get(), $c, auth()->id() === null ? null : (string) auth()->id()),
            ];
        }

        return $data;
    }

    /**
     * La revisión sin lo que solo usan la cuenta de cuándo termina (`Pace\PaceAudience`) y la de quién compra sin descuento (`CouponSplit`).
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    public static function compliance(array $check): array
    {
        if (is_array($check['coupon_split'] ?? null)) {
            $check['coupon_split'] = self::couponSplit($check['coupon_split']);
        }

        return array_diff_key($check, ['waves' => true, 'paced_out' => true]);
    }

    /**
     * @param  array<string, mixed>  $split
     * @return array<string, mixed>
     */
    public static function couponSplit(array $split): array
    {
        return array_diff_key($split, ['cells' => true, 'as_of' => true]);
    }

    public static function template(?string $id): ?string
    {
        return $id === null ? null : PrefixedId::encode(self::TEMPLATE_PREFIX, $id);
    }

    /** Acepta `tpl_…` o el ULID interno; devuelve el interno. */
    public static function templateKey(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        return PrefixedId::decode(self::TEMPLATE_PREFIX, $id) ?? (PrefixedId::isUlid($id) ? $id : null);
    }
}
