<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Http;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\CouponSplit;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Campaigns\WithoutCoupon\PlainMessage;
use App\Domain\Commerce\Coupons\NeedRule;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * El cupón de una campaña, solo para quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6): prenderlo con su regla, ver qué cambiaría
 * con otra, apagarlo y decidir qué reciben los que esperan un mensaje que Meta no aprueba. Ver: viewDashboards; cambiar: manageMarketing.
 */
final class CampaignCouponNeedController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * PUT campaigns/{campaign}/coupon-need {share?, min_orders?, days?, again?}: quienes compran sin descuento reciben el mensaje sin cupón.
     * Lo que no llega de la regla queda como estaba. Propone ese mensaje si no hay uno, o de nuevo con `again`.
     */
    public function update(Request $request, string $campaign, PlainMessage $messages): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        $data = $request->validate(self::rules() + ['again' => ['sometimes', 'boolean']]);
        $userId = auth()->id() !== null ? (string) auth()->id() : null;
        $model = DB::transaction(function () use ($model, $data, $messages, $userId): Campaign {
            $locked = $this->editable($model);
            if (! CampaignCoupon::enabled($locked)) {
                throw ValidationException::withMessages(['coupon' => __('Esta campaña no da ningún cupón: no hay nada que repartir.')]);
            }
            $rule = NeedRule::from(array_map(intval(...), array_intersect_key($data, ['share' => 1, 'min_orders' => 1, 'days' => 1])) + ($locked->coupon_need ?? []), $locked->workspace_id);
            $locked->coupon_need = $rule->toArray() + ($locked->coupon_need ?? []);
            if (CouponNeed::templateId($locked) === null || ($data['again'] ?? false)) {
                CampaignMessages::attach($locked, CouponNeed::PLAIN, $messages->propose($locked, $userId));
            }
            CampaignMessages::resetReview($locked);
            $locked->save();
            CampaignMessages::prune($locked);

            return $locked;
        });
        $this->audit->handle('campaign.coupon_need_on', $model, CouponNeed::rule($model)->toArray(), $this->current->id());

        return response()->json(CampaignPresenter::make($model->refresh(), true));
    }

    /** DELETE campaigns/{campaign}/coupon-need: el cupón vuelve a ir para todas las personas y el otro mensaje se borra. */
    public function destroy(string $campaign): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        if ($model->coupon_need !== null) {
            $model = DB::transaction(function () use ($model): Campaign {
                $locked = $this->editable($model);
                $locked->coupon_need = null;
                CampaignMessages::resetReview($locked);
                $locked->save();
                CampaignMessages::prune($locked);

                return $locked;
            });
            $this->audit->handle('campaign.coupon_need_off', $model, [], $this->current->id());
        }

        return response()->json(CampaignPresenter::make($model->refresh(), true));
    }

    /** POST campaigns/{campaign}/coupon-need/preview {share, min_orders, days}: a cuántos les tocaría cada mensaje con otra regla, sin guardar nada. */
    public function preview(Request $request, string $campaign): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($campaign);
        $rule = NeedRule::from(array_map(intval(...), $request->validate(self::rules('required'))), $this->current->id());
        $split = $model->compliance_check['coupon_split'] ?? null;
        if (! is_array($split) || ! isset($split['cells'])) {
            throw ValidationException::withMessages(['review' => __('La campaña cambió: vuelve a revisarla para ver estas cifras.')]);
        }

        return response()->json(['split' => CampaignPresenter::couponSplit(CouponSplit::with($split, $rule))]);
    }

    /** POST campaigns/{campaign}/coupon-need/waiting {do: coupon|skip|retry}: qué reciben los que esperan un mensaje sin cupón que no se puede enviar. */
    public function waiting(Request $request, string $campaign, PlainGroup $group): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        $data = $request->validate(['do' => ['required', Rule::in(PlainGroup::DECISIONS)]]);
        if (! in_array($model->status, [Campaign::SENDING, Campaign::PAUSED], true)
            || $group->decide($this->current->get(), $model, (string) $data['do'], CarbonImmutable::now()->utc()) === 0) {
            throw ValidationException::withMessages(['status' => __('Ya no hay personas esperando el mensaje sin cupón.')]);
        }

        return response()->json(CampaignPresenter::make($model->refresh(), true));
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $need = 'sometimes'): array
    {
        return [
            // «Más de la mitad», «casi siempre» o «siempre»; con cuántas compras se sabe; cuántos días sin comprar son irse.
            'share' => [$need, 'integer', Rule::in(NeedRule::SHARES)],
            'min_orders' => [$need, 'integer', Rule::in(NeedRule::MIN_ORDERS)],
            'days' => [$need, 'integer', Rule::in(NeedRule::DAYS)],
        ];
    }

    /** La campaña con su fila bloqueada, si todavía se puede editar. */
    private function editable(Campaign $campaign): Campaign
    {
        $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
        if (! $locked->isEditable()) {
            throw ValidationException::withMessages(['status' => __('La campaña ya empezó a enviarse: no se puede editar.')]);
        }

        return $locked;
    }

    private function find(string $publicId): Campaign
    {
        return Campaign::findByPublicId($publicId) ?? abort(404);
    }
}
