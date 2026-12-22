<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http\Public;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Gateways\GatewayCharge;
use App\Domain\Billing\Invoices\AccountBranding;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Payments\InvoiceLink;
use App\Domain\Billing\Payments\InvoicePayments;
use App\Domain\Billing\Payments\RejectionText;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página para pagar una factura de la plataforma (0.74.0): `/pagar/{factura}/{firma}`. La abre quien tiene el enlace (el
 * correo, el PDF o el panel), sin sesión: sirve para mandársela a quien paga las cuentas. La protege la firma.
 *
 * Al volver de la pasarela (`?volver=…`) se consulta el pago ahí mismo; si todavía está en proceso (PSE, efectivo) lo dice,
 * y la factura queda pagada sola cuando la pasarela avise.
 */
final class InvoicePayController
{
    public function __construct(private readonly InvoicePayments $payments, private readonly AccountBranding $branding) {}

    public function show(Request $request, string $invoice, string $signature): Response
    {
        $model = $this->invoice($invoice, $signature);
        $back = $request->query('volver');
        if (is_string($back) && in_array($back, BillingGateway::ALL, true)) {
            // Una vez cada pocos segundos: recargar la página no repite las consultas.
            if (Cache::add('igr:billing:return:'.$model->id, 1, 5)) {
                try {
                    $this->payments->refresh($model, $back);
                } catch (BillingGatewayException|LockTimeoutException) {
                    // La pasarela no respondió: el aviso o la revisión de cada hora lo aplican.
                }
                $model->refresh();
            }
        }
        $pending = $model->status !== 'paid' && BillingPayment::query()->where('invoice_id', $model->id)->where('status', 'pending')->exists();

        // Lo último que pasó: un rechazo no es «todavía no vemos el pago».
        $last = is_string($back) && ! $pending ? BillingPayment::query()->where('invoice_id', $model->id)->where('kind', '!=', BillingPayment::CHARGE)
            ->whereIn('status', [GatewayCharge::REJECTED, GatewayCharge::APPROVED])->latest('updated_at')->latest('id')->first() : null;
        $rejected = $last?->status === GatewayCharge::REJECTED ? (RejectionText::for($last->detail) ?? '') : null;

        return $this->page($model, returned: is_string($back), cancelled: $request->query('cancelado') !== null, pending: $pending, rejected: $rejected);
    }

    public function pay(string $invoice, string $signature, string $provider): Response
    {
        $model = $this->invoice($invoice, $signature);
        try {
            return new RedirectResponse($this->payments->start($model, $provider), 303, ['Cache-Control' => 'no-store']);
        } catch (BillingGatewayException $e) {
            return $this->page($model, error: $e->getMessage(), status: 422);
        }
    }

    private function page(BillingInvoice $invoice, bool $returned = false, bool $cancelled = false, bool $pending = false, ?string $rejected = null, ?string $error = null, int $status = 200): Response
    {
        $account = Account::query()->findOrFail($invoice->account_id);

        return response()->view('billing.pay', [
            'invoice' => $invoice, 'account' => $account, 'brand' => $this->branding->for($account), 'returned' => $returned, 'cancelled' => $cancelled,
            'pending' => $pending, 'rejected' => $rejected, 'error' => $error, 'retrying' => InvoiceLink::retrying($invoice), 'panel' => AccountBranding::panelUrl($account),
            'manual' => $invoice->payment_url,
            'options' => array_map(fn (BillingGateway $g) => [
                'name' => $g->name(), 'label' => BillingGateways::label($g->name()), 'test' => $g->test(),
                'action' => BillingUrls::invoice($invoice).'/'.$g->name(),
            ], $this->payments->options($invoice)),
        ], $status, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'same-origin']);
    }

    private function invoice(string $publicId, string $signature): BillingInvoice
    {
        $invoice = BillingInvoice::findByPublicId($publicId);
        abort_if($invoice === null || ! hash_equals(BillingUrls::signature($invoice), $signature) || $invoice->status === 'draft', 404);

        return $invoice;
    }
}
