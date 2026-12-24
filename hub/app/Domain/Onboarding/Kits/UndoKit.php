<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * «Deshacer» (0.89.0): quita lo que agregó el oficio y nadie ha tocado, durante `BusinessKit::UNDO_DAYS` días. Lo que alguien cambió,
 * activó o ya se usa se queda, y se dice cuál. Lo del agente se quita de su borrador: si ya se había publicado, los chats siguen
 * igual hasta volver a publicar.
 */
final class UndoKit
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** @return array{removed: int, kept: list<string>, failed: list<array{part: string, message: string}>} */
    public function handle(Workspace $workspace, Kit $kit, ?string $userId): array
    {
        return $this->current->run($workspace, fn (): array => KitParts::exclusive($workspace, function () use ($workspace, $kit, $userId): array {
            $row = BusinessKit::current($kit->key);
            if ($row === null) {
                throw ValidationException::withMessages(['kit' => __('kits.errors.not_applied')]);
            }
            if (! $row->canUndo()) {
                throw ValidationException::withMessages(['kit' => __('kits.errors.too_late', ['days' => BusinessKit::UNDO_DAYS])]);
            }
            // Las palabras de cada dato son las del país con que se aplicó.
            $run = new KitRun($workspace, KitCatalog::find($kit->key, $row->country) ?? $kit, $row, $userId);
            $total = count($run->ledger->all());
            $kept = [];
            $failed = [];
            // Al revés de como se puso: lo último que se agregó es lo primero que se quita.
            foreach (array_reverse(KitParts::all()) as $key => ['part' => $part]) {
                $entries = array_values(array_filter($run->ledger->all(), fn (array $e): bool => $e['part'] === $key));
                if ($entries === []) {
                    continue;
                }
                $result = KitParts::run($run, $row, function () use ($run, $part, $key, $entries): array {
                    $stay = $part->undo($run, $entries);
                    foreach ($entries as $entry) {
                        $run->ledger->forget($key, $entry['item']);
                    }

                    return $stay;
                }, __('kits.errors.undo_part'));
                $result['ok'] ? $kept = [...$kept, ...$result['value']] : $failed[] = ['part' => $key, 'message' => $result['message']];
            }
            if ($failed === []) {
                $row->forceFill(['undone_at' => now(), 'undone_by' => $userId])->save();
            }
            StrategyCache::bump($workspace->id);
            $removed = max(0, $total - count($run->ledger->all()) - count($kept));
            $this->audit->handle('kit.undone', $row, ['kit' => $kit->key, 'trade' => $kit->name, 'things_removed' => $removed, 'things_kept' => count($kept) ?: null, 'failed' => array_column($failed, 'part')], $workspace->id, null, $userId);

            return ['removed' => $removed, 'kept' => array_values(array_unique($kept)), 'failed' => $failed];
        }));
    }
}
