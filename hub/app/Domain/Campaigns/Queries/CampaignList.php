<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Domain\Campaigns\Models\Campaign;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Qué campañas van en la lista (0.84.0, modulos.md M10): por páginas, con los filtros de la pantalla (grupo de estado, canal
 * y búsqueda por nombre, mensaje o grupo de clientes, sin tildes) y cuántas hay en cada grupo. Las cifras las calcula
 * `CampaignListResults`, solo para las de la página: con todas a la vez, la lista tardaba más cada mes.
 *
 * Las archivadas (M29) salen solo en su grupo; en la lista `basic` del calendario siguen en su día.
 */
final class CampaignList
{
    public const PER_PAGE = 20;

    public const MAX_PER_PAGE = 50;

    /** Sin cifras (`basic`): el calendario comercial las pone todas en su día. */
    public const MAX_BASIC = 500;

    /** Lo que está saliendo o por salir, los borradores, las enviadas y las canceladas (`STATUS_GROUPS` en el panel). */
    public const GROUPS = [
        'active' => [Campaign::PREPARING, Campaign::SENDING, Campaign::AWAITING_META, Campaign::SCHEDULED, Campaign::PAUSED],
        'draft' => [Campaign::DRAFT],
        'sent' => [Campaign::SENT],
        'cancelled' => [Campaign::CANCELLED],
    ];

    /** El grupo de las archivadas: de cualquier estado. */
    public const ARCHIVED = 'archived';

    /**
     * @param  array{status?: string|null, group?: string|null, channel?: string|null, q?: string|null, page?: int|string|null, per_page?: int|string|null, basic?: bool|int|string|null}  $filters
     * @return LengthAwarePaginator<int, Campaign>
     */
    public function page(array $filters): LengthAwarePaginator
    {
        $status = (string) ($filters['status'] ?? '');
        $group = self::GROUPS[(string) ($filters['group'] ?? '')] ?? null;
        $channel = self::channel($filters['channel'] ?? null);
        $q = trim((string) ($filters['q'] ?? ''));
        $archived = ($filters['group'] ?? null) === self::ARCHIVED;

        return Campaign::query()
            ->when($archived, fn (Builder $w) => $w->whereNotNull('archived_at'))
            ->when(! $archived && ! filter_var($filters['basic'] ?? false, FILTER_VALIDATE_BOOLEAN), fn (Builder $w) => $w->whereNull('archived_at'))
            ->when($status !== '', fn (Builder $w) => $w->where('status', $status))
            ->when($group !== null, fn (Builder $w) => $w->whereIn('status', $group))
            ->when($channel !== null, fn (Builder $w) => $w->where('channel', $channel))
            ->when($q !== '', fn (Builder $w) => self::search($w, $q))
            // Primero lo que está pasando; después, lo último que se tocó.
            ->orderByRaw("FIELD(status, 'preparing', 'sending', 'awaiting_meta', 'scheduled', 'paused', 'draft', 'sent', 'cancelled')")
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::PER_PAGE), ['*'], 'page', (int) ($filters['page'] ?? 1));
    }

    /**
     * Cuántas hay en cada grupo (con el canal elegido) y qué canales aparecen, en el orden de siempre.
     *
     * @return array{counts: array{all: int, active: int, draft: int, sent: int, cancelled: int, archived: int}, channels: list<string>}
     */
    public function summary(?string $channel = null): array
    {
        $rows = Campaign::query()->toBase()->groupBy('status', 'channel')
            ->selectRaw('status, channel, SUM(archived_at IS NULL) AS n, SUM(archived_at IS NOT NULL) AS archived')->get();
        $only = self::channel($channel);
        $counts = ['all' => 0, 'active' => 0, 'draft' => 0, 'sent' => 0, 'cancelled' => 0, 'archived' => 0];
        foreach ($rows as $row) {
            if ($only !== null && $row->channel !== $only) {
                continue;
            }
            $counts['all'] += (int) $row->n;
            $counts['archived'] += (int) $row->archived;
            foreach (self::GROUPS as $group => $statuses) {
                if (in_array($row->status, $statuses, true)) {
                    $counts[$group] += (int) $row->n;
                }
            }
        }
        $present = $rows->pluck('channel')->unique()->all();

        return ['counts' => $counts, 'channels' => array_values(array_intersect(['whatsapp', 'email', 'sms'], $present))];
    }

    private static function channel(?string $channel): ?string
    {
        return $channel === null || $channel === '' || $channel === 'all' ? null : $channel;
    }

    /**
     * Por el nombre, el mensaje (nombre o asunto, de cualquiera de sus versiones) o el grupo al que va.
     *
     * @param  Builder<Campaign>  $query
     */
    private static function search(Builder $query, string $q): void
    {
        $like = '%'.addcslashes($q, '%_\\').'%';
        $query->where(fn (Builder $w) => $w->where('campaigns.name', 'like', $like)
            ->orWhereExists(fn ($t) => $t->selectRaw('1')->from('templates as t')->whereColumn('t.workspace_id', 'campaigns.workspace_id')
                ->where(fn ($n) => $n->where('t.name', 'like', $like)->orWhere('t.subject', 'like', $like))
                ->whereRaw('(t.id = campaigns.template_id OR LOCATE(t.id, campaigns.variants) > 0)'))
            ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('segments as s')->whereColumn('s.workspace_id', 'campaigns.workspace_id')
                ->where('s.name', 'like', $like)
                ->whereRaw("LOCATE(s.id, JSON_EXTRACT(campaigns.audience, '$.segments_include')) > 0")));
    }
}
