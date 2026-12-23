<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Queries;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Onsite\Actions\SubmitWidget;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Tus cupones» (0.84.0): los que la persona tiene sin usar en esa tienda, vengan de un canje, un formulario, un referido, un
 * flujo o una campaña, y los que la tienda todavía está creando. Sin los de saldo (viven un día y los pone el checkout) ni los
 * códigos de los creadores.
 */
final class MyCoupons
{
    private const SOURCES = ['loyalty', 'widget', 'referral', 'flow', 'campaign', 'inbox'];

    private const LIMIT = 10;

    /**
     * El primero en vencer va primero.
     *
     * @return list<array{id: string, code: string|null, description: string, expires_at: string|null, status: 'ready'|'pending', reward_id: string|null}>
     */
    public static function for(Workspace $workspace, Site $site, Contact $contact): array
    {
        $coupons = self::unused($contact)->where('site_id', $site->id)->orderByRaw('expires_at is null, expires_at')->limit(self::LIMIT)->get();
        if ($coupons->contains(fn (CouponIssued $c): bool => (bool) ($c->rules['first_purchase_only'] ?? false)) && WidgetCoupons::hasBought($contact)) {
            // La tienda se lo rechazaría.
            $coupons = $coupons->reject(fn (CouponIssued $c): bool => (bool) ($c->rules['first_purchase_only'] ?? false));
        }
        $rewards = LoyaltyReward::query()->whereIn('id', $coupons->where('source_type', 'loyalty')->pluck('source_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $currency = $site->currency ?: $workspace->currency;

        $out = [];
        foreach ($coupons as $c) {
            $reward = $c->source_type === 'loyalty' ? $rewards->get($c->source_id) : null;
            $out[] = [
                'id' => $c->publicId(),
                'code' => $c->status === 'active' ? $c->code : null,
                'description' => $reward instanceof LoyaltyReward ? $reward->name : SubmitWidget::describe($c->kind, $c->amount, $currency, $c->rules['minimum_amount'] ?? null),
                'expires_at' => $c->expires_at?->copy()->setTimezone($site->timezone ?: ($workspace->timezone ?: 'America/Bogota'))->toDateString(),
                'status' => $c->status === 'active' ? 'ready' : 'pending',
                'reward_id' => $reward instanceof LoyaltyReward ? $reward->publicId() : null,
            ];
        }

        return $out;
    }

    /** El de esa recompensa que la persona todavía no usa, o el que la tienda está creando: pedirlo otra vez es ver ese. */
    public static function ofReward(string $contactId, LoyaltyReward $reward, ?string $siteId): ?CouponIssued
    {
        $contact = Contact::query()->find($contactId);

        return $contact === null ? null : self::unused($contact)->where('source_type', 'loyalty')->where('source_id', $reward->id)
            ->when($siteId !== null, fn (Builder $q) => $q->where('site_id', $siteId))->orderByDesc('id')->first();
    }

    /** @return Builder<CouponIssued> */
    private static function unused(Contact $contact): Builder
    {
        return CouponIssued::query()->whereIn('contact_id', ExportContactData::contactIds($contact))->whereIn('status', ['active', 'pending'])
            ->whereIn('source_type', self::SOURCES)->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
