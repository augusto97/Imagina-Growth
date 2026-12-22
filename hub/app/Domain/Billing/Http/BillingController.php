<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Billing\Invoices\InvoiceSuggestion;
use App\Domain\Billing\Mail\PlanChangeRequestedMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\PlanChangeRequest;
use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Queries\PlatformReturn;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\ComputeUsage;
use App\Domain\Billing\Usage\UsageSummary;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * «Plan y facturación» del espacio de trabajo (M21): plan, módulos, uso del mes con
 * avisos al 80/100 %, estado de cobro, facturas de la cuenta y pedido de cambio de
 * plan. El dueño y los administradores ven el plan y el uso; las facturas y el
 * cambio de plan son solo del dueño (`ws.manageBilling`).
 */
final class BillingController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly PlanResolver $plans) {}

    /** GET /api/w/{workspace}/billing */
    public function show(UsageSummary $usage, PlatformReturn $return): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->current->get();
        $account = Account::query()->findOrFail($workspace->account_id);
        $row = DB::table('accounts')->where('id', $account->id)->first(['billing_status', 'billing_cycle', 'grace_ends_at', 'trial_ends_at']);
        $plan = $this->plans->planFor($workspace);
        $canBilling = $this->managesAccountBilling($account);

        $modules = array_map(fn (string $m) => [
            'key' => $m,
            'enabled' => $this->plans->moduleAllowed($workspace, $m),
            'in_plan' => $plan === null || in_array($m, (array) $plan->modules, true),
        ], PlanCatalog::modules());

        $pending = PlanChangeRequest::query()->where('account_id', $account->id)->where('status', 'pending')->latest()->first();

        return response()->json([
            'account' => [
                'name' => $account->name,
                'billing_status' => BillingStatus::of($account->id),
                'billing_cycle' => (string) ($row->billing_cycle ?? PlanPricing::MONTHLY),
                'paid_until' => InvoiceSuggestion::coverage($account->id, now()->format('Y-m'))['until'] ?? null,
                'grace_ends_at' => $row?->grace_ends_at !== null ? CarbonImmutable::parse((string) $row->grace_ends_at)->toIso8601String() : null,
                'trial_ends_at' => $row?->trial_ends_at !== null ? CarbonImmutable::parse((string) $row->trial_ends_at)->toIso8601String() : null,
            ],
            'plan' => $plan === null ? null : $this->plans->measured($workspace, $plan),
            'annual_discount_pct' => PlanPricing::annualDiscountPct(),
            // assigned: la cuenta tiene plan; default: rige el plan gratuito por defecto; unrestricted: sin plan = todo.
            'plan_source' => $this->plans->source($workspace),
            'usage' => $usage->for($workspace),
            'modules' => $modules,
            'plans' => Plan::query()->offered($account->type === AccountType::Agency)->orderBy('price_usd')->get()->map(fn (Plan $p) => $this->plans->measured($workspace, $p))->all(),
            'pending_request' => $pending !== null ? ['id' => $pending->publicId(), 'to_plan' => $pending->to_plan, 'billing_cycle' => $pending->billing_cycle, 'created_at' => $pending->created_at?->toIso8601String()] : null,
            'invoices' => $canBilling
                ? BillingInvoice::query()->where('account_id', $account->id)->where('status', '!=', 'draft')->orderByDesc('created_at')->limit(24)->get()->map(fn (BillingInvoice $i) => $i->toPublicArray())->all()
                : null,
            'can_manage_billing' => $canBilling,
            // «Lo que te devolvió la plataforma» (0.29.0, A2): lo generado este mes frente al precio del plan.
            'return' => $return->forMonth($workspace),
        ]);
    }

    /** POST /api/w/{workspace}/billing/usage/refresh — recalcula el uso ahora (máx. 1 por minuto). */
    public function refresh(ComputeUsage $compute, UsageSummary $usage): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->current->get();
        if (Cache::add('igr:billing:refresh:'.$workspace->id, 1, 60)) {
            $compute->handle($workspace);
        }

        return response()->json(['usage' => $usage->for($workspace)]);
    }

    /** POST /api/w/{workspace}/billing/plan-request — el dueño pide otro plan; avisa a la plataforma. */
    public function requestPlan(Request $request, RecordAuditLog $audit): JsonResponse
    {
        $workspace = $this->current->get();
        $account = Account::query()->findOrFail($workspace->account_id);
        abort_unless($this->managesAccountBilling($account), 403);
        $data = $request->validate([
            'plan_id' => ['required', 'string', 'max:40'],
            'billing_cycle' => ['nullable', Rule::in(PlanPricing::CYCLES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $cycle = (string) (DB::table('accounts')->where('id', $account->id)->value('billing_cycle') ?: PlanPricing::MONTHLY);
        $wanted = ($data['billing_cycle'] ?? null) === PlanPricing::ANNUAL && PlanPricing::annualDiscountPct() > 0 ? PlanPricing::ANNUAL : ($data['billing_cycle'] ?? $cycle);
        // Con el plan que ya tiene (aunque sea uno anterior) solo se pide otra forma de pago.
        $plan = $account->plan_id === $data['plan_id'] ? Plan::query()->find($account->plan_id)
            : Plan::query()->offered($account->type === AccountType::Agency)->whereKey((string) $data['plan_id'])->first();
        if ($plan === null) {
            return response()->json(['message' => __('Ese plan no existe.')], 422);
        }
        if ($account->plan_id === $plan->id && $wanted === $cycle) {
            return response()->json(['message' => __('Ya tienes ese plan.')], 422);
        }
        /** @var User $user */
        $user = $request->user();
        PlanChangeRequest::query()->where('account_id', $account->id)->where('status', 'pending')->update(['status' => 'rejected', 'handled_at' => now()]);
        $pcr = PlanChangeRequest::query()->create([
            'account_id' => $account->id, 'workspace_id' => $workspace->id, 'user_id' => $user->id,
            'from_plan' => $account->plan_id, 'to_plan' => $plan->id, 'billing_cycle' => $wanted, 'note' => $data['note'] ?? null, 'status' => 'pending',
        ]);
        $audit->handle('billing.plan_requested', $pcr, ['from' => $account->plan_id, 'to' => $plan->id, 'cycle' => $wanted], $workspace->id, $account->id);

        $recipients = User::query()->where('is_platform_admin', true)->limit(20)->pluck('email')->map(fn ($e) => (string) $e)->all();
        $extra = config('igr-plans.invoices.platform_email');
        if (is_string($extra) && $extra !== '') {
            $recipients[] = $extra;
        }
        $url = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/plataforma';
        foreach (array_unique($recipients) as $to) {
            try {
                Mail::to($to)->send(new PlanChangeRequestedMail($account->name, $account->plan_id, $plan->name, $pcr->note, $url, $wanted === PlanPricing::ANNUAL));
            } catch (Throwable $e) {
                Log::warning('igr.billing.plan_request_mail_failed', ['request' => $pcr->id, 'error' => class_basename($e)]);
            }
        }

        return response()->json(['id' => $pcr->publicId(), 'to_plan' => $plan->id, 'status' => 'pending'], 201);
    }

    /** GET /api/w/{workspace}/billing/invoices/{invoice}/pdf */
    public function pdf(string $invoice): StreamedResponse|JsonResponse
    {
        $account = Account::query()->findOrFail($this->current->get()->account_id);
        abort_unless($this->managesAccountBilling($account), 404);
        $model = BillingInvoice::findByPublicId($invoice);
        // La factura es de la cuenta del espacio activo: otra cuenta responde 404.
        if ($model === null || $model->account_id !== $this->current->get()->account_id || $model->status === 'draft') {
            abort(404);
        }
        if ($model->pdf_path === null || ! Storage::disk('local')->exists($model->pdf_path)) {
            return response()->json(['message' => __('El PDF todavía no está listo.')], 404);
        }

        return Storage::disk('local')->download($model->pdf_path, $model->number.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /**
     * ¿Maneja la facturación de la cuenta? (0.67.0, auditoría D3). El dueño del negocio en una cuenta directa; en una
     * cuenta de agencia, la cuenta, el plan y las facturas son de la agencia: solo su dueña (`agency_owner`). El dueño
     * de un cliente de la agencia ve su plan y su uso, no las facturas de la agencia ni pide planes por ella.
     */
    private function managesAccountBilling(Account $account): bool
    {
        if (! Gate::allows('ws.manageBilling')) {
            return false;
        }
        if ($account->type !== AccountType::Agency) {
            return true;
        }
        $user = request()->user();

        return $user instanceof User && AgencyAccess::isOwner($user, (string) $account->id);
    }
}
