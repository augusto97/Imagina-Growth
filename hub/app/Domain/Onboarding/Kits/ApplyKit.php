<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Onboarding\Kits\Parts\ProfilePart;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Deja listo un negocio para su oficio (0.89.0, docs/diseno/se-mantiene-solo.md §5.3): agrega de cada parte elegida lo que falta y
 * nada más. Lo que el negocio ya tiene no se toca, y aplicarlo otra vez no repite nada: pone al día lo suyo que nadie cambió si un
 * dato es otro y suma lo que estaba esperando un dato.
 *
 * **Todo queda en borrador, apagado o por aprobar.** No prende el agente, no publica, no activa automatizaciones y no manda
 * plantillas a Meta.
 */
final class ApplyKit
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>|null  $parts  las elegidas (`KitParts::KEYS`); null: todas las que no cambian algo en uso (`KitPart::optional`)
     * @param  array<string, string>  $answers  «Completa estos datos», por su clave
     * @param  array<string, string>  $shown  lo que decía cada dato cuando la persona lo cambió
     * @return array{done: array<string, array{added: int, updated: int, asked: int, waiting: int}>, failed: list<array{part: string, message: string}>}
     */
    public function handle(Workspace $workspace, Kit $kit, ?array $parts, array $answers, array $shown, ?string $userId): array
    {
        return $this->current->run($workspace, fn (): array => KitParts::exclusive($workspace, function () use ($workspace, $kit, $parts, $answers, $shown, $userId): array {
            $run = new KitRun($workspace, $kit, BusinessKit::current($kit->key), $userId, $answers, $shown);
            $row = $this->row($run);
            $done = [];
            $failed = [];
            foreach (KitParts::all() as $key => ['part' => $part]) {
                $chosen = $key === ProfilePart::KEY || ($parts !== null ? in_array($key, $parts, true) : ! $part->optional($run));
                if (! $chosen || ! KitParts::included($run, $part)) {
                    continue;
                }
                $result = KitParts::run($run, $row, fn (): array => $part->apply($run), __('kits.errors.part'));
                if (! $result['ok']) {
                    $failed[] = ['part' => $key, 'message' => $result['message']];
                } elseif ($key !== ProfilePart::KEY) {
                    $done[$key] = self::count($result['value']);
                }
            }
            StrategyCache::bump($workspace->id);
            $added = array_filter(array_map(fn (array $d): int => $d['added'], $done));
            $this->audit->handle('kit.applied', $row, ['kit' => $kit->key, 'trade' => $kit->name, 'things_added' => array_sum($added), 'added' => $added, 'failed' => array_column($failed, 'part')], $workspace->id, null, $userId);

            return ['done' => $done, 'failed' => $failed];
        }));
    }

    /** La fila vigente con los datos que escribió la persona. Aplicarlo otra vez vuelve a dar los días para deshacer. */
    private function row(KitRun $run): BusinessKit
    {
        $row = $run->row ?? new BusinessKit(['workspace_id' => $run->workspace->id, 'kit' => $run->kit->key]);
        $values = array_filter(array_replace($row->values(), $run->typed), fn (string $value): bool => $value !== '');
        $row->fill(['country' => $run->workspace->country, 'answers' => ['values' => $values, 'before' => $row->before()], 'applied_by' => $run->userId, 'applied_at' => now()])->save();

        return $row;
    }

    /**
     * @param  list<KitItem>  $items
     * @return array{added: int, updated: int, asked: int, waiting: int}
     */
    private static function count(array $items): array
    {
        $states = array_count_values(array_map(fn (KitItem $i): string => $i->state, $items));

        return ['added' => $states[KitItem::NEW] ?? 0, 'updated' => $states[KitItem::UPDATE] ?? 0, 'asked' => $states[KitItem::ASK] ?? 0, 'waiting' => $states[KitItem::WAITING] ?? 0];
    }
}
