<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Http\Public;

use App\Domain\ImaginaBase\Jobs\ApplyBaseChangeJob;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseSignature;
use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\ImaginaBase\Support\ValueCodec;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Los avisos de Imagina Base (`POST /webhooks/imagina-base/{ibc_…}`, 0.64.0). Base firma el cuerpo crudo
 * (`X-Webhook-Signature: t=…,v1=HMAC-SHA256(secreto, "t.cuerpo")`, 5 minutos de tolerancia; `BaseSignature`) con el
 * secreto que devolvió al crear el aviso; una firma mala responde 401 (Base no lo repite). Una conexión que ya no existe
 * (o sin secreto) responde 410: Base apaga el aviso solo. La prueba de Base (`"event": "ping"`) responde 200 sin aplicar
 * nada.
 *
 * Base arma el registro del aviso al entregarlo (el estado de ese momento): `data` por `f{id}` y las relaciones aparte,
 * en `relations` (`{f{id}: [ids]}`, 0.65.1). Un `record.updated` sin cambios (`changes: []`) no hace nada.
 *
 * Responde rápido: aquí solo se decide si el aviso importa (la lista sincronizada, el tipo de cambio, campos de ida y
 * vuelta que cambiaron y que no son el eco de lo que Growth mandó) y lo demás va a la cola (`ApplyBaseChangeJob`). Cada
 * aviso cuenta una vez: la clave que decide es siempre algo firmado (el `id` del cuerpo o, sin él, el hash del cuerpo) y
 * se aparta **antes** de aplicar (`Cache::add`, sin carreras entre dos entregas iguales). `X-Webhook-Id` (sin firma)
 * solo suma: con uno ya visto tampoco se aplica, pero cambiarlo nunca deja repetir una entrega (0.67.0, auditoría C10).
 */
