<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Subscriptions\EndSubscription;
use App\Domain\Billing\Subscriptions\SyncSubscription;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Plataforma → Cobros automáticos (0.74.0, solo superadmin): quién paga solo, cuándo le cobran, los pagos por revisar y
 * los últimos pagos en línea.
 */
final class PlatformSubscriptionsController
{
    /** GET /api/platform/subscriptions */
    public function index(BillingGateways $gateways): JsonResponse
    {
        $subscriptions = BillingSubscription::query()
            ->where(fn ($q) => $q->whereIn('status', [...BillingSubscription::LIVE, BillingSubscription::PENDING])
                ->orWhere(fn ($w) => $w->where('status', BillingSubscription::CANCELLED)->where('cancelled_at', '>=', now()->subDays(60))))
            ->orderByRaw("FIELD(status, 'past_due', 'active', 'pending', 'cancelled')")->latest('id')->limit(300)->get();
        $payments = BillingPayment::query()->whereNotIn('status', ['started', 'abandoned'])->latest('id')->limit(50)->get();
        $review = BillingPayment::query()->whereNotNull('review')->whereNull('reviewed_at')->latest('id')->limit(100)->get();
        $all = $payments->merge($review);
        $accounts = Account::query()->whereIn('id', $subscriptions->pluck('account_id')->merge($all->pluck('account_id'))->unique())->get()->keyBy('id');
        $numbers = BillingInvoice::query()->whereIn('id', $all->pluck('invoice_id')->filter()->unique())->pluck('number', 'id');
        $plans = DB::table('plans')->pluck('name', 'id');
        $named = fn (string $id): array => ['account_id' => $accounts->get($id)?->publicId(), 'account' => $accounts->get($id)?->name];
        $payment = fn (BillingPayment $p): array => $p->toPublicArray() + $named($p->account_id) + ['invoice' => $p->invoice_id !== null ? $numbers->get($p->invoice_id) : null];

        return response()->json([
            'gateways' => array_map(fn ($g) => ['key' => $g->name(), 'label' => BillingGateways::label($g->name()), 'test' => $g->test()], $gateways->configured()),
            'subscriptions' => $subscriptions->map(fn (BillingSubscription $s) => $s->toPublicArray() + $named($s->account_id) + [
                'missing_since' => $s->status === BillingSubscription::ACTIVE ? $s->missing_since?->toIso8601String() : null,
                'plan' => (string) ($plans->get($s->plan_id) ?? $s->plan_id),
                // La pasarela todavía no confirma que dejó de cobrar.
                'stopping' => ! $s->live() && $s->status !== BillingSubscription::PENDING && $s->provider_ended_at === null,
                'last_synced_at' => $s->last_synced_at?->toIso8601String(),
            ])->values()->all(),
            'review' => $review->map($payment)->values()->all(),
            'payments' => $payments->map($payment)->values()->all(),
        ]);
    }

    /** POST /api/platform/subscriptions/{subscription}/sync — consultar ahora en la pasarela. */
    public function sync(string $subscription, SyncSubscription $sync): JsonResponse
    {
        $model = BillingSubscription::findByPublicId($subscription) ?? abort(404);
        try {
            $sync->handle($model);
        } catch (BillingGatewayException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('Ya se está revisando. Espera un momento.')], 409);
        }

        return response()->json($model->refresh()->toPublicArray());
    }

    /** POST /api/platform/subscriptions/{subscription}/cancel — deja de cobrar solo; la cuenta sigue con su plan y su factura. */
    public function cancel(Request $request, string $subscription, EndSubscription $end): JsonResponse
    {
        $model = BillingSubscription::findByPublicId($subscription) ?? abort(404);
        if (! $model->live() && $model->status !== BillingSubscription::PENDING) {
            return response()->json(['message' => __('Ese cobro automático ya terminó.')], 422);
        }
        /** @var User $user */
        $user = $request->user();
        try {
            $end->cancel($model, BillingSubscription::TO_INVOICES, 'platform', $user);
        } catch (BillingGatewayException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($model->refresh()->toPublicArray());
    }

    /** POST /api/platform/payments/{payment}/reviewed */
    public function reviewed(string $payment, RecordAuditLog $audit): JsonResponse
    {
        $model = BillingPayment::findByPublicId($payment) ?? abort(404);
        $model->forceFill(['reviewed_at' => now()])->save();
        $audit->handle('platform.payment_reviewed', $model, ['reason' => $model->review, 'amount' => $model->currency.' '.$model->amount], null, $model->account_id);

        return response()->json($model->toPublicArray());
    }
}
