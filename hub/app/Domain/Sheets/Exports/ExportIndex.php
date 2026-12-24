<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Las hojas donde un negocio está guardando algo, en caché (5 min): sin ninguna, un cambio en un pedido o en un cliente no toca la base. Una
 * rota sigue juntando lo pendiente; una en pausa, no. Se olvida al crear, cambiar, pausar o quitar una hoja.
 *
 * Una que se llenó (`closed`) sigue corrigiendo lo que ya tiene y no recibe nada nuevo.
 *
 * @phpstan-type Entry array{id: string, subject: string, subject_id: string|null, form: string|null, form_key: string|null, since: string, closed: bool, after: list<string>}
 */
final class ExportIndex
{
    /** @return list<Entry> */
    public static function for(string $workspaceId): array
    {
        /** @var list<Entry> */
        return Cache::remember(self::key($workspaceId), 300, fn (): array => SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('use', 'export')
            ->whereIn('status', ['on', 'broken'])->orderBy('id')->get()->map(fn (SheetLink $l): array => [
                'id' => $l->id, 'subject' => (string) $l->subject, 'subject_id' => $l->subject_id, 'form' => $l->options['form'] ?? null, 'form_key' => $l->options['form_key'] ?? null,
                'since' => ($l->since ?? $l->created_at ?? now())->toIso8601String(), 'closed' => $l->closed(), 'after' => array_values((array) ($l->options['after'] ?? [])),
            ])->values()->all());
    }

    /** @return list<Entry> las que guardan esa clase de registro */
    public static function of(string $workspaceId, string $record): array
    {
        return array_values(array_filter(self::for($workspaceId), fn (array $l): bool => in_array($record, ExportSubjects::RECORDS[$l['subject']] ?? [], true)
            && ($l['subject'] !== 'form' || (ExportSubjects::FORMS[$l['form']] ?? null) === $record)));
    }

    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'sheets:exports');
    }
}