final class BaseWebhookController
{
    public function __invoke(Request $request, string $connection): Response
    {
        $id = PrefixedId::decode(BaseConnection::ID_PREFIX, $connection);
        $model = $id !== null ? BaseConnection::withoutWorkspaceScope()->find($id) : null;
        $secret = $model?->webhookSecret();
        if ($model === null || $secret === null) {
            return response('', 410);
        }
        $raw = $request->getContent();
        if (! BaseSignature::valid($raw, (string) $request->header('X-Webhook-Signature'), $secret)) {
            return WebhookGuard::reject($request, 'imagina_base', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'imagina_base', (string) $model->id)) !== null) {
            return $limited;
        }
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return response('', 400);
        }
        $event = (string) ($body['event'] ?? '');
        // Base manda el mismo aviso otra vez al reintentar: el `id` del cuerpo (o el cuerpo mismo) dice cuál es y va
        // firmado; `X-Webhook-Id` también, pero solo para no aplicar uno ya visto.
        $header = trim((string) $request->header('X-Webhook-Id'));
        $signed = RedisKey::for($model->workspace_id, 'ibase:wh:'.sha1(is_string($body['id'] ?? null) && $body['id'] !== '' ? 'b:'.$body['id'] : 'r:'.hash('sha256', $raw)));
        $byHeader = $header !== '' && strlen($header) <= 191 ? RedisKey::for($model->workspace_id, 'ibase:wh:'.sha1('h:'.$header)) : null;
        if (($byHeader !== null && Cache::has($byHeader)) || ! Cache::add($signed, 1, now()->addDays(2))) {
            return response('', 200);
        }
        try {
            if ($model->last_event_at === null || $model->last_event_at->lt(now()->subMinute())) {
                $model->forceFill(['last_event_at' => now()])->save();
            }
            $workspace = Workspace::query()->find($model->workspace_id);
            if ($workspace !== null && in_array($event, ['record.created', 'record.updated', 'record.deleted'], true) && $this->sameTenant($model, $body)) {
                app(CurrentWorkspace::class)->run($workspace, fn () => $this->route($model, $workspace, $event, $body));
            }
        } catch (Throwable $e) {
            Cache::forget($signed);

            throw $e;
        }
        if ($byHeader !== null) {
            Cache::put($byHeader, 1, now()->addDays(2));
        }

        return response('', 200);
    }

    /** @param  array<string, mixed>  $body */
    private function sameTenant(BaseConnection $connection, array $body): bool
    {
        $tenant = (string) (($body['tenant'] ?? [])['id'] ?? '');

        return $connection->tenant_id === null || $connection->tenant_id === '' || $tenant === '' || $tenant === $connection->tenant_id;
    }

    /** @param  array<string, mixed>  $body */
    private function route(BaseConnection $connection, Workspace $workspace, string $event, array $body): void
    {
        $record = is_array($body['record'] ?? null) ? $body['record'] : [];
        // `record.deleted` puede llegar sin el sobre `list`: solo `record {id, list_id, deleted}` (revisión 2026-12).
        $listId = (int) (($body['list'] ?? [])['id'] ?? $record['list_id'] ?? 0);
        $recordId = (int) ($record['id'] ?? 0);
        if ($listId === 0 || $recordId === 0) {
            return;
        }
        $sync = BaseSync::withoutWorkspaceScope()->where('workspace_id', $connection->workspace_id)->where('connection_id', $connection->id)
            ->where('list_id', $listId)->where('enabled', true)->first();
        if ($sync === null) {
            return;
        }
        $link = BaseRecord::withoutWorkspaceScope()->where('sync_id', $sync->id)->where('record_id', $recordId)->first();
        $cells = self::cells($sync, $record);
        $changed = null;
        if ($event === 'record.deleted') {
            if ($link === null) {
                return;
            }
        } elseif ($link !== null) {
            $changed = $this->changedBoth($sync, $link, $body, (string) ($workspace->timezone ?: 'America/Bogota'));
            if ($changed === []) {
                return; // nada de ida y vuelta cambió, o es el eco de lo que Growth mandó
            }
        } elseif (! $sync->create_from_base || $sync->source === BaseSync::ORDERS || $this->fromGrowth($sync, $cells)) {
            return;
        }
        ApplyBaseChangeJob::dispatch($sync->id, $sync->workspace_id, $event, $recordId, $cells, $event === 'record.updated' ? $changed : null)
            ->delay(now()->addSeconds(ApplyBaseChangeJob::DELAY_SECONDS));
    }

    /**
     * Las celdas emparejadas del registro: los valores de `data` y las relaciones de `relations` (Base no las pone en
     * `data` al leer; un aviso viejo sí podía traerlas ahí).
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function cells(BaseSync $sync, array $record): array
    {
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];
        $relations = is_array($record['relations'] ?? null) ? $record['relations'] : [];
        $cells = [];
        foreach ($sync->mapping() as $m) {
            $key = 'f'.$m['field_id'];
            if (array_key_exists($key, $relations) && is_array($relations[$key])) {
                $cells[$key] = array_values($relations[$key]);
            } elseif (array_key_exists($key, $data)) {
                $cells[$key] = $data[$key];
            }
        }

        return $cells;
    }

    /**
     * Los campos de ida y vuelta que cambiaron con un valor distinto del que Growth mandó (null si el aviso no trae
     * `changes`: se revisan todos en la cola).
     *
     * @param  array<string, mixed>  $body
     * @return list<int>|null
     */
    private function changedBoth(BaseSync $sync, BaseRecord $link, array $body, string $tz): ?array
    {
        $changes = $body['changes'] ?? null;
        if (! is_array($changes)) {
            return null;
        }
        $after = [];
        foreach ($changes as $change) {
            if (is_array($change) && is_string($change['field'] ?? null)) {
                $after[$change['field']] = $change['after'] ?? null;
            }
        }
        $stored = (array) $link->field_hashes;
        $out = [];
        foreach ($sync->mapping() as $m) {
            $catalog = GrowthFields::find($sync->source, $m['growth']);
            if ($m['direction'] !== 'both' || $catalog === null || ! $catalog['both'] || ! array_key_exists('f'.$m['field_id'], $after)) {
                continue;
            }
            $hash = ValueCodec::hash($catalog['kind'], ValueCodec::fromBase($catalog['kind'], $sync->meta($m['field_id']), $after['f'.$m['field_id']], $tz));
            if (($stored[$m['growth'].'@'.$m['field_id']] ?? null) !== $hash) {
                $out[] = $m['field_id'];
            }
        }

        return $out;
    }

    /**
     * ¿El registro trae el ID de Growth? Entonces lo creó Growth y lo enlaza el envío.
     *
     * @param  array<string, mixed>  $cells
     */
    private function fromGrowth(BaseSync $sync, array $cells): bool
    {
        $field = $sync->fieldFor('growth_id');
        $value = $field !== null ? ($cells['f'.$field] ?? null) : null;

        return is_scalar($value) && trim((string) $value) !== '';
    }
}
