<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\InvoicePdf;
use App\Domain\Billing\Invoices\InvoiceRun;
use App\Domain\Billing\Invoices\InvoiceSuggestion;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Invoices\IssueMonthInvoices;
use App\Domain\Billing\Invoices\MonthInvoicesBusy;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\PlanChangeRequest;
use App\Domain\Billing\Plans\AssignPlan;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Platform\PlatformAlerts;
use App\Domain\Billing\Platform\PlatformHealth;
use App\Domain\Billing\Queries\PlatformSummary;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\SetBillingStatus;
use App\Domain\Billing\Usage\UsageCalculator;
use App\Domain\Billing\Usage\UsageSummary;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Panel interno de la plataforma (hub/CLAUDE.md §16, solo superadmin): cuentas y
 * espacios con plan, uso y estado de cobro; salud técnica; asignación de plan;
 * módulos forzados por espacio; facturas y pedidos de cambio de plan.
 * Toda acción queda en audit_logs.
 */
final class PlatformController
{
    public function __construct(private readonly PlanResolver $plans, private readonly RecordAuditLog $audit) {}

    /** GET /api/platform/overview */
    public function overview(UsageSummary $usage, PlatformAlerts $alerts): JsonResponse
    {
        $accounts = Account::query()->orderBy('name')->limit(300)->get();
        $workspaces = Workspace::query()->whereIn('account_id', $accounts->pluck('id'))->orderBy('name')->get()->groupBy('account_id');
        $billing = DB::table('accounts')->whereIn('id', $accounts->pluck('id'))->get(['id', 'billing_status', 'grace_ends_at', 'trial_ends_at', 'billing_cycle', 'billing_manual_at', 'billing_manual_until', 'billing_manual_reason', 'billing_manual_by'])->keyBy('id');
        $people = User::query()->whereIn('id', $billing->pluck('billing_manual_by')->filter()->unique())->pluck('name', 'id');
        $annual = BillingInvoice::query()->whereIn('account_id', $accounts->pluck('id'))->whereNotIn('status', BillingInvoice::CLOSED_UNPAID)->where('months', '>', 1)
            ->orderBy('period')->get(['id', 'account_id', 'period', 'months'])->keyBy('account_id');
        $subscriptions = BillingSubscription::query()->live()->whereIn('account_id', $accounts->pluck('id'))->orderBy('activated_at')->get()->keyBy('account_id');
        $invoices = DB::table('billing_invoices')->whereIn('account_id', $accounts->pluck('id'))->whereIn('status', ['sent', 'overdue'])
            ->selectRaw("account_id, SUM(status = 'overdue') AS overdue, COUNT(*) AS open_count")->groupBy('account_id')->get()->keyBy('account_id');
        $overrides = DB::table('workspace_feature_overrides')->get()->groupBy('workspace_id');
        // El uso de todos los espacios en dos consultas (antes, dos por espacio).
        $summaries = $usage->forMany($workspaces->flatten(1)->values());

        $rows = $accounts->map(function (Account $account) use ($annual, $subscriptions, $workspaces, $billing, $people, $invoices, $overrides, $summaries) {
            $b = $billing->get($account->id);
            $inv = $invoices->get($account->id);

            return [
                'id' => $account->publicId(), 'name' => $account->name, 'type' => $account->type->value, 'plan_id' => $account->plan_id,
                // Sin plan asignado rige el plan por defecto (S3).
                'effective_plan_id' => $account->plan_id ?: PlanCatalog::defaultPlanId(),
                'billing_status' => (string) ($b->billing_status ?? BillingStatus::ACTIVE),
                'billing_cycle' => (string) ($b->billing_cycle ?? PlanPricing::MONTHLY),
                // Hasta qué mes pagó con una factura anual, si todavía cubre algo.
                'paid_until' => self::paidUntil($annual->get($account->id)),
                // El cobro automático (0.74.0): cambiar el plan aquí no cambia lo que se le cobra.
                'subscription' => $subscriptions->get($account->id)?->toPublicArray(),
                'grace_ends_at' => isset($b->grace_ends_at) ? CarbonImmutable::parse((string) $b->grace_ends_at)->toIso8601String() : null,
                'trial_ends_at' => isset($b->trial_ends_at) ? CarbonImmutable::parse((string) $b->trial_ends_at)->toIso8601String() : null,
                // Puesto a mano (0.81.0): por quién, por qué y hasta cuándo; null: se rige por sus facturas y su volumen.
                'by_hand' => $b !== null ? BillingStatus::byHandArray($b, isset($people[$b->billing_manual_by]) ? (string) $people[$b->billing_manual_by] : null) : null,
                'open_invoices' => (int) ($inv->open_count ?? 0), 'overdue_invoices' => (int) ($inv->overdue ?? 0),
                'workspaces' => $workspaces->get($account->id, collect())->map(function (Workspace $ws) use ($summaries, $overrides) {
                    $summary = $summaries[$ws->id];

                    return [
                        'id' => $ws->publicId(), 'name' => $ws->name,
                        // Frenado solo él por pasarse del volumen de su plan (0.81.0).
                        'usage_status' => $ws->getAttribute('usage_status'), 'usage_grace_ends_at' => $ws->usage_grace_ends_at?->toIso8601String(),
                        'usage' => $summary['meters'][0], 'ai' => $summary['meters'][count($summary['meters']) - 1],
                        'overrides' => $overrides->get($ws->id, collect())->mapWithKeys(fn ($o) => [(string) $o->feature => (bool) $o->enabled])->all(),
                    ];
                })->values()->all(),
            ];
        })->all();

        $requests = PlanChangeRequest::query()->where('status', 'pending')->latest()->limit(50)->get();
        $names = Account::query()->whereIn('id', $requests->pluck('account_id')->unique())->get()->keyBy('id');
        $noPlan = PlanCatalog::noPlanId();

        return response()->json([
            // Copias, colas u Horizon con un problema (0.77.0): el punto rojo de «Instalación».
            'alerts' => $alerts->current(),
            'accounts' => $rows,
            'annual_discount_pct' => PlanPricing::annualDiscountPct(),
            'plans' => Plan::query()->orderByRaw('archived_at IS NOT NULL')->orderBy('price_usd')->get()->map(fn (Plan $p) => $p->toPublicArray() + ['public' => $p->public, 'no_plan' => $p->id === $noPlan])->all(),
            'modules' => PlanCatalog::modules(),
            'plan_requests' => $requests->map(fn (PlanChangeRequest $r) => [
                'id' => $r->publicId(), 'account_id' => $names->get($r->account_id)?->publicId(), 'account' => $names->get($r->account_id)?->name,
                'from_plan' => $r->from_plan, 'to_plan' => $r->to_plan, 'billing_cycle' => $r->billing_cycle, 'note' => $r->note, 'created_at' => $r->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /** GET /api/platform/summary — el resumen del negocio de la plataforma (0.34.0, A14). */
    public function summary(PlatformSummary $summary): JsonResponse
    {
        return response()->json($summary->handle());
    }

    /** GET /api/platform/health */
    public function health(PlatformHealth $health): JsonResponse
    {
        return response()->json($health->snapshot());
    }

    /** PUT /api/platform/accounts/{account}/plan */
    public function assignPlan(Request $request, string $account): JsonResponse
    {
        $model = $this->account($account);
        // El plan que ya tiene se puede reenviar aunque esté archivado (al cambiar solo la forma de pago). «Sin plan» no es un plan que
        // se asigne (0.98.0): es dejarla sin ninguno.
        if ($request->input('plan_id') !== null && $request->input('plan_id') === PlanCatalog::noPlanId()) {
            $request->merge(['plan_id' => null]);
        }
        $data = $request->validate([
            'plan_id' => ['present', 'nullable', 'string', $request->input('plan_id') === $model->plan_id ? 'max:40' : Rule::exists('plans', 'id')->whereNull('archived_at')],
            'billing_cycle' => ['nullable', Rule::in(PlanPricing::CYCLES)],
        ]);
        $this->applyPlan($model, $data['plan_id'], $request->user(), $data['billing_cycle'] ?? null);

        return response()->json(['id' => $model->publicId(), 'plan_id' => $data['plan_id'], 'billing_cycle' => $model->refresh()->billing_cycle]);
    }

    /**
     * PUT /api/platform/accounts/{account}/billing-status {status: auto|trial|active|grace|suspended, reason?, until?, grace_days?}
     * — el estado puesto a mano, con motivo y hasta cuándo (0.81.0, `SetBillingStatus`).
     */
    public function setBillingStatus(Request $request, string $account, SetBillingStatus $set): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate([
            'status' => ['required', Rule::in(SetBillingStatus::OPTIONS)],
            'reason' => ['nullable', 'string', 'max:200', 'required_if:status,active,grace,suspended'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after:today', 'before_or_equal:+2 years', 'required_if:status,trial'],
            'grace_days' => ['nullable', 'integer', 'min:1', 'max:60'],
        ], ['reason.required_if' => __('Escribe el motivo: queda en la ficha del cliente.'), 'until.required_if' => __('Elige hasta cuándo va la prueba.')]);
        /** @var User $user */
        $user = $request->user();
        $status = $set->handle($model, $data['status'], $user, $data['reason'] ?? null,
            isset($data['until']) ? CarbonImmutable::parse($data['until'])->endOfDay() : null, isset($data['grace_days']) ? (int) $data['grace_days'] : null);

        return response()->json(['id' => $model->publicId(), 'billing_status' => $status]);
    }

    /** PUT /api/platform/workspaces/{workspace}/features/{feature} — enabled: true | false | null (quitar). */
    public function setFeature(Request $request, string $workspace, string $feature): JsonResponse
    {
        $ws = Workspace::findByPublicId($workspace) ?? abort(404);
        abort_unless(in_array($feature, PlanCatalog::modules(), true), 404);
        $data = $request->validate(['enabled' => ['present', 'nullable', 'boolean'], 'reason' => ['nullable', 'string', 'max:255']]);
        /** @var User $user */
        $user = $request->user();
        if ($data['enabled'] === null) {
            DB::table('workspace_feature_overrides')->where('workspace_id', $ws->id)->where('feature', $feature)->delete();
        } else {
            DB::table('workspace_feature_overrides')->upsert([[
                'workspace_id' => $ws->id, 'feature' => $feature, 'enabled' => (bool) $data['enabled'], 'set_by' => $user->id,
                'reason' => $data['reason'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]], ['workspace_id', 'feature'], ['enabled', 'set_by', 'reason', 'updated_at']);
        }
        $this->plans->refresh($ws);
        $this->audit->handle('platform.feature_override', $ws, ['feature' => $feature, 'enabled' => $data['enabled']], $ws->id, (string) $ws->account_id);

        return response()->json(['workspace_id' => $ws->publicId(), 'feature' => $feature, 'enabled' => $this->plans->moduleAllowed($ws, $feature), 'override' => $data['enabled']]);
    }

    /** GET /api/platform/accounts/{account}/invoice-draft — líneas sugeridas para facturar. */
    public function invoiceDraft(string $account): JsonResponse
    {
        $model = $this->account($account);
        $ws = Workspace::query()->where('account_id', $model->id)->orderBy('created_at')->first();

        $period = $ws !== null ? UsageCalculator::currentPeriod($ws) : now()->format('Y-m');
        $suggestion = InvoiceSuggestion::for($model, $period);

        return response()->json([
            'period' => $period, 'currency' => $suggestion->currency, 'lines' => $suggestion->lines,
            'months' => $suggestion->months, 'businesses' => $suggestion->businesses, 'paid_until' => $suggestion->paidUntil,
        ]);
    }

    /** POST /api/platform/accounts/{account}/invoices */
    public function createInvoice(Request $request, string $account, IssueInvoice $issue, InvoiceLifecycle $lifecycle): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'currency' => ['nullable', 'in:COP,USD,MXN'],
            'due_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'send' => ['boolean'],
            // 12: la factura paga el año completo del plan y esos negocios no se vuelven a cobrar hasta que termine.
            'months' => ['nullable', 'integer', 'in:1,12'],
            'businesses' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'lines' => ['required', 'array', 'min:1', 'max:30'],
            'lines.*.concept' => ['required', 'string', 'max:200'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:1000000000'],
        ]);
        /** @var User $user */
        $user = $request->user();
        try {
            $invoice = $issue->handle(
                $model, $data['period'], array_values($data['lines']), $data['currency'] ?? null,
                isset($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->endOfDay() : null, $data['notes'] ?? null, $user,
                (int) ($data['months'] ?? 1), isset($data['businesses']) ? (int) $data['businesses'] : null,
            );
        } catch (InvalidArgumentException) {
            return response()->json(['message' => __('Revisa las líneas de la factura.')], 422);
        }
        $sent = $request->boolean('send') ? $lifecycle->send($invoice) : null;
        $this->audit->handle('platform.invoice_created', $invoice, ['number' => $invoice->number, 'total' => (string) $invoice->total], null, $model->id);

        return response()->json($invoice->refresh()->toPublicArray() + ($sent !== null ? ['sent_to' => $sent] : []), 201);
    }

    /** GET /api/platform/invoices/batch?period=Y-m — lo que facturaría el lote del mes, sin emitir nada (0.34.0, A14). */
    public function invoiceBatch(Request $request, IssueMonthInvoices $batch): JsonResponse
    {
        $period = $this->batchPeriod($request);
        $plan = $batch->plan($period);
        $totals = [];
        foreach ($plan['to_invoice'] as $row) {
            $currency = $row['suggestion']->currency;
            $totals[$currency] = Decimal::add($totals[$currency] ?? '0.00', $row['total']);
        }
        ksort($totals);

        return response()->json([
            'period' => $period,
            'accounts' => array_map(fn (array $row) => [
                'id' => $row['account']->publicId(), 'name' => $row['account']->name, 'plan' => $row['suggestion']->lines[0]['concept'],
                'quantity' => $row['suggestion']->lines[0]['quantity'], 'extra_lines' => array_column(array_slice($row['suggestion']->lines, 1), 'concept'),
                'currency' => $row['suggestion']->currency, 'total' => $row['total'],
            ], $plan['to_invoice']),
            'totals' => array_map(fn (string $currency, string $amount) => ['currency' => $currency, 'amount' => $amount], array_keys($totals), array_values($totals)),
            'skipped' => $plan['skipped'],
        ]);
    }

    /**
     * POST /api/platform/invoices/batch {period, send} — factura el mes en lote (idempotente por mes, con auditoría). Los correos salen
     * por la cola (0.84.0) y `GET invoices/run` dice en qué van.
     */
    public function issueBatch(Request $request, IssueMonthInvoices $batch): JsonResponse
    {
        $period = $this->batchPeriod($request);
        /** @var User $user */
        $user = $request->user();
        try {
            $result = $batch->handle($period, $user, $request->boolean('send'));
        } catch (MonthInvoicesBusy) {
            return response()->json(['message' => __('Ya se está facturando ese mes. Espera un momento y revisa las facturas.')], 409);
        }

        return response()->json([
            'period' => $period,
            'created' => count($result['created']),
            'numbers' => array_map(fn (BillingInvoice $i) => $i->number, $result['created']),
            'sending' => $result['sending'],
            // Las cuentas a las que no se les pudo crear; al repetir el mes se intenta otra vez.
            'failed' => $result['failed'],
            'skipped' => $result['skipped'],
        ], 201);
    }

    /** GET /api/platform/invoices/run — en qué va el envío de las facturas del mes (0.84.0); null sin ninguno reciente. */
    public function invoiceRun(): JsonResponse
    {
        return response()->json(['run' => InvoiceRun::progress()]);
    }

    /** POST /api/platform/invoices/run/retry — manda otra vez las que no salieron. */
    public function retryInvoiceRun(): JsonResponse
    {
        InvoiceRun::retry();

        return $this->invoiceRun();
    }

    /** El mes del lote: el que llega (Y-m) o el actual; nunca uno que todavía no empieza. */
    private function batchPeriod(Request $request): string
    {
        $data = $request->validate(['period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'send' => ['nullable', 'boolean']]);
        $period = (string) ($data['period'] ?? now()->format('Y-m'));
        if ($period > now()->format('Y-m')) {
            abort(response()->json(['message' => __('Ese mes todavía no empieza.'), 'errors' => ['period' => [__('Ese mes todavía no empieza.')]]], 422));
        }

        return $period;
    }

    /** GET /api/platform/invoices/{invoice}/pdf */
    public function invoicePdf(string $invoice, InvoicePdf $pdf): StreamedResponse
    {
        $model = BillingInvoice::findByPublicId($invoice) ?? abort(404);

        return Storage::disk('local')->download($pdf->path($model), $model->number.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** POST /api/platform/plan-requests/{request}/{action} — apply | reject */
    public function planRequest(Request $request, string $planRequest, string $action): JsonResponse
    {
        $model = PlanChangeRequest::findByPublicId($planRequest) ?? abort(404);
        abort_unless(in_array($action, ['apply', 'reject'], true), 404);
        if ($model->status !== 'pending') {
            return response()->json(['message' => __('Ese pedido ya se atendió.')], 422);
        }
        /** @var User $user */
        $user = $request->user();
        if ($action === 'apply') {
            $account = Account::query()->findOrFail($model->account_id);
            if ($account->plan_id === $model->to_plan) {
                BillingStatus::endTrial($account->id); // pidió quedarse con el plan que estaba probando (0.84.0)
            }
            $this->applyPlan($account, $model->to_plan, $user, $model->billing_cycle);
        }
        $model->forceFill(['status' => $action === 'apply' ? 'applied' : 'rejected', 'handled_by' => $user->id, 'handled_at' => now()])->save();

        return response()->json(['id' => $model->publicId(), 'status' => $model->status]);
    }

    private function applyPlan(Account $account, ?string $planId, mixed $user, ?string $cycle = null): void
    {
        app(AssignPlan::class)->handle($account, $planId, $user instanceof User ? $user : null, $cycle);
    }

    private static function paidUntil(?BillingInvoice $annual): ?string
    {
        $until = $annual?->paidUntil();

        return $until !== null && $until >= now()->format('Y-m') ? $until : null;
    }

    private function account(string $publicId): Account
    {
        return Account::findByPublicId($publicId) ?? abort(404);
    }
}
