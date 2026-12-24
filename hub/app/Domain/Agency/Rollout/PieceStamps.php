<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Un sello barato de cada pieza (0.94.0): con unas pocas consultas para doscientos clientes se sabe en cuáles algo se movió, y solo en esos se
 * vuelve a comparar entera ({@see Installs::check}). Suma lo que se compara, no la fecha: lo que cambia solo (cifras, usos) no mueve el sello.
 */
final class PieceStamps
{
    private const COLUMNS = [
        'flows' => ['description', 'trigger', 'goal', 'reentry_policy', 'template_key'],
        'segments' => ['description', 'folder', 'definition'],
        'onsite_widgets' => ['priority', 'targeting', 'design', 'content', 'variants', 'consent_config', 'coupon_config'],
        'templates' => ['channel', 'category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'wa_compose', 'sms_allow_multipart', 'library_key'],
        'campaigns' => ['channel', 'audience', 'template_id', 'variants', 'ab_config', 'send_mode'],
    ];

    private const TABLES = ['flow' => 'flows', 'segment' => 'segments', 'widget' => 'onsite_widgets', 'template' => 'templates', 'campaign' => 'campaigns'];

    /**
     * @param  Collection<int, AgencyInstall>  $installs
     * @return array<string, string|null> instalación => su sello; null si la pieza ya no está
     */
    public static function of(Collection $installs): array
    {
        $pieces = $ids = $workspaces = [];
        foreach ($installs as $install) {
            $workspaces[$install->workspace_id] = true;
            $id = $install->kind === 'agent' || $install->piece_id === null ? null : PrefixedId::decode(Piece::PREFIXES[$install->kind] ?? '', $install->piece_id);
            $pieces[$install->id] = $id;
            if ($id !== null) {
                $ids[self::TABLES[$install->kind]][] = $id;
            }
            foreach (['templates', 'segments'] as $table) {
                $ids[$table] = [...$ids[$table] ?? [], ...array_values(array_filter((array) ($install->uses[$table] ?? []), 'is_string'))];
            }
        }
        $in = array_keys($workspaces);
        /** @var array<string, array<string, string>> $sums */
        $sums = [];
        foreach ($ids as $table => $list) {
            $sums[$table] = $list === [] ? [] : self::sums($table, $in, array_values(array_unique($list)));
        }
        $agents = $installs->contains(fn (AgencyInstall $i): bool => $i->kind === 'agent') ? self::agents($in) : [];
        $out = [];
        foreach ($installs as $install) {
            $own = $install->kind === 'agent' ? ($agents[$install->workspace_id] ?? 'blank') : ($sums[self::TABLES[$install->kind] ?? ''][$pieces[$install->id] ?? ''] ?? null);
            if ($own === null) {
                $out[$install->id] = null;

                continue;
            }
            $used = [];
            foreach (['templates', 'segments'] as $table) {
                foreach ((array) ($install->uses[$table] ?? []) as $id) {
                    $used[] = $id.'='.($sums[$table][$id] ?? '-');
                }
            }
            sort($used);
            $out[$install->id] = sha1($own.'|'.implode('|', $used));
        }

        return $out;
    }

    /**
     * Las que siguen en la cuenta de su cliente. Solo mira si están: para contar muchas de una vez.
     *
     * @param  Collection<int, AgencyInstall>  $installs
     * @return array<string, true> por el ID de la instalación
     */
    public static function alive(Collection $installs): array
    {
        $out = [];
        foreach ($installs->groupBy('kind') as $kind => $list) {
            if ($kind === 'agent') {
                $out += array_fill_keys($list->pluck('id')->all(), true); // cada negocio tiene el suyo

                continue;
            }
            $ids = array_filter($list->mapWithKeys(fn (AgencyInstall $i): array => [$i->id => PrefixedId::decode(Piece::PREFIXES[$kind] ?? '', (string) $i->piece_id)])->all());
            $table = self::TABLES[$kind];
            $found = self::living(DB::table($table.' as t')->whereIn('t.workspace_id', $list->pluck('workspace_id')->unique()->all())->whereIn('t.id', array_values($ids)), $table)->pluck('t.id')->flip();
            $out += array_map(fn (): bool => true, array_filter($ids, fn (string $id): bool => $found->has($id)));
        }

        return $out;
    }

    /** Sin las que borraron o archivaron. */
    private static function living(Builder $query, string $table): Builder
    {
        return match ($table) {
            'segments' => $query->whereNull('t.deleted_at'),
            'campaigns' => $query->where('t.status', '!=', 'cancelled'),
            default => $query->where('t.status', '!=', 'archived'),
        };
    }

    /**
     * @param  list<string>  $workspaces
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private static function sums(string $table, array $workspaces, array $ids): array
    {
        $columns = array_map(fn (string $c): string => "COALESCE(t.{$c}, '')", self::COLUMNS[$table]);
        $query = DB::table($table.' as t')->whereIn('t.workspace_id', $workspaces)->whereIn('t.id', $ids);
        if ($table === 'flows') {
            // El recorrido que se ve: el borrador si hay, o el publicado; siempre es la versión más nueva.
            $query->leftJoin('flow_versions as v', fn ($j) => $j->on('v.flow_id', 't.id')->on('v.workspace_id', 't.workspace_id')
                ->whereRaw('v.version = (SELECT MAX(w.version) FROM flow_versions w WHERE w.flow_id = t.id)'));
            array_push($columns, "COALESCE(v.graph, '')", "COALESCE(v.settings, '')");
        }
        if ($table === 'onsite_widgets') {
            $query->leftJoin('quizzes as q', fn ($j) => $j->on('q.widget_id', 't.id')->on('q.workspace_id', 't.workspace_id'));
            array_push($columns, "COALESCE(q.questions, '')", "COALESCE(q.outcomes, '')");
        }

        return self::living($query, $table)->selectRaw('t.id, SHA1(CONCAT_WS(CHAR(31), '.implode(', ', $columns).')) as stamp')->pluck('stamp', 'id')->map(strval(...))->all();
    }

    /**
     * @param  list<string>  $workspaces
     * @return array<string, string> negocio => el sello de su agente
     */
    public static function agents(array $workspaces): array
    {
        $tables = [
            'ai_agent_settings' => ['persona_name', 'avatar', 'tone', 'scope', 'max_steps', 'personality', 'skills', 'handoff_rules', 'review', 'organize', 'routing', 'instructions', 'instruction_sections', 'draft'],
            'ai_agent_procedures' => ['`key`', 'name', '`trigger`', 'steps', 'cautions', 'handoff', 'tools', 'conditions', 'agents', 'status', 'pending_delete', 'reviewed'],
            'ai_agents' => ['`key`', 'name', 'role', 'avatar', 'description', 'persona_name', 'personality', 'scope', 'instruction_sections', 'skills', 'max_steps', 'transfer', 'status', 'pending_delete'],
            'knowledge_sources' => ['kind', 'title', 'question', 'body', 'from_chat'],
        ];
        $out = [];
        foreach ($tables as $table => $columns) {
            $rows = DB::table($table)->whereIn('workspace_id', $workspaces)->when($table === 'knowledge_sources', fn (Builder $q) => $q->whereIn('kind', ['faq', 'text']))
                ->selectRaw('workspace_id, COUNT(*) as n, SUM(CRC32(CONCAT_WS(CHAR(31), '.implode(', ', array_map(fn (string $c): string => "COALESCE({$c}, '')", $columns)).'))) as s')
                ->groupBy('workspace_id')->get();
            foreach ($rows as $row) {
                $out[(string) $row->workspace_id] = ($out[(string) $row->workspace_id] ?? '').$table.':'.$row->n.':'.$row->s.';';
            }
        }

        return $out;
    }
}
