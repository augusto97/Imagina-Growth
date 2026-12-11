<?php

declare(strict_types=1);

use App\Domain\Workspaces\Support\BusinessHours;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un solo horario por día (0.34.0, revisión de módulos A11, modulos.md M01): pasa `workspaces.settings.business_hours`
 * de una franja para todos los días (`{days, start, end}`) a un horario por día con «cerrado en festivos» (cerrado, como
 * funcionaba). Los espacios de trabajo sin horario en Tu negocio que sí tenían los días y horas del agente
 * (`ai_agent_settings.handoff_rules.hours`, antes de la 0.8.0) los reciben como su horario: así el negocio y el agente
 * tienen uno solo. No se borra nada: lo del agente se queda donde estaba (es el respaldo de `AgentAttention::teamHours`)
 * y lo que el negocio escribió sobre horarios en la ficha del agente sigue como aclaración.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workspaces')->select(['id', 'settings'])->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $settings = json_decode((string) ($row->settings ?? ''), true);
                $settings = is_array($settings) ? $settings : [];
                $saved = $settings['business_hours'] ?? null;
                if (is_array($saved)) {
                    if (! BusinessHours::isLegacy($saved)) {
                        continue;
                    }
                    $settings['business_hours'] = BusinessHours::fromLegacy($saved);
                } else {
                    $agent = DB::table('ai_agent_settings')->where('workspace_id', $row->id)->value('handoff_rules');
                    $rules = json_decode((string) ($agent ?? ''), true);
                    $hours = is_array($rules) && is_array($rules['hours'] ?? null) ? $rules['hours'] : null;
                    if ($hours === null || ! isset($hours['days'])) {
                        continue;
                    }
                    $settings['business_hours'] = BusinessHours::fromLegacy($hours);
                }
                DB::table('workspaces')->where('id', $row->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    /**
     * De vuelta a una franja: los días que abre con la apertura más temprana y el cierre más tarde. Lo que se copió del
     * agente queda (el agente lo sigue teniendo igual).
     */
    public function down(): void
    {
        DB::table('workspaces')->select(['id', 'settings'])->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $settings = json_decode((string) ($row->settings ?? ''), true);
                $saved = is_array($settings) ? ($settings['business_hours'] ?? null) : null;
                if (! is_array($saved) || BusinessHours::isLegacy($saved)) {
                    continue;
                }
                $span = BusinessHours::span($saved) ?? ['start' => '08:00', 'end' => '18:00'];
                $settings['business_hours'] = ['days' => BusinessHours::openDays($saved), 'start' => $span['start'], 'end' => $span['end']];
                DB::table('workspaces')->where('id', $row->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE)]);
            }
        });
    }
};
