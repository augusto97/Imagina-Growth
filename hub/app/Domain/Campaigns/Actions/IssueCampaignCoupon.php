<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * El cupón único de un destinatario de campaña (0.34.0, revisión de módulos M13). Idempotente: si el destinatario ya
 * tiene uno vigente (`campaign_recipients.coupon_id`) o la tienda ya creó uno para esa campaña y persona (un proceso que
 * murió entre crearlo y guardarlo), se reutiliza; si no, lo crea `CouponIssuer` con el comando firmado `coupon.create`.
 * Un cupón que ya venció (el envío se aplazó más días que su vigencia) se cambia por uno nuevo.
 */
final class IssueCampaignCoupon
{
    public function __construct(private readonly CouponIssuer $issuer) {}

    /**
     * @return array{codigo: string, descuento: string, vence: string}
     *
     * @throws CouponIssueException
     */
    public function handle(Workspace $workspace, Campaign $campaign, CampaignRecipient $recipient, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $rules = CampaignCoupon::normalize($campaign->coupon);
        if ($rules === null) {
            throw new CouponIssueException(__('La campaña no tiene cupón.'));
        }
        $coupon = $this->existing($campaign, $recipient, $now) ?? $this->issuer->issue(new CouponSpec(
            kind: $rules['kind'],
            amount: $rules['amount'],
            sourceType: 'campaign',
            sourceId: $campaign->id,
            contactId: $recipient->contact_id,
            expiresInDays: $rules['expires_in_days'],
            prefix: $rules['prefix'],
            minimumAmount: $rules['minimum_amount'],
            description: __('Campaña «:name»', ['name' => mb_substr($campaign->name, 0, 120)]),
        ));
        if ($recipient->coupon_id !== $coupon->id) {
            $recipient->forceFill(['coupon_id' => $coupon->id])->save();
        }

        return CampaignCoupon::context($coupon, $workspace);
    }

    private function existing(Campaign $campaign, CampaignRecipient $recipient, CarbonImmutable $now): ?CouponIssued
    {
        $query = CouponIssued::query()->where('workspace_id', $campaign->workspace_id)->where('status', 'active')->where('contact_id', $recipient->contact_id)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        if ($recipient->coupon_id !== null) {
            $own = (clone $query)->whereKey($recipient->coupon_id)->first();
            if ($own !== null) {
                return $own;
            }
        }

        return $query->where('source_type', 'campaign')->where('source_id', $campaign->id)->orderByDesc('created_at')->first();
    }
}
