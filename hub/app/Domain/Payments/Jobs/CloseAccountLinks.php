<?php

declare(strict_types=1);

namespace App\Domain\Payments\Jobs;

use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentTexts;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Cierra en la pasarela los enlaces pendientes de una cuenta que se desconectó (0.84.0), de a `PER_JOB`: la cuenta ya no está,
 * así que un pago que entre por uno de ellos no llegaría a ninguna parte. Quien desconecta no espera. Las llaves van en el
 * trabajo, cifradas, y se olvidan con él. Si la pasarela no responde se intenta durante unas horas; si no se pudo, el equipo
 * recibe un aviso para cerrarlos allá.
 */
final class CloseAccountLinks implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const PER_JOB = 20;

    public int $tries = 6;

    public int $timeout = 240;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 14400];

    /**
     * @param  array<string, mixed>  $config  las llaves de la cuenta desconectada
     * @param  list<string>  $linkIds
     */
    public function __construct(
        public string $workspaceIdValue,
        public string $accountId,
        public string $provider,
        public string $mode,
        public array $config,
        public array $linkIds,
    ) {
        $this->onQueue('default');
    }

    /** Todos los enlaces que alguien todavía podría pagar en esa cuenta. Se llama antes de anularlos y de borrarla. */
    public static function for(PaymentAccount $account): void
    {
        $ids = PaymentLink::query()->where('payment_account_id', $account->id)->where('status', 'pending')->whereNotNull('external_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('created_at')->pluck('id')->map(fn ($id) => (string) $id)->all();
        foreach (array_chunk($ids, self::PER_JOB) as $chunk) {
            self::dispatch($account->workspace_id, $account->id, $account->provider, $account->mode, $account->config, $chunk)->afterCommit();
        }
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(Gateways $gateways, CurrentWorkspace $current): void
    {
        $account = (new PaymentAccount)->forceFill(['id' => $this->accountId, 'workspace_id' => $this->workspaceIdValue, 'provider' => $this->provider, 'mode' => $this->mode, 'config' => $this->config, 'status' => 'active']);
        // Uno que se alcanzó a pagar no se cierra.
        foreach (PaymentLink::query()->whereIn('id', $this->linkIds)->where('status', 'cancelled')->orderBy('id')->get() as $link) {
            try {
                $gateways->for($this->provider)->cancel($account, $link);
            } catch (PaymentGatewayException $e) {
                Log::warning('igr.payments.cancel_failed', ['workspace' => $this->workspaceIdValue, 'link' => $link->id, 'provider' => $this->provider, 'reason' => $e->reason]);
                if ($e->reason === 'rejected') {
                    continue; // ese enlace no se dejó cerrar; los demás sí
                }
                if ($e->reason === 'unreachable' && $this->attempts() < $this->tries) {
                    $this->release($this->backoff[$this->attempts() - 1] ?? 14400);

                    return;
                }
                $this->tell($current);

                return;
            }
        }
    }

    private function tell(CurrentWorkspace $current): void
    {
        $provider = PaymentTexts::provider($this->provider);
        DeliverTeamNotice::for($current->get(), new TeamNotice(
            kind: 'payment.links_open', group: 'connections',
            title: __('Quedaron enlaces de cobro abiertos en :provider', ['provider' => $provider]),
            body: __('Desconectaste :provider y no pudimos cerrar todos los enlaces pendientes. Si alguien paga uno, el dinero llega a tu cuenta de :provider pero no lo verás aquí: ciérralos allá.', ['provider' => $provider]),
            path: 'cobros?estado=cancelled', dedupe: 'payment.links_open:'.$this->accountId,
        ));
    }
}
