<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Los cambios `leadgen` del webhook de la app de Meta (objeto `page`, el mismo `/webhooks/meta` de WhatsApp y Messenger,
 * ya verificado con la firma de la app en `MetaWebhookController`): cada uno trae el ID del lead, de la página, del
 * formulario, del anuncio y del conjunto. Nunca lleva datos personales: no hay qué ocultar.
 *
 * Desde la 0.69.4 el webhook solo los lee y los encola (`HandleMetaLeadgen`, con reintentos): Meta recibe su 200 de una
 * vez. En la cola, `receive()` busca el espacio de trabajo con `ResolveMetaLeadSource` (la página en Leads de anuncios,
 * en Messenger o Instagram, o en la conexión de Meta) y registra el lead con `ReceiveAdLead`, idempotente por
 * `leadgen_id`; el lead se lee después por la Graph API (`ProcessAdLead`). Nada se descarta en silencio: sin espacio de
 * trabajo queda `igr.capture.leadgen_unmatched` en el log con el motivo.
 * https://developers.facebook.com/docs/graph-api/webhooks/reference/page/#leadgen
 */
final class MetaLeadgenWebhook
{
    public function __construct(private readonly ResolveMetaLeadSource $resolve, private readonly ReceiveAdLead $receive) {}

    /**
     * Encola cada cambio `leadgen` del aviso.
     *
     * @param  array<string, mixed>  $payload
     * @return int cuántos se encolaron
     */
    public function handle(array $payload): int
    {
        $changes = self::changes($payload);
        foreach ($changes as $change) {
            HandleMetaLeadgen::dispatch($change);
        }

        return count($changes);
    }

    /**
     * Registra un lead de un cambio `leadgen` en el espacio de trabajo de su página. `status`: `queued` (nuevo, se lee en
     * la cola), `duplicate` (ya estaba) o `unmatched` (sin espacio de trabajo; `via` dice por qué).
     *
     * @param  array{leadgen_id: string, page_id: string, form_id?: string|null, ad_id?: string|null, adset_id?: string|null, created_time?: int|null}  $change
     * @return array{status: string, via: string, workspace_id: string|null, row_id: string|null}
     */
    public function receive(array $change, ?string $workspaceId = null): array
    {
        $found = $this->resolve->handle($change['page_id'], $workspaceId);
        $source = $found['source'];
        if ($source === null) {
            Log::warning('igr.capture.leadgen_unmatched', ['page' => $change['page_id'], 'leadgen' => $change['leadgen_id'], 'reason' => $found['via']]);

            return ['status' => 'unmatched', 'via' => $found['via'], 'workspace_id' => null, 'row_id' => null];
        }
        $at = isset($change['created_time']) && $change['created_time'] > 0 ? CarbonImmutable::createFromTimestamp($change['created_time']) : null;
        $row = $this->receive->handle($source, $change['leadgen_id'], [
            'form_id' => $change['form_id'] ?? null, 'ad_id' => $change['ad_id'] ?? null, 'adset_id' => $change['adset_id'] ?? null,
        ], at: $at);
        Log::info('igr.capture.leadgen_received', ['workspace' => $source->workspace_id, 'source' => $source->id, 'leadgen' => $change['leadgen_id'],
            'via' => $found['via'], 'new' => $row !== null]);

        return ['status' => $row !== null ? 'queued' : 'duplicate', 'via' => $found['via'], 'workspace_id' => (string) $source->workspace_id, 'row_id' => $row?->id];
    }

    /**
     * Los cambios `leadgen` válidos del aviso (IDs solo con dígitos).
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{leadgen_id: string, page_id: string, form_id: string|null, ad_id: string|null, adset_id: string|null, created_time: int|null}>
     */
    public static function changes(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'page') {
            return [];
        }
        $out = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) (is_array($entry) ? ($entry['changes'] ?? []) : []) as $change) {
                if (! is_array($change) || ($change['field'] ?? null) !== 'leadgen' || ! is_array($change['value'] ?? null)) {
                    continue;
                }
                $value = $change['value'];
                $leadgenId = self::id($value['leadgen_id'] ?? null);
                $pageId = self::id($value['page_id'] ?? null) ?? (is_array($entry) ? self::id($entry['id'] ?? null) : null);
                if ($leadgenId === null || $pageId === null) {
                    Log::warning('igr.capture.leadgen_unmatched', ['reason' => 'invalid_payload']);

                    continue;
                }
                $out[] = [
                    'leadgen_id' => $leadgenId, 'page_id' => $pageId, 'form_id' => self::id($value['form_id'] ?? null),
                    'ad_id' => self::id($value['ad_id'] ?? null), 'adset_id' => self::id($value['adgroup_id'] ?? null),
                    'created_time' => is_numeric($value['created_time'] ?? null) ? (int) $value['created_time'] : null,
                ];
            }
        }

        return $out;
    }

    private static function id(mixed $value): ?string
    {
        return is_scalar($value) && preg_match('/^\d{1,40}$/', (string) $value) === 1 ? (string) $value : null;
    }
}
