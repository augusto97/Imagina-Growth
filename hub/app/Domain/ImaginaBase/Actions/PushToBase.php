<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Domain\ImaginaBase\Support\FieldMeta;
use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\ImaginaBase\Support\OptionResolver;
use App\Domain\ImaginaBase\Support\RecordValues;
use App\Domain\ImaginaBase\Support\ValueCodec;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * **El** envío de Growth a una lista de Base (0.64.0).
 *
 * Cada vuelta, hasta `$budget` segundos: primero los que fallaron antes (con espera creciente, hasta `MAX_FAILURES`),
 * después los que entraron al grupo elegido y luego lo que cambió desde el cursor (`RecordValues::changed`, de a
 * `CHUNK`). De cada registro se calcula la huella de cada campo emparejado y solo va lo que cambió:
 *
 * - ya enlazado → `PATCH …/records/batch` solo con esos campos;
 * - sin enlazar → se busca en Base por un dato que no se repite (ID de Growth, correo, WhatsApp, número de pedido) y,
 *   si está, se enlaza y se llena (sin borrar lo que Base ya tiene); si no, `POST …/records/batch`.
 *
 * Un registro que falla queda con su motivo en `base_records` y no frena a los demás. Un 429 pausa la sincronización el
 * tiempo que pide Base; una llave que ya no sirve pone la conexión en `error`.
 */
final class PushToBase
{
    public const CHUNK = 200;

    /**
     * Altas por petición (revisión 2026-12): Base acepta hasta `BaseClient::BATCH_MAX`, pero un lote que se corta pudo
     * quedar creado sin que lo sepamos; con lotes chicos se corta menos y lo que quedó se encuentra por el ID de Growth.
     */
    public const CREATE_BATCH = 100;

    public const MAX_FAILURES = 8;

    /** Se lee hasta 5 s antes de ahora: lo del último segundo puede seguir escribiéndose. */
    public const SETTLE_SECONDS = 5;

