<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Tools\OrganizeTools;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;

/**
 * Dónde está en el embudo la persona del turno (0.46.0, inteligencia.md §6.19): su lead abierto, su embudo y la etapa.
 * Lo usan el contexto del agente (lo que hace en esa etapa, `StageRules::guide`) y la herramienta que mueve la etapa
 * (`Tools\OrganizeTools::STAGE`).
 *
 * En «Pruébalo» no hay persona: la etapa de la situación de prueba (`situation.stage`) o la primera abierta del embudo
 * principal, sin lead y sin crear nada. Null si no tiene lead abierto o si su etapa ya no está abierta en su embudo.
 */
final class LeadStagePlace
{
    /**
     * Las líneas del contexto del turno: lo que el dueño escribió para la etapa (`StageRules::guide`) y, si el agente
     * puede mover la etapa en este turno (`move_lead_stage` prendido y atiende solo o en «Pruébalo»), a cuáles puede
     * pasar y cuándo. Nada si la persona no está en el embudo.
     *
     * @return list<string>
     */
    public static function lines(AgentRun $run): array
    {
        $place = self::of($run);
        if ($place === null) {
            return [];
        }
        $lines = StageRules::guide($place['pipeline'], $place['stage']);
        $moves = $run->organizing && $run->settings->organizeRules()['stage']['enabled']
            ? StageRules::forward($place['pipeline'], $place['stage']) : [];
        if ($moves === []) {
            return $lines;
        }
        if ($lines === []) {
            $lines[] = 'La persona está en la etapa «'.($place['pipeline']->stage($place['stage'])['label'] ?? $place['stage']).'» del embudo de ventas.';
        }
        $options = array_map(fn (array $s) => $s['key'].' («'.$s['label'].'»)'.($s['advance_when'] !== null ? ': cuando '.rtrim($s['advance_when'], '.') : ''), $moves);
        $lines[] = 'Si el chat muestra que avanzó, pásala con '.OrganizeTools::STAGE.' a una de estas etapas: '.implode('; ', $options).'.';

        return $lines;
    }

    /** @return array{pipeline: LeadPipeline, stage: string, lead: Lead|null}|null */
    public static function of(AgentRun $run): ?array
    {
        if ($run->isTest) {
            $pipeline = LeadPipeline::query()->where('workspace_id', $run->workspace->id)
                ->orderByDesc('is_default')->orderBy('created_at')->first();
            if ($pipeline === null) {
                return null;
            }
            $wanted = is_string($run->situation['stage'] ?? null) ? $run->situation['stage'] : '';
            $stage = $wanted !== '' && ($pipeline->stage($wanted)['kind'] ?? null) === 'open' ? $wanted : Pipelines::firstOpen($pipeline);

            return ($pipeline->stage($stage)['kind'] ?? null) === 'open' ? ['pipeline' => $pipeline, 'stage' => $stage, 'lead' => null] : null;
        }
        if ($run->contact === null) {
            return null;
        }
        $lead = Lead::query()->where('workspace_id', $run->workspace->id)->where('contact_id', $run->contact->id)
            ->whereNull('won_at')->whereNull('lost_at')->orderByDesc('created_at')->first();
        if ($lead === null) {
            return null;
        }
        $pipeline = Pipelines::for($lead);
        $stage = (string) $lead->stage;

        return ($pipeline->stage($stage)['kind'] ?? null) === 'open' ? ['pipeline' => $pipeline, 'stage' => $stage, 'lead' => $lead] : null;
    }
}
