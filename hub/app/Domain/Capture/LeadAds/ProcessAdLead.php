<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Procesa un lead de anuncios fuera del webhook (cola `default`): en Meta lo lee por la Graph API con el token de la
 * página (el aviso solo trae el ID); en Google ya viene en el aviso (guardado cifrado en la fila); en LinkedIn viene de
 * la revisión (o se lee por la API si llegó por el webhook) y se cruza con su formulario. Después
 * `ImportAdLead` crea el contacto y el lead. Una fila ya procesada no se vuelve a procesar (idempotente). Un error de
 * permisos o del token deja la fila y la fuente con el mensaje en palabras (no sirve reintentar hasta reconectar); una
 * falla pasajera o un límite de Meta (0.69.9, `MetaLeadAds::TRANSIENT_CODES`) deja la fila recibida con el motivo, no
 * toca la página y se reintenta con espera (`backoff`); si se acaban los intentos, `failed()` la deja fallida. Un lead
 * de LinkedIn que no existe (404) deja solo la fila fallida: un aviso falso no apaga la captura de la cuenta (0.67.0,
 * auditoría C1).
 */
final class ProcessAdLead implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue, public string $leadRowId)
    {
        $this->onQueue('default');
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 1800, 7200];
    }

    public function handle(MetaLeadAds $meta, ImportAdLead $import, LinkedInLeads $linkedin, LeadSourceHealth $health): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $row = LeadAdLead::query()->find($this->leadRowId);
        if ($workspace === null || $row === null || in_array($row->status, ['processed', 'test', 'skipped'], true)) {
            return;
        }
        $source = LeadAdSource::query()->find($row->source_id);
        if ($source === null) {
            return;
        }
        $row->forceFill(['attempts' => $row->attempts + 1])->save();
        if ($row->platform === LeadAdSource::META || $row->platform === LeadAdSource::LINKEDIN) {
            try {
                $data = $row->platform === LeadAdSource::META
                    ? AdLeadData::fromMeta($meta->lead($source, $row->external_id))
                    : $this->linkedin($linkedin, $source, $row);
            } catch (ConnectionError $e) {
                Log::warning('igr.capture.'.$row->platform.'_lead_failed', ['workspace' => $workspace->id, 'source' => $source->id, 'permanent' => $e->permanent, 'reason' => $e->reason]);
                if (! $e->permanent && $e->reason !== 'not_found') {
                    // Pasajera (0.69.9): la fila sigue como estaba, con el motivo, y la página no se toca; la cola reintenta.
                    $row->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();

                    throw $e;
                }
                $row->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();
                if ($e->reason === 'not_found') {
                    return; // esa respuesta no existe o no es de la cuenta: falla la fila, la fuente sigue (0.67.0, C1)
                }
                $health->broken($source, $e->getMessage());
                self::recordFailure($row, $e->getMessage());

                return;
            }
        } else {
            $data = AdLeadData::fromGoogle((array) (($row->data ?? [])['payload'] ?? []));
        }
        if ($row->platform === LeadAdSource::META && ! $row->recovered) {
            $health->working($source); // llegó su aviso y se dejó leer (0.80.0)
        }
        $import->handle($workspace, $source, $row, $data);
    }

    /**
     * Se acabaron los reintentos (0.69.4): la fila queda fallida con el motivo, para verla en «Últimos leads de anuncios»
     * y reintentarla, y no se queda en «recibido» para siempre.
     */
    public function failed(?Throwable $e): void
    {
        $row = LeadAdLead::withoutWorkspaceScope()->where('workspace_id', $this->workspaceIdValue)->find($this->leadRowId);
        if ($row === null || in_array($row->status, ['processed', 'test', 'skipped'], true)) {
            return;
        }
        $message = $e instanceof ConnectionError ? $e->getMessage() : __('No se pudo guardar el lead después de varios intentos. Reintenta en unos minutos.');
        $row->forceFill(['status' => 'failed', 'error' => mb_substr($message, 0, 500)])->save();
        self::recordFailure($row, $message);
    }

    /** El fallo en el registro de actividad del espacio de trabajo (sin datos del lead). */
    private static function recordFailure(LeadAdLead $row, string $message): void
    {
        app(RecordAuditLog::class)->handle('lead_ads.lead_failed', $row, ['platform' => $row->platform, 'lead' => $row->external_id,
            'error' => mb_substr($message, 0, 500)], $row->workspace_id);
    }

    /** La respuesta de LinkedIn (guardada por la revisión o leída ahora) con su formulario. @throws ConnectionError */
    private function linkedin(LinkedInLeads $linkedin, LeadAdSource $source, LeadAdLead $row): AdLeadData
    {
        $response = (array) (($row->data ?? [])['response'] ?? []);
        if ($response === []) {
            $response = $linkedin->response($source, $row->external_id);
        }
        $formId = LinkedInLeads::formId($response['versionedLeadGenFormUrn'] ?? null) ?? $row->form_id;
        $form = $formId !== null ? $linkedin->form($source, $formId) : [];

        return AdLeadData::fromLinkedIn($response, $form);
    }
}
