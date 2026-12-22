<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Subscriptions\SettleSubscription;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Las facturas de todos los clientes en Plataforma → Facturas y en la ficha de cada uno (0.81.0): buscar, filtrar por
 * estado y enviar, marcar pagada, anular o deshacer. Solo superadmin; toda acción queda en audit_logs.
 */
final class PlatformInvoicesController
{
    private const PER_PAGE = 30;

    private const STATUSES = ['draft', 'sent', 'overdue', 'paid', 'void', 'refunded'];

    /** GET /api/platform/invoices?q=&status=&account=&page= — las vencidas primero y luego la más nueva. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'account' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $query = BillingInvoice::query();
        if (($data['account'] ?? null) !== null) {
            $query->where('account_id', (Account::findByPublicId($data['account']) ?? abort(404))->id);
        }
        if (($data['status'] ?? null) !== null) {
            $query->where('status', $data['status']);
        }
        $q = trim((string) ($data['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('number', 'like', $like)
                ->orWhereIn('account_id', Account::query()->where(fn ($a) => $a->where('name', 'like', $like)->orWhere('legal_name', 'like', $like))->select('id')));
        }
        $total = (clone $query)->count();
        $page = (int) ($data['page'] ?? 1);
        $rows = $query->orderByRaw("status = 'overdue' DESC")->orderByDesc('created_at')->orderByDesc('id')->forPage($page, self::PER_PAGE)->get();
        $names = Account::query()->whereIn('id', $rows->pluck('account_id')->unique())->get()->keyBy('id');
        $people = User::query()->whereIn('id', $rows->pluck('settled_by')->filter()->unique())->pluck('name', 'id');
        $undoable = array_flip(InvoiceLifecycle::undoable($rows->toBase()));

        return response()->json([
            'data' => $rows->map(fn (BillingInvoice $i) => $i->toPublicArray() + [
                'account_id' => $names->get($i->account_id)?->publicId(), 'account' => $names->get($i->account_id)?->name,
                'paid_method' => $i->paid_method, 'settled_by' => $i->settled_by !== null ? ($people[$i->settled_by] ?? null) : null,
                'can_undo' => isset($undoable[$i->id]),
            ])->all(),
            'total' => $total,
            'has_more' => $page * self::PER_PAGE < $total,
        ]);
    }

    /** POST /api/platform/invoices/{invoice}/{action} — send | paid {paid_at?, method?} | void | undo */
    public function action(Request $request, string $invoice, string $action, InvoiceLifecycle $lifecycle, SettleSubscription $settle, RecordAuditLog $audit): JsonResponse
    {
        $model = BillingInvoice::findByPublicId($invoice) ?? abort(404);
        $data = $action === 'paid' ? $request->validate([
            'paid_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:-2 years'],
            'method' => ['nullable', Rule::in(InvoiceLifecycle::METHODS)],
        ]) : [];
        /** @var User $user */
        $user = $request->user();
        $sent = null;
        try {
            if ($action === 'send') {
                $sent = $lifecycle->send($model);
            } else {
                // Bloqueada: un pago en línea que entra en este momento espera, y no se marca dos veces.
                $model = DB::transaction(function () use ($model, $action, $data, $user, $lifecycle, $settle): BillingInvoice {
                    $locked = BillingInvoice::query()->whereKey($model->id)->lockForUpdate()->firstOrFail();
                    match ($action) {
                        'paid' => $lifecycle->markPaid($locked, self::paidAt($data['paid_at'] ?? null), $user, $data['method'] ?? null),
                        'void' => $lifecycle->void($locked, $user),
                        'undo' => $lifecycle->undo($locked),
                        default => abort(404),
                    };
                    if ($action !== 'undo') {
                        // La factura de un cobro automático que falló: la suscripción vuelve a estar al día.
                        $settle->invoice($locked);
                    }

                    return $locked;
                });
            }
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => match (true) {
                $e->getMessage() === 'replaced' => __('Ya hay otra factura de ese mes: si revives esta, se cobraría dos veces.'),
                $action === 'undo' => __('No se puede deshacer: ya entró dinero en línea o es de un cobro automático.'),
                default => __('La factura no admite esa acción en su estado actual.'),
            }], 422);
        }
        $audit->handle('platform.invoice_'.$action, $model, array_filter([
            'number' => $model->number, 'method' => $data['method'] ?? null, 'paid_at' => $data['paid_at'] ?? null, 'sent_to' => $sent,
        ], fn ($v) => $v !== null), null, $model->account_id);

        return response()->json($model->refresh()->toPublicArray() + ($sent !== null ? ['sent_to' => $sent] : []));
    }

    /** El día que dijeron, a mediodía para que no cambie de fecha con la zona horaria, y nunca después de ahora. */
    private static function paidAt(?string $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date.' 12:00:00')->min(CarbonImmutable::now());
    }
}
