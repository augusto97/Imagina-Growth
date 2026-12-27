<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http;

use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Jobs\CloseAccountLinks;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Payments\Support\PaymentUrls;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Cobros» en Conexiones (0.51.0): conectar Mercado Pago o Wompi con las llaves del negocio, ver lo cobrado en 30 días y
 * desconectar. Ver: `ws.viewWorkspace`; conectar y desconectar: `ws.manageWorkspace`. Las llaves se revisan con la
 * pasarela antes de guardarlas, van cifradas y nunca vuelven en la respuesta.
 */
final class PaymentAccountController
{
    public const STATS_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET payments/accounts */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json(['data' => $this->data()]);
    }

    /**
     * POST payments/accounts {provider, access_token [, webhook_secret] | public_key, private_key, events_secret}. Volver a
     * conectar la misma pasarela cambia sus llaves (la cuenta y sus enlaces siguen). `webhook_secret` (Mercado Pago,
     * opcional, 0.67.0): la clave secreta de webhooks de su aplicación; con ella solo entran los avisos firmados.
     */
    public function store(Request $request, Gateways $gateways, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'provider' => ['required', Rule::in(PaymentAccount::PROVIDERS)],
            'access_token' => ['required_if:provider,mercadopago', 'nullable', 'string', 'max:300'],
            'webhook_secret' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9_-]{16,200}$/'],
            'public_key' => ['required_if:provider,wompi', 'nullable', 'string', 'max:200'],
            'private_key' => ['required_if:provider,wompi', 'nullable', 'string', 'max:200'],
            'events_secret' => ['required_if:provider,wompi', 'nullable', 'string', 'max:200'],
        ]);
        $provider = (string) $data['provider'];
        $credentials = array_map(fn ($v) => trim((string) $v), array_filter(
            $provider === PaymentAccount::MERCADO_PAGO
                ? ['access_token' => $data['access_token'] ?? null, 'webhook_secret' => $data['webhook_secret'] ?? null]
                : ['public_key' => $data['public_key'] ?? null, 'private_key' => $data['private_key'] ?? null, 'events_secret' => $data['events_secret'] ?? null],
            fn ($v) => is_string($v) && trim($v) !== '',
        ));
        try {
            $verified = $gateways->for($provider)->verify($credentials);
        } catch (PaymentGatewayException $e) {
            throw ValidationException::withMessages([$e->field ?? ($provider === PaymentAccount::MERCADO_PAGO ? 'access_token' : 'public_key') => $e->getMessage()]);
        }
        $workspace = $this->current->get();
        $currency = strtoupper((string) ($workspace->currency ?: 'COP'));
        if ($verified->currency !== $currency) {
            throw ValidationException::withMessages(['provider' => __('Esta cuenta de :provider cobra en :theirs y tu negocio usa :ours: los cobros tienen que ir en la moneda del negocio.', [
                'provider' => PaymentTexts::provider($provider), 'theirs' => $verified->currency, 'ours' => $currency,
            ])]);
        }
        $account = PaymentAccount::query()->firstOrNew(['provider' => $provider]);
        $created = ! $account->exists;
        $account->fill([
            'workspace_id' => $workspace->id, 'name' => $verified->name !== null ? mb_substr($verified->name, 0, 120) : null, 'mode' => $verified->mode,
            'config' => $credentials, 'external_id' => $verified->externalId !== '' ? mb_substr($verified->externalId, 0, 64) : null,
            'currency' => $verified->currency, 'country' => $verified->country, 'status' => 'active', 'last_error' => null,
            'created_by' => $account->created_by ?? (string) $request->user()?->getAuthIdentifier(),
        ]);
        if ($created && ! PaymentAccount::query()->where('is_default', true)->exists()) {
            $account->is_default = true;
        }
        $account->save();
        $audit->handle($created ? 'payments.account_connected' : 'payments.account_updated', $account, [
            'provider' => $provider, 'mode' => $verified->mode, 'currency' => $verified->currency,
        ], $workspace->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $this->data()], $created ? 201 : 200);
    }

    /** PATCH payments/accounts/{account} {is_default} */
    public function update(Request $request, string $account): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $request->validate(['is_default' => ['required', 'accepted']]);
        $model = PaymentAccount::findByPublicId($account) ?? abort(404);
        PaymentAccount::query()->whereKeyNot($model->id)->update(['is_default' => false]);
        $model->forceFill(['is_default' => true])->save();

        return response()->json(['data' => $this->data()]);
    }

    /**
     * DELETE payments/accounts/{account}: los enlaces pendientes quedan cancelados, todos, también en la pasarela
     * (`CloseAccountLinks`, en cola y con reintentos desde la 0.84.0); los pagados siguen en el historial.
     */
    public function destroy(Request $request, string $account, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = PaymentAccount::findByPublicId($account) ?? abort(404);
        $wasDefault = $model->is_default;
        DB::transaction(function () use ($model): void {
            CloseAccountLinks::for($model);
            $pending = array_values(array_map('strval', PaymentLink::query()->where('payment_account_id', $model->id)->where('status', 'pending')->pluck('id')->all()));
            PaymentLink::query()->where('payment_account_id', $model->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
            ExportEvents::many($model->workspace_id, 'charge', $pending);
            $model->delete();
        });
        if ($wasDefault) {
            PaymentAccount::query()->orderBy('created_at')->first()?->forceFill(['is_default' => true])->save();
        }
        $audit->handle('payments.account_disconnected', $model, ['provider' => $model->provider], $model->workspace_id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => $this->data()]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $accounts = PaymentAccount::query()->orderByDesc('is_default')->orderBy('created_at')->get();
        $since = now()->subDays(self::STATS_DAYS);
        $workspace = $this->current->get();
        $currency = strtoupper((string) ($workspace->currency ?: 'COP'));
        // Solo lo cobrado en la moneda del negocio (0.81.0): si la cambió, los cobros de antes no se suman como si fueran la misma.
        // Lo que se pagó en el negocio (0.82.0) no pasó por estas cuentas.
        $paid = PaymentLink::query()->where('status', 'paid')->whereNotIn('provider', [PaymentLink::MANUAL, PaymentLink::BANK])->where('paid_at', '>=', $since)->where('currency', $currency)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(paid_amount), 0) AS total')->toBase()->first();
        $pending = PaymentLink::live(PaymentLink::query())->count();

        return [
            'accounts' => $accounts->map(fn (PaymentAccount $a) => [
                'id' => $a->publicId(), 'provider' => $a->provider, 'provider_label' => PaymentTexts::provider($a->provider),
                'name' => $a->name, 'mode' => $a->mode, 'currency' => $a->currency, 'is_default' => $a->is_default,
                'status' => $a->status, 'last_error' => $a->last_error, 'last_event_at' => $a->last_event_at?->toIso8601String(),
                // Wompi avisa a una sola URL de eventos por ambiente, que el negocio pega en su panel; Mercado Pago recibe
                // la dirección en cada enlace y no hay que configurar nada.
                'webhook_url' => $a->provider === PaymentAccount::WOMPI ? PaymentUrls::webhook($a) : null,
                // 0.67.0: si los avisos de Mercado Pago se revisan con la clave secreta (nunca la clave misma).
                'signed_notices' => $a->provider === PaymentAccount::WOMPI || $a->credential('webhook_secret') !== null,
            ])->values()->all(),
            'currency' => $currency,
            // Las pasarelas que sirven en la moneda del negocio (0.81.0); vacía si no hay ninguna.
            'providers' => Gateways::forCurrency($currency),
            // 0.67.0 (auditoría D7): lo cobrado solo para quien ve los tableros; un agente o un rol sin cifras ve las cuentas.
            'stats' => Gate::allows('ws.viewDashboards') ? [
                'days' => self::STATS_DAYS,
                'paid' => (int) ($paid->n ?? 0),
                'paid_total' => Decimal::of((string) ($paid->total ?? '0')),
                'pending' => $pending,
            ] : null,
        ];
    }
}
