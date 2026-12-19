<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Desactiva en la pasarela los enlaces pendientes que el hub anula sin que nadie toque «Anular» (0.69.9): al desconectar
 * la cuenta (`PaymentAccountController::destroy`) o al borrar a la persona (`DeleteContactData`). Sin esto el enlace
 * seguía pagable hasta vencer y su pago ya no llegaba a ninguna parte (la cuenta se borra) o a nadie (la persona se borró).
 *
 * Lo intenta una vez por enlace con su cuenta, solo con los que no han vencido y hasta `MAX` por llamada (los más nuevos
 * primero). Si la pasarela no responde, deja de intentar con esa cuenta. Una falla solo queda en el log
 * (`igr.payments.cancel_failed`, sin datos de la persona): nunca frena la desconexión ni el borrado.
 */
final class CancelLinksAtGateway
{
    public const MAX = 50;

    public function __construct(private readonly Gateways $gateways) {}

    /** Los enlaces pendientes de una cuenta que se va a desconectar. */
    public function forAccount(PaymentAccount $account): int
    {
        return $this->run($account->workspace_id, PaymentLink::withoutWorkspaceScope()->where('payment_account_id', $account->id));
    }

    /**
     * Los enlaces pendientes de las personas que se van a borrar.
     *
     * @param  list<string>  $contactIds
     */
    public function forContacts(string $workspaceId, array $contactIds): int
    {
        if ($contactIds === []) {
            return 0;
        }

        return $this->run($workspaceId, PaymentLink::withoutWorkspaceScope()->whereIn('contact_id', $contactIds));
    }

    /**
     * @param  Builder<PaymentLink>  $query
     * @return int cuántos desactivó
     */
    private function run(string $workspaceId, Builder $query): int
    {
        $query->where('workspace_id', $workspaceId)->where('status', 'pending')->whereNotNull('external_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        $links = $query->orderByDesc('created_at')->limit(self::MAX)->get();
        if ($links->isEmpty()) {
            return 0;
        }
        $accounts = PaymentAccount::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->whereIn('id', $links->pluck('payment_account_id')->unique()->all())->get()->keyBy('id');
        $down = [];
        $done = 0;
        foreach ($links as $link) {
            /** @var PaymentLink $link */
            $account = $accounts->get($link->payment_account_id);
            if (! $account instanceof PaymentAccount || isset($down[$account->id])) {
                continue;
            }
            try {
                $this->gateways->for($account->provider)->cancel($account, $link);
                $done++;
            } catch (Throwable $e) {
                $reason = $e instanceof PaymentGatewayException ? $e->reason : 'error';
                if ($reason !== 'rejected') {
                    $down[$account->id] = true;
                }
                Log::warning('igr.payments.cancel_failed', ['workspace' => $workspaceId, 'link' => $link->id, 'provider' => $account->provider, 'reason' => $reason]);
            }
        }

        return $done;
    }
}
