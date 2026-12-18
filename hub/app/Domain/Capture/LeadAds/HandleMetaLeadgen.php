<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Un cambio `leadgen` del webhook de Meta, fuera de la petición (0.69.4, cola `default`): busca el espacio de trabajo de
 * la página y registra el lead (`MetaLeadgenWebhook::receive`). Todavía no se sabe de qué espacio de trabajo es, por
 * eso no es `WorkspaceAware`: `ReceiveAdLead` entra a su contexto. Se reintenta si falla la base o Meta; un lead
 * repetido no crea nada.
 */
final class HandleMetaLeadgen implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /**
     * @param  array{leadgen_id: string, page_id: string, form_id: string|null, ad_id: string|null, adset_id: string|null, created_time: int|null}  $change
     */
    public function __construct(public array $change)
    {
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(MetaLeadgenWebhook $webhook): void
    {
        $webhook->receive($this->change);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('igr.capture.leadgen_unmatched', ['page' => $this->change['page_id'], 'leadgen' => $this->change['leadgen_id'], 'reason' => 'failed',
            'error' => $e !== null ? class_basename($e) : null]);
    }
}