    /**
     * @return array{created: int, updated: int, linked: int, failed: int, done: bool}
     */
    public function handle(BaseSync $sync, float $budget = 40.0): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'linked' => 0, 'failed' => 0, 'done' => false];
        $connection = BaseConnection::query()->find($sync->connection_id);
        $workspace = Workspace::query()->find($sync->workspace_id);
        if ($connection === null || $workspace === null || ! $connection->isActive() || ! $sync->enabled) {
            return $stats;
        }
        if ($sync->paused_until !== null && $sync->paused_until->isFuture()) {
            return $stats;
        }
        $client = BaseClient::for($connection);
        $started = microtime(true);
        $sync->forceFill(['status' => 'syncing', 'last_run_at' => now()])->save();
        try {
            if ($sync->field_meta === null || $sync->field_meta === [] || $sync->cursor_at === null) {
                FieldMeta::refresh($sync, $client);
            }
            $this->pushIds($sync, $workspace, $client, $this->retryIds($sync), $stats);
            $this->segmentEntries($sync, $workspace, $client, $stats);
            $until = now()->subSeconds(self::SETTLE_SECONDS);
            do {
                $rows = RecordValues::changed($sync, $until, self::CHUNK);
                if ($rows->isNotEmpty()) {
                    $this->pushIds($sync, $workspace, $client, array_values($rows->pluck('id')->map(fn ($id) => (string) $id)->all()), $stats);
                    $last = $rows->last();
                    $sync->forceFill(['cursor_at' => CarbonImmutable::parse((string) $last->updated_at), 'cursor_id' => (string) $last->id])->save();
                }
                $stats['done'] = $rows->count() < self::CHUNK;
            } while (! $stats['done'] && microtime(true) - $started < $budget);
            if ($stats['done'] && $sync->caught_up_at === null && $sync->source === BaseSync::CONTACTS) {
                self::refillClients($sync);
            }
            $sync->forceFill([
                'status' => 'ok', 'last_error' => null, 'last_synced_at' => now(),
                'caught_up_at' => $stats['done'] ? now() : $sync->caught_up_at,
                'stats' => self::sum((array) $sync->stats, $stats),
            ])->save();
        } catch (BaseApiException $e) {
            $this->fail($connection, $sync, $e);
            $sync->forceFill(['stats' => self::sum((array) $sync->stats, $stats)])->save();
        }

        return $stats;
    }

    /**
     * Manda estos registros (los que pasan los filtros de la sincronización).
     *
     * @param  list<string>  $ids
     * @param  array{created: int, updated: int, linked: int, failed: int, done: bool}  $stats
     */
    public function pushIds(BaseSync $sync, Workspace $workspace, BaseClient $client, array $ids, array &$stats): void
    {
        $ids = RecordValues::eligible($sync, $ids);
        $mapping = array_values(array_filter($sync->mapping(), fn ($m) => $sync->meta($m['field_id']) !== [] && GrowthFields::find($sync->source, $m['growth']) !== null));
        if ($ids === [] || $mapping === []) {
            return;
        }
        $catalog = [];
        foreach (GrowthFields::for($sync->source) as $field) {
            $catalog[$field['key']] = $field;
        }
        $values = RecordValues::build($sync, $workspace, $ids, array_values(array_unique(array_column($mapping, 'growth'))));
        $links = BaseRecord::query()->where('sync_id', $sync->id)->whereIn('source_id', array_keys($values))->get()->keyBy('source_id');

        $updates = [];
        $creates = [];
        $hashes = [];
        foreach ($values as $id => $vals) {
            $link = $links->get($id);
            if ($link instanceof BaseRecord && $link->error === BaseRecord::DELETED) {
                continue;
            }
            $stored = $link instanceof BaseRecord ? (array) $link->field_hashes : [];
            $changed = [];
            foreach ($mapping as $m) {
                $kind = $catalog[$m['growth']]['kind'];
                $value = $vals[$m['growth']] ?? null;
                if ($kind === 'relation' && $value === []) {
                    continue; // el cliente aún no está en Base: se llena cuando llegue
                }
                $key = $m['growth'].'@'.$m['field_id'];
                $hashes[$id][$key] = ValueCodec::hash($kind, $value);
                if (($stored[$key] ?? null) !== $hashes[$id][$key]) {
                    $changed[$m['field_id']] = [$kind, $value];
                }
            }
            if ($link instanceof BaseRecord && $link->record_id !== null) {
                if ($changed !== []) {
                    // Un registro que nació en Base y aún no recibió nada de Growth: no se borra lo que ya tenía.
                    $updates[$id] = ['record' => $link->record_id, 'fields' => $changed, 'first' => $stored === []];
                } elseif ($link->failed_at !== null) {
                    $link->forceFill(['error' => null, 'failed_at' => null, 'failures' => 0])->save();
                }
            } else {
                $creates[$id] = $changed;
            }
        }
        foreach ($this->match($sync, $client, $creates, $values, $mapping) as $id => $recordId) {
            $updates[$id] = ['record' => $recordId, 'fields' => $creates[$id], 'first' => true];
            unset($creates[$id]);
        }

        $options = new OptionResolver($sync, $client);
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $results = [];
        $this->sendUpdates($sync, $client, $updates, $options, $tz, $results, $hashes, $stats);
        if ($creates !== []) {
            $ids = array_keys($creates);
            $items = [];
            foreach ($creates as $fields) {
                $items[] = ['data' => $this->cells($sync, $fields, $options, $tz, true)];
            }
            $repeated = [];
            foreach (array_chunk($items, self::CREATE_BATCH, true) as $chunk) {
                $offset = (int) array_key_first($chunk);
                $reply = $client->createMany($sync->list_id, array_values($chunk));
                foreach ($reply['created'] as $row) {
                    $id = $ids[$offset + (int) ($row['index'] ?? -1)] ?? null;
                    $record = is_array($row['record'] ?? null) ? $row['record'] : [];
                    if ($id !== null && isset($record['id'])) {
                        $results[$id] = ['record' => (int) $record['id'], 'error' => null];
                        $stats['created']++;
                    }
                }
                foreach ($reply['failed'] as $fail) {
                    $id = $ids[$offset + (int) ($fail['index'] ?? -1)] ?? null;
                    if ($id !== null) {
                        $results[$id] = ['record' => null, 'error' => self::reason($fail)];
                        if (self::isRepeated($fail)) {
                            $repeated[$id] = $creates[$id];
                        } else {
                            $stats['failed']++;
                        }
                    }
                }
            }
            // «… no admite valores repetidos»: el registro ya está en Base (lo creó otra vuelta o un alta que se cortó).
            // Se busca otra vez y se enlaza y llena en esta misma vuelta; el que no aparece queda con su motivo.
            $again = [];
            foreach ($this->match($sync, $client, $repeated, $values, $mapping) as $id => $recordId) {
                $again[$id] = ['record' => $recordId, 'fields' => $repeated[$id], 'first' => true];
                unset($results[$id]);
            }
            $stats['failed'] += count($repeated) - count($again);
            $this->sendUpdates($sync, $client, $again, $options, $tz, $results, $hashes, $stats);
        }
        $options->persist();
        $this->save($sync, $links->all(), $results, $hashes);
    }

    /**
     * `PATCH …/records/batch` de los ya enlazados (o recién emparejados, `first`: sin borrar lo que Base ya tiene).
     *
     * @param  array<string, array{record: int, fields: array<int, array{0: string, 1: mixed}>, first: bool}>  $updates
     * @param  array<string, array{record: int|null, error: string|null, cell_error?: string}>  $results
     * @param  array<string, array<string, string>>  $hashes
     * @param  array{created: int, updated: int, linked: int, failed: int, done: bool}  $stats
     */
    private function sendUpdates(BaseSync $sync, BaseClient $client, array $updates, OptionResolver $options, string $tz, array &$results, array &$hashes, array &$stats): void
    {
        if ($updates === []) {
            return;
        }
        $items = [];
        foreach ($updates as $id => $u) {
            $data = $this->cells($sync, $u['fields'], $options, $tz, $u['first']);
            if ($data === []) {
                $results[$id] = ['record' => $u['record'], 'error' => null]; // enlazado sin nada que llenar
                $stats[$u['first'] ? 'linked' : 'updated']++;
            } else {
                $items[] = ['id' => $u['record'], 'data' => $data];
            }
        }
        $byRecord = array_flip(array_map(fn ($u) => $u['record'], $updates));
        foreach (array_chunk($items, BaseClient::BATCH_MAX) as $chunk) {
            $reply = $client->updateMany($sync->list_id, $chunk);
            foreach ($reply['updated'] as $record) {
                $id = $byRecord[(int) ($record['id'] ?? 0)] ?? null;
                if ($id !== null) {
                    $results[$id] = ['record' => (int) $record['id'], 'error' => null];
                    $stats[$updates[$id]['first'] ? 'linked' : 'updated']++;
                }
            }
            foreach ($reply['failed'] as $fail) {
                $id = $byRecord[(int) ($fail['id'] ?? 0)] ?? null;
                if ($id !== null) {
                    $gone = ($fail['code'] ?? '') === 'not_found' || (int) ($fail['status'] ?? 0) === 404;
                    $results[$id] = ['record' => $gone ? null : $updates[$id]['record'], 'error' => $gone ? BaseRecord::DELETED : self::reason($fail)];
                    $stats['failed'] += $gone ? 0 : 1;
                }
            }
            foreach ($reply['cell_errors'] as $cell) {
                $id = $byRecord[(int) ($cell['id'] ?? 0)] ?? null;
                $fieldId = (int) preg_replace('/\D/', '', (string) ($cell['key'] ?? ''));
                if ($id !== null) {
                    $results[$id] ??= ['record' => $updates[$id]['record'], 'error' => null];
                    foreach (array_keys($hashes[$id] ?? []) as $key) {
                        if (str_ends_with($key, '@'.$fieldId)) {
                            unset($hashes[$id][$key]); // se vuelve a intentar ese campo la próxima vez
                        }
                    }
                    $results[$id]['cell_error'] = self::reason($cell);
                }
            }
        }
    }

    /**
     * Los registros sin enlazar que ya están en Base: por el ID de Growth, el correo, el WhatsApp o el número de pedido
     * (en ese orden), sin tomar uno que ya es de otro registro de esta sincronización.
     *
     * @param  array<string, array<int, array{0: string, 1: mixed}>>  $creates
     * @param  array<string, array<string, mixed>>  $values
     * @param  list<array{growth: string, field_id: int, direction: string}>  $mapping
     * @return array<string, int>
     */
    private function match(BaseSync $sync, BaseClient $client, array $creates, array $values, array $mapping): array
    {
        if ($creates === []) {
            return [];
        }
        $found = [];
        $taken = [];
        foreach (['growth_id', 'email', 'phone', 'number'] as $key) {
            $field = null;
            foreach ($mapping as $m) {
                if ($m['growth'] === $key) {
                    $field = $m['field_id'];
                }
            }
            $pending = array_diff_key($creates, $found);
            if ($field === null || $pending === []) {
                continue;
            }
            $wanted = [];
            foreach (array_keys($pending) as $id) {
                $value = self::matchKey($values[$id][$key] ?? null);
                if ($value !== '') {
                    $wanted[$value][] = $id;
                }
            }
            if ($wanted === []) {
                continue;
            }
            $raw = array_map(fn ($v) => (string) $v, array_keys($wanted));
            foreach ($client->findBy($sync->list_id, $field, $raw) as $record) {
                $recordId = (int) ($record['id'] ?? 0);
                $value = self::matchKey(($record['data'] ?? [])['f'.$field] ?? null);
                if ($recordId === 0 || ! isset($wanted[$value]) || isset($taken[$recordId])) {
                    continue;
                }
                $id = array_shift($wanted[$value]);
                if ($id !== null && ! isset($found[$id])) {
                    $found[$id] = $recordId;
                    $taken[$recordId] = true;
                }
            }
        }
        if ($found !== []) {
            $already = BaseRecord::query()->where('sync_id', $sync->id)->whereIn('record_id', array_values($found))->pluck('source_id', 'record_id')->all();
            $found = array_filter($found, fn ($recordId, $id) => ! isset($already[$recordId]) || $already[$recordId] === $id, ARRAY_FILTER_USE_BOTH);
        }

        return $found;
    }

    /**
     * Las celdas de Base de unos campos. En el primer envío (crear o enlazar) no van los vacíos: no se borra lo que Base
     * ya tenía.
     *
     * @param  array<int, array{0: string, 1: mixed}>  $fields
     * @return array<string, mixed>
     */
    private function cells(BaseSync $sync, array $fields, OptionResolver $options, string $tz, bool $first): array
    {
        $data = [];
        foreach ($fields as $fieldId => [$kind, $value]) {
            $meta = $sync->meta($fieldId);
            $type = (string) ($meta['type'] ?? 'text');
            $cell = ValueCodec::toBase($kind, $meta, $value, in_array($type, ['select', 'multi_select'], true) ? $options->for($fieldId) : null, $tz);
            if ($first && ($cell === null || $cell === [] || $cell === false)) {
                continue;
            }
            $data['f'.$fieldId] = $cell;
        }

        return $data;
    }

    /**
     * @param  array<string, BaseRecord>  $links
     * @param  array<string, array{record: int|null, error: string|null, cell_error?: string}>  $results
     * @param  array<string, array<string, string>>  $hashes
     */
    private function save(BaseSync $sync, array $links, array $results, array $hashes): void
    {
        $now = now();
        $rows = [];
        foreach ($results as $id => $result) {
            $link = $links[$id] ?? null;
            $ok = $result['error'] === null;
            $error = $result['error'] ?? ($result['cell_error'] ?? null);
            $rows[] = [
                'workspace_id' => $sync->workspace_id,
                'sync_id' => $sync->id,
                'source_id' => $id,
                'record_id' => $result['record'],
                'field_hashes' => $ok ? json_encode((object) array_merge($link instanceof BaseRecord ? (array) $link->field_hashes : [], $hashes[$id] ?? [])) : ($link instanceof BaseRecord && $link->field_hashes !== null && $result['record'] !== null ? json_encode((object) $link->field_hashes) : null),
                'origin' => $link instanceof BaseRecord ? $link->origin : 'growth',
                'synced_at' => $ok ? $now : $link?->synced_at,
                'error' => $error !== null ? mb_substr($error, 0, 255) : null,
                'failed_at' => $ok || $error === BaseRecord::DELETED ? null : $now,
                'failures' => $ok ? 0 : ($error === BaseRecord::DELETED ? 0 : ($link instanceof BaseRecord ? $link->failures : 0) + 1),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('base_records')->upsert($chunk, ['sync_id', 'source_id'], ['record_id', 'field_hashes', 'synced_at', 'error', 'failed_at', 'failures']);
        }
    }

    /**
     * Los que fallaron y ya esperaron lo suficiente (5 minutos por cada falla, hasta 6 horas).
     *
     * @return list<string>
     */
    private function retryIds(BaseSync $sync): array
    {
        $now = now();

        return array_values(BaseRecord::query()->where('sync_id', $sync->id)->whereNotNull('failed_at')->where('failures', '<', self::MAX_FAILURES)
            ->orderBy('failed_at')->limit(self::CHUNK)->get(['source_id', 'failed_at', 'failures'])
            ->filter(fn (BaseRecord $r) => $r->failed_at !== null && $r->failed_at->lte($now->copy()->subMinutes(min(360, 5 * $r->failures))))
            ->pluck('source_id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * Los contactos que entraron al grupo elegido desde la última vuelta (si no cambiaron, el cursor no los ve).
     *
     * @param  array{created: int, updated: int, linked: int, failed: int, done: bool}  $stats
     */
    private function segmentEntries(BaseSync $sync, Workspace $workspace, BaseClient $client, array &$stats): void
    {
        $segment = $sync->option('segment_id');
        if ($sync->source !== BaseSync::CONTACTS || ! is_string($segment)) {
            return;
        }
        if ($sync->segment_cursor_at === null) {
            $sync->forceFill(['segment_cursor_at' => now()])->save(); // la primera vuelta completa los lleva a todos

            return;
        }
        $rows = DB::table('segment_memberships')->where('workspace_id', $sync->workspace_id)->where('segment_id', $segment)
            ->where('entered_at', '>', $sync->segment_cursor_at)->orderBy('entered_at')->limit(self::CHUNK)->get(['contact_id', 'entered_at']);
        if ($rows->isEmpty()) {
            return;
        }
        $this->pushIds($sync, $workspace, $client, array_values($rows->pluck('contact_id')->map(fn ($id) => (string) $id)->all()), $stats);
        $sync->forceFill(['segment_cursor_at' => CarbonImmutable::parse((string) $rows->last()->entered_at)])->save();
    }

    private function fail(BaseConnection $connection, BaseSync $sync, BaseApiException $e): void
    {
        $words = $e->words();
        if ($e->isAuth() || $e->isReadOnly()) {
            $connection->forceFill(['status' => 'error', 'last_error' => mb_substr($words, 0, 255)])->save();
        }
        // Un plan sin lugar o un rol sin permiso no se arreglan solos en un minuto: se espera antes de volver a pedir
        // («Sincronizar ahora» y «Volver a intentar» quitan la espera).
        $pause = match (true) {
            $e->isRateLimited() => now()->addSeconds(max(30, $e->retryAfter ?? 60)),
            $e->isTemporary() => now()->addMinutes(2),
            $e->isPlanLimit() => now()->addMinutes(30),
            $e->isForbidden() || $e->status === 403 => now()->addMinutes(15),
            default => null,
        };
        $sync->forceFill([
            'status' => $e->isRateLimited() ? 'ok' : 'error',
            'last_error' => $e->isRateLimited() ? null : mb_substr($words, 0, 255),
            'paused_until' => $pause,
        ])->save();
        Log::info('igr.imagina_base.push_failed', ['sync' => $sync->publicId(), 'code' => $e->errorCode, 'status' => $e->status]);
    }

    /**
     * Cuando los contactos terminan de llegar a Base por primera vez, los leads y pedidos con el campo «Cliente» vuelven
     * a pasar (solo va lo que cambió: ese campo).
     */
    private static function refillClients(BaseSync $contacts): void
    {
        foreach (BaseSync::query()->where('connection_id', $contacts->connection_id)->whereIn('source', [BaseSync::LEADS, BaseSync::ORDERS])->get() as $other) {
            if ($other->fieldFor('contact') !== null) {
                $other->forceFill(['cursor_at' => null, 'cursor_id' => null])->save();
            }
        }
    }

    /** El valor que se compara para no duplicar: correo en minúsculas, WhatsApp solo con cifras y `+`. */
    private static function matchKey(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $text = mb_strtolower(trim((string) $value));
        if (preg_match('/\A\+?[\d\s().-]{7,}\z/', $text) === 1) {
            $text = (string) preg_replace('/[^\d+]/', '', $text);
        }

        return $text;
    }

    /**
     * El motivo de Base en palabras, sin correos ni teléfonos (Base cita el valor: «ana@… ya está en otro registro»).
     *
     * @param  array<string, mixed>  $fail
     */
    private static function reason(array $fail): string
    {
        $message = trim((string) ($fail['message'] ?? ''));
        $errors = $fail['errors'] ?? null;
        if (is_array($errors) && $errors !== []) {
            $first = reset($errors);
            $detail = trim(is_array($first) ? (string) reset($first) : (string) $first);
            if ($detail !== '' && ! str_contains($message, $detail)) {
                $message .= ' '.$detail;
            }
        }

        return mb_substr(Pii::scrub(trim($message) !== '' ? trim($message) : (string) ($fail['code'] ?? 'error')), 0, 255);
    }

    /**
     * ¿Base rechazó el alta porque un campo «Sin repetidos» ya tiene ese valor en otro registro? (400
     * `validation_failed` con «… no admite valores repetidos» en `errors.<slug>`.)
     *
     * @param  array<string, mixed>  $fail
     */
    private static function isRepeated(array $fail): bool
    {
        $texts = [(string) ($fail['message'] ?? '')];
        foreach ((array) ($fail['errors'] ?? []) as $error) {
            $texts[] = is_array($error) ? implode(' ', array_map(fn ($e) => is_scalar($e) ? (string) $e : '', $error)) : (is_scalar($error) ? (string) $error : '');
        }

        return str_contains(mb_strtolower(implode(' ', $texts)), 'no admite valores repetidos');
    }

    /**
     * @param  array<string, mixed>  $total
     * @param  array{created: int, updated: int, linked: int, failed: int, done: bool}  $run
     * @return array<string, mixed>
     */
    private static function sum(array $total, array $run): array
    {
        foreach (['created', 'updated', 'linked'] as $key) {
            $total[$key] = (int) ($total[$key] ?? 0) + $run[$key];
        }
        $total['last_run'] = ['created' => $run['created'], 'updated' => $run['updated'], 'linked' => $run['linked'], 'failed' => $run['failed'], 'at' => now()->toIso8601String()];

        return $total;
    }
}
