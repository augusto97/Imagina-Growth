<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\FlowSecrets;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Support\Tenancy\CurrentWorkspace;

/** Forma JSON de un flujo para la SPA. Los IDs internos de exclusiones salen como públicos. */
final class FlowPresenter
{
    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    public static function summary(Flow $flow, array $stats = []): array
    {
        return [
            'id' => $flow->publicId(),
            'name' => $flow->name,
            'description' => $flow->description,
            'status' => $flow->status,
            'template_key' => $flow->template_key,
            'trigger' => $flow->trigger,
            'goal' => $flow->goal,
            'holdout_pct' => $flow->holdout_pct,
            'has_published' => $flow->current_version_id !== null,
            'activated_at' => $flow->activated_at?->toIso8601String(),
            // Prendida desde una estrategia, espera que Meta apruebe sus textos de WhatsApp (0.28.0, revisión M1).
            'waiting' => $flow->waiting_since !== null ? ['since' => $flow->waiting_since->toIso8601String(), 'reason' => $flow->waiting_reason] : null,
            'updated_at' => $flow->updated_at?->toIso8601String(),
            'stats' => $stats + ['entered' => 0, 'live' => 0, 'converted' => 0, 'not_needed' => 0],
        ];
    }

    /**
     * @param  array<string, list<string>>  $issues
     * @return array<string, mixed>
     */
    public static function detail(Flow $flow, array $issues, bool $canManage): array
    {
        $draft = $flow->draftVersion();
        $current = $flow->currentVersion();
        $versions = FlowVersion::query()->where('flow_id', $flow->id)->whereNotNull('published_at')->orderByDesc('version')->limit(50)->get();
        $editing = $flow->editing();
        $exclusions = Flow::query()->whereKey((array) ($editing['exclusions'] ?? []))->get()->map(fn (Flow $f) => $f->publicId())->values()->all();

        // El constructor edita los ajustes del borrador; en `pending`, los que aún no valen porque falta publicar (0.78.0).
        return array_merge(self::summary($flow), ['trigger' => $editing['trigger'], 'goal' => $editing['goal']]) + [
            'pending' => $flow->current_version_id === null ? [] : array_keys((array) ($draft->settings ?? [])),
            'revision' => SaveFlow::revision($flow),
            'reentry_policy' => $editing['reentry_policy'] ?? ['mode' => 'once'],
            'exclusions' => $exclusions,
            'graph' => ($draft ?? $current) === null ? ['nodes' => [], 'edges' => []] : ($draft ?? $current)->graph,
            'has_draft' => $draft !== null,
            'draft_version' => $draft?->version,
            'current_version' => $current === null ? null : ['id' => $current->publicId(), 'version' => $current->version, 'published_at' => $current->published_at?->toIso8601String()],
            'versions' => $versions->map(fn (FlowVersion $v) => ['id' => $v->publicId(), 'version' => $v->version, 'published_at' => $v->published_at?->toIso8601String()])->values()->all(),
            'issues' => (object) $issues,
            // Sin activar todavía, los canales que le faltan por conectar (0.84.0): se dicen antes de activarla, no con un error después.
            'missing_channels' => $flow->status === Flow::ACTIVE ? [] : FlowChannels::connected()->missing(($draft ?? $current)?->graph),
            // Al borrador solo le falta que Meta apruebe sus mensajes (0.84.0): no hay nada que corregir y se activa solo.
            'waits_for_meta' => $flow->status === Flow::DRAFT && WaitingForMeta::isAllThatIsLeft($flow->workspace_id, ($draft ?? $current)->graph ?? [], $issues),
            'webhook' => $canManage && in_array('webhook', [$flow->trigger['type'] ?? null, $editing['trigger']['type'] ?? null], true)
                ? ['url' => rtrim((string) config('app.url'), '/').'/webhooks/flows/'.FlowSecrets::inboundToken($flow)]
                : null,
            'webhook_secret' => $canManage ? FlowSecrets::webhookSecret($flow) : null,
            // Encendida, su estado en palabras: lo mismo que dice la lista (0.89.0).
            'health' => FlowHealth::single(app(CurrentWorkspace::class)->get(), $flow),
        ];
    }
}
