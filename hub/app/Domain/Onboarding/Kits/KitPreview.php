<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Onboarding\Kits\Parts\FaqsPart;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * «Esto queda listo para que lo revises» (0.89.0): lo que trae un oficio frente a lo que este negocio ya tiene, cosa por cosa, y los
 * datos por completar con lo que ya se sabe de cada uno. No cambia nada.
 */
final class KitPreview
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly AiGateway $ai, private readonly AiAvailability $availability) {}

    /** @return array<string, mixed> */
    public function for(Workspace $workspace, Kit $kit, ?string $userId = null): array
    {
        return $this->current->run($workspace, function () use ($workspace, $kit, $userId): array {
            $run = new KitRun($workspace, $kit, BusinessKit::current($kit->key), $userId);
            $last = BusinessKit::lastApplied();

            return [
                'kit' => self::head($kit) + ['practice' => $kit->practice(), 'address' => $kit->agent['personality']['address'] ?? 'tu'],
                'applied' => self::applied($run->row),
                'other' => $last !== null && $last->kit !== $kit->key ? self::applied($last) : null,
                'blanks' => array_map(fn (array $b): array => $b + $run->known[$b['key']], $kit->blanks),
                'parts' => $this->parts($run),
                'try' => $this->try($run),
            ];
        });
    }

    /**
     * ¿Se puede probar el agente al terminar? Con el agente en el plan y la IA respondiendo; si no, por qué (`AiAvailability`). `live`:
     * ya les responde a los clientes, así que lo del oficio espera a que lo publiquen.
     *
     * @return array{included: bool, available: bool, reason: string|null, live: bool}
     */
    private function try(KitRun $run): array
    {
        $included = $run->context->module('ai_agent');
        $available = $included && $this->ai->available($run->workspace->id);

        return ['included' => $included, 'available' => $available, 'reason' => $included && ! $available ? $this->availability->reason($run->workspace->id) : null, 'live' => $included && FaqsPart::live()];
    }

    /** @return array{key: string, name: string, icon: string, examples: string, summary: string, vertical: string} lo que se ve al elegirlo */
    public static function head(Kit $kit): array
    {
        return ['key' => $kit->key, 'name' => $kit->name, 'icon' => $kit->icon, 'examples' => $kit->examples, 'summary' => $kit->summary, 'vertical' => $kit->vertical];
    }

    /** @return array{kit: string, name: string, icon: string, applied_at: string|null, undo_until: string|null, can_undo: bool}|null */
    public static function applied(?BusinessKit $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $kit = KitCatalog::find($row->kit, $row->country);

        return ['kit' => $row->kit, 'name' => $kit->name ?? $row->kit, 'icon' => $kit->icon ?? 'store', 'applied_at' => $row->applied_at?->toIso8601String(),
            'undo_until' => $row->undoUntil()?->toIso8601String(), 'can_undo' => $row->canUndo()];
    }

    /** @return list<array{key: string, group: string, blocked: string|null, optional: bool, notice: string|null, items: list<array<string, mixed>>}> */
    private function parts(KitRun $run): array
    {
        $out = [];
        $all = KitParts::all();
        foreach (KitParts::KEYS as $key) {
            ['part' => $part, 'group' => $group] = $all[$key];
            $blocked = KitParts::included($run, $part) ? null : RequirePlanModule::message((string) $part->module());
            $items = $part->items($run);
            if ($items !== []) {
                $out[] = ['key' => $key, 'group' => $group, 'blocked' => $blocked, 'optional' => $blocked === null && $part->optional($run),
                    'notice' => $blocked === null ? $part->notice($run) : null, 'items' => array_map(fn (KitItem $i): array => $i->toArray(), $items)];
            }
        }

        return $out;
    }
}
