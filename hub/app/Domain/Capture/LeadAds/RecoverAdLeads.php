<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae los leads de Meta que nunca llegaron (0.80.0): el aviso se perdió, la página estaba en error o todavía no estaba
 * conectada. Con un formulario («Traer los que faltan»), hasta 90 días atrás, que es lo que Meta los guarda; sin él, la
 * revisión diaria de toda la página (`igr:lead-ads:recover`), que además la vuelve a suscribir a los avisos.
 *
 * Los que ya están no se tocan (`ReceiveAdLead`), y los que habían fallado se vuelven a leer. Entran con su fecha real y
 * marcados `recovered`: sin bienvenida, sin avisos al vendedor y sin IA (`ImportAdLead`). Los de los últimos minutos se
 * dejan: su aviso puede venir en camino y esos sí llevan la bienvenida.
 */
final class RecoverAdLeads implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const DAYS = 90;

    /** Lo que mira como mínimo la primera revisión diaria de una página. */
    public const FIRST_DAYS = 7;

    public const GRACE_MINUTES = 15;

    /** Por vuelta: lo demás, en la siguiente. */
    public const MAX_NEW = 1000;

    /** Leads que se leen por segundo, para no llenar la cola de todos ni el límite de Meta. */
    private const PER_SECOND = 4;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $sourceId, public ?string $formId = null)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->sourceId.':'.($this->formId ?? 'all');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(MetaLeadAds $meta, ReceiveAdLead $receive, LeadSourceHealth $health): void
    {
        $source = LeadAdSource::query()->where('platform', LeadAdSource::META)->find($this->sourceId);
        if ($source === null || $source->status === 'disabled') {
            return;
        }
        $this->formId !== null ? $this->form($source, $this->formId, $meta, $receive) : $this->page($source, $meta, $receive, $health);
    }

    public function failed(?Throwable $e): void
    {
        if ($this->formId !== null) {
            self::remember($this->workspaceIdValue, $this->sourceId, $this->formId, ['status' => 'error', 'found' => 0, 'more' => false,
                'message' => __('No se pudo revisar el formulario. Vuelve a intentarlo en unos minutos.')]);
        }
    }

    /** «Traer los que faltan» de un formulario. */
    private function form(LeadAdSource $source, string $formId, MetaLeadAds $meta, ReceiveAdLead $receive): void
    {
        $to = CarbonImmutable::now()->subMinutes(self::GRACE_MINUTES);
        try {
            $found = $meta->leadsBetween($source, $formId, $to->subDays(self::DAYS), $to);
        } catch (ConnectionError $e) {
            self::remember($source->workspace_id, $source->id, $formId, ['status' => 'error', 'found' => 0, 'more' => false, 'message' => $e->getMessage()]);

            return;
        }
        [$new, $all] = $this->take($source, $formId, $found['leads'], $receive);
        self::remember($source->workspace_id, $source->id, $formId, ['status' => 'done', 'found' => $new, 'more' => ! $all || ! $found['complete'], 'message' => null]);
    }

    /** La revisión diaria: todos los formularios de la página desde la última vez. */
    private function page(LeadAdSource $source, MetaLeadAds $meta, ReceiveAdLead $receive, LeadSourceHealth $health): void
    {
        $to = CarbonImmutable::now()->subMinutes(self::GRACE_MINUTES);
        $from = CarbonImmutable::instance($source->checked_at ?? $source->last_lead_at ?? $source->created_at ?? $to);
        $from = $source->checked_at !== null ? $from->subDay() // un día de más: Meta tarda en listar algunos
            : $from->min($to->subDays(self::FIRST_DAYS))->max($source->created_at ?? $from); // desde el último que llegó, y al menos una semana
        $from = $from->max($to->subDays(self::DAYS));
        $new = 0;
        $complete = true;
        try {
            foreach ($meta->formIds($source) as $formId) {
                try {
                    $found = $meta->leadsBetween($source, $formId, $from, $to);
                } catch (ConnectionError $e) {
                    if ($e->reason === 'not_found') {
                        continue; // un formulario borrado no dice nada de los demás
                    }
                    throw $e;
                }
                [$taken, $all] = $this->take($source, $formId, $found['leads'], $receive, $new);
                $new += $taken;
                $complete = $complete && $all && $found['complete'];
            }
        } catch (ConnectionError $e) {
            Log::warning('igr.capture.lead_recovery_failed', ['workspace' => $source->workspace_id, 'source' => $source->id, 'permanent' => $e->permanent, 'reason' => $e->reason]);
            if ($e->permanent) {
                $health->broken($source, $e->getMessage());
            }
            $complete = false;
        }
        if ($complete) {
            $source->forceFill(['checked_at' => $to])->save();
            // Se dejó leer: con los avisos suscritos otra vez, la página vuelve a estar bien.
            if (is_string($source->secret) && $source->secret !== '' && $meta->subscribe((string) $source->external_id, $source->secret) === null) {
                $health->working($source);
            }
        }
        if ($new > 0) {
            $this->tellTeam($source, $new);
        }
    }

    /**
     * Registra los que faltan y vuelve a leer los que habían fallado.
     *
     * @param  list<array{id: string, at: CarbonImmutable, ad_id: string|null, adset_id: string|null, campaign_id: string|null}>  $leads
     * @param  int  $before  los que ya tomó esta vuelta
     * @return array{0: int, 1: bool} cuántos y si se tomaron todos
     */
    private function take(LeadAdSource $source, string $formId, array $leads, ReceiveAdLead $receive, int $before = 0): array
    {
        $new = 0;
        foreach (array_chunk($leads, 100) as $chunk) {
            $known = LeadAdLead::query()->where('platform', $source->platform)->whereIn('external_id', array_column($chunk, 'id'))->get()->keyBy('external_id');
            foreach ($chunk as $lead) {
                $row = $known->get($lead['id']);
                $stuck = $row !== null && ($row->status === 'failed' || ($row->status === 'received' && $row->updated_at?->lt(now()->subDay())));
                if ($row !== null && ! $stuck) {
                    continue;
                }
                if ($before + $new >= self::MAX_NEW) {
                    return [$new, false];
                }
                $wait = intdiv($before + $new, self::PER_SECOND);
                if ($row !== null) {
                    $row->forceFill(['status' => 'received', 'error' => null, 'recovered' => true])->save();
                    ProcessAdLead::dispatch($source->workspace_id, $row->id)->delay($wait);
                } elseif ($receive->handle($source, $lead['id'], ['form_id' => $formId] + $lead, at: $lead['at'], recoverAfter: $wait) === null) {
                    continue; // su aviso llegó mientras tanto
                }
                $new++;
            }
        }

        return [$new, true];
    }

    /** Un solo aviso con cuántos entraron: de los recuperados no sale uno por cada uno. */
    private function tellTeam(LeadAdSource $source, int $count): void
    {
        $workspace = Workspace::query()->find($source->workspace_id);
        if ($workspace === null) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'lead.recovered',
            group: 'leads',
            title: trans_choice('{1} Recuperamos un lead de tus anuncios|[2,*] Recuperamos :count leads de tus anuncios', $count, ['count' => $count]),
            body: __('Meta no los entregó cuando llegaron. Entran con su fecha real y marcados «Recuperado», y nadie les ha escrito todavía.'),
            path: 'leads-de-anuncios',
            dedupe: 'lead-recovered:'.$source->id.':'.now()->toDateString(),
        ));
    }

    /**
     * Cómo va o cómo terminó «Traer los que faltan» de un formulario (un día en la caché), o null.
     *
     * @return array{status: 'running'|'done'|'error', found: int, more: bool, message: string|null, at: string}|null
     */
    public static function state(LeadAdSource $source, string $formId): ?array
    {
        /** @var array{status: 'running'|'done'|'error', found: int, more: bool, message: string|null, at: string}|null $state */
        $state = Cache::get(self::key($source->workspace_id, $source->id, $formId));

        return $state;
    }

    public static function start(LeadAdSource $source, string $formId): void
    {
        self::remember($source->workspace_id, $source->id, $formId, ['status' => 'running', 'found' => 0, 'more' => false, 'message' => null], 10);
        self::dispatch($source->workspace_id, $source->id, $formId);
    }

    /** @param array{status: string, found: int, more: bool, message: string|null} $state */
    private static function remember(string $workspaceId, string $sourceId, string $formId, array $state, int $minutes = 1440): void
    {
        Cache::put(self::key($workspaceId, $sourceId, $formId), $state + ['at' => now()->toIso8601String()], now()->addMinutes($minutes));
    }

    private static function key(string $workspaceId, string $sourceId, string $formId): string
    {
        return RedisKey::for($workspaceId, 'lead-recover:'.$sourceId.':'.$formId);
    }
}
