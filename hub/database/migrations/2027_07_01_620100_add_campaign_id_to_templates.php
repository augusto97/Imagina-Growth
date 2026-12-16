<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El mensaje de cada campaña es suyo (0.62.0, modulos.md M08 y M10).
 *
 * `templates.campaign_id`: la campaña dueña del mensaje. Un mensaje con campaña no sale en Plantillas ni en los
 * selectores de las automatizaciones, la IA o la bandeja; «Guardar como plantilla» hace una copia sin campaña.
 *
 * Los mensajes que ya se crearon solos para una campaña pasan a ser de ella, con una regla conservadora: el nombre que
 * les ponía el hub («WhatsApp · Campaña» del asistente, «Campaña · IA» del copiloto y «Campaña · correo» del
 * calendario), usados por una sola campaña y por ningún otro módulo (automatizaciones, seguimientos, avisos, reseñas, widgets…). Las plantillas creadas a mano no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->char('campaign_id', 26)->nullable()->after('workspace_id');
            $table->index(['workspace_id', 'campaign_id']);
        });

        $this->adoptCampaignMessages();
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'campaign_id']);
            $table->dropColumn('campaign_id');
        });
    }

    private function adoptCampaignMessages(): void
    {
        // Qué campañas usan cada plantilla (el mensaje principal y las variantes de la prueba A/B).
        $uses = [];
        DB::table('campaigns')->orderBy('id')->select(['id', 'workspace_id', 'template_id', 'variants'])->chunk(500, function ($rows) use (&$uses) {
            foreach ($rows as $c) {
                $ids = $c->template_id !== null ? [(string) $c->template_id] : [];
                $variants = is_string($c->variants) ? json_decode($c->variants, true) : null;
                foreach (is_array($variants) ? $variants : [] as $v) {
                    if (is_array($v) && is_string($v['template_id'] ?? null) && $v['template_id'] !== '') {
                        $ids[] = $v['template_id'];
                    }
                }
                foreach (array_unique($ids) as $id) {
                    $uses[$id][(string) $c->id] = (string) $c->workspace_id;
                }
            }
        });

        foreach (array_chunk(array_keys($uses), 500) as $chunk) {
            $templates = DB::table('templates')->whereIn('id', $chunk)->whereNull('campaign_id')->get(['id', 'workspace_id', 'name', 'library_key']);
            foreach ($templates as $t) {
                $campaigns = $uses[(string) $t->id] ?? [];
                if (count($campaigns) !== 1 || ! self::madeForCampaign((string) $t->name, $t->library_key)) {
                    continue;
                }
                $campaignId = (string) array_key_first($campaigns);
                if ($campaigns[$campaignId] !== (string) $t->workspace_id) {
                    continue;
                }
                if (self::usedElsewhere((string) $t->workspace_id, (string) $t->id)) {
                    continue;
                }
                DB::table('templates')->where('id', $t->id)->update(['campaign_id' => $campaignId, 'library_key' => null]);
            }
        }
    }

    /**
     * Donde otro módulo guarda el ID de una plantilla (automatizaciones, seguimientos de leads y del agente, avisos de
     * stock y precio, reseñas y encuestas, widgets, páginas de captura y estrategias). El ID es un ULID: si aparece en
     * el JSON, la plantilla se usa ahí y se queda en Plantillas.
     */
    private const REFERENCES = [
        ['flow_versions', 'graph'], ['workspaces', 'settings'], ['lead_settings', 'assistant'], ['lead_settings', 'alerts'],
        ['commerce_settings', 'watches'], ['onsite_widgets', 'content'], ['workspace_strategies', 'refs'],
        ['workspace_strategies', 'settings'], ['ai_agent_settings', 'follow_up'], ['ai_agents', 'follow_up'],
        ['landing_pages', 'settings'], ['survey_definitions', 'trigger'],
    ];

    private static function usedElsewhere(string $workspaceId, string $templateId): bool
    {
        foreach (self::REFERENCES as [$table, $column]) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }
            $owner = $table === 'workspaces' ? 'id' : 'workspace_id';
            if (DB::table($table)->where($owner, $workspaceId)->where($column, 'like', '%'.$templateId.'%')->exists()) {
                return true;
            }
        }

        return false;
    }

    /** El nombre que el hub les ponía a los mensajes que creaba para una campaña. */
    private static function madeForCampaign(string $name, ?string $libraryKey): bool
    {
        if (str_starts_with($name, 'WhatsApp · ') && $libraryKey === null) {
            return true; // «Escribir uno nuevo» del asistente (0.28.0)
        }
        if (str_ends_with($name, ' · IA') && $libraryKey === null) {
            return true; // «Crear con IA» (copiloto)
        }

        return str_ends_with($name, ' · correo') && ($libraryKey === null || str_starts_with($libraryKey, 'gal_')); // calendario comercial
    }
};
