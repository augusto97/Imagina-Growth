<?php

declare(strict_types=1);

namespace App\Domain\Backups\Restore;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Privacy\Actions\CreateDataRequest;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Sites\Jobs\SendSiteOrder;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * La base volvió a como estaba en la copia y todavía no se ha encendido nada (0.97.0, docs/despliegue.md §6.2). Aquí se
 * arregla lo que no puede quedar así:
 *
 * - Los trabajos en cola eran de la base de hoy: se van. Lo que haga falta se vuelve a encolar solo.
 * - Nada que ya salió vuelve a salir. En el mismo servidor, encima de la copia queda lo que ya se envió (`KeptTables`) y aquí
 *   se quita lo que se quedó sin dueño. En un servidor nuevo eso se perdió: se detiene lo que ya tenía que haber salido.
 * - Una campaña que iba a salir o se estaba enviando la decide una persona.
 * - A quien se le borraron sus datos después de la copia vuelve con ella: queda la solicitud para borrarlo otra vez. No se
 *   borra solo, porque recuperar a alguien borrado por error puede ser justo la razón de restaurar.
 * - Las tiendas mandan otra vez sus pedidos desde ese día.
 */
final class SettleRestore
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly CreateDataRequest $requests,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @return array{campaigns_draft: int, campaigns_paused: int, stopped: int, erasures: int, stores: int} */
    public function handle(CarbonImmutable $since, bool $kept, string $stamp = ''): array
    {
        $this->emptyQueues();
        if ($kept) {
            $this->prune($since);
        }
        $this->dropHalfSent();
        [$draft, $paused] = $this->holdCampaigns();
        $done = [
            'campaigns_draft' => $draft,
            'campaigns_paused' => $paused,
            'stopped' => $kept ? 0 : $this->stopOverdue(),
            'erasures' => $kept ? $this->askAgainToErase($since) : 0,
            'stores' => $this->askStores($since),
        ];
        $this->audit->handle('platform.backup_restored', null, ['stamp' => $stamp, ...$done]);

        return $done;
    }

    /** Las colas, los índices que se arman con la base y la caché. Lo que llegó de las tiendas y no se ha leído se queda. */
    private function emptyQueues(): void
    {
        foreach (array_unique([(string) config('queue.connections.redis.connection', 'default'), 'default']) as $name) {
            $redis = Redis::connection($name);
            $prefix = (string) config('database.redis.options.prefix', '');
            foreach (['queues:*', 'ws:*:triggers:*'] as $pattern) {
                foreach (array_chunk($redis->command('keys', [$pattern]), 500) as $keys) {
                    $redis->command('del', [array_map(fn (string $key): string => str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key, $keys)]);
                }
            }
        }
        Cache::flush();
    }

    /** Lo que se puso encima de la copia y es de algo que la copia no tiene (un negocio, una persona o una campaña de después). */
    private function prune(CarbonImmutable $since): void
    {
        $tables = KeptTables::since($since->format('Y-m-d H:i:s'));
        $without = function (string $table, string $column, string $parent) use ($tables): void {
            $this->kept($table, $tables[$table])->whereNotNull($column)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from($parent)->whereColumn("{$parent}.id", "{$table}.{$column}"))->delete();
        };
        foreach (array_keys($tables) as $table) {
            $without($table, 'workspace_id', 'workspaces');
        }
        foreach (['conversations', 'messages', 'campaign_recipients', 'flow_runs', 'product_watches', 'review_requests', 'survey_requests', 'contact_consents', 'consent_events'] as $table) {
            $without($table, 'contact_id', 'contacts');
        }
        $without('site_addresses', 'site_id', 'sites');
        $without('campaign_recipients', 'campaign_id', 'campaigns');
        $without('inbox_scheduled_messages', 'conversation_id', 'conversations');
        foreach (['flow_runs', 'flow_watches', 'flow_watch_hits'] as $table) {
            $without($table, 'flow_id', 'flows');
        }
        $without('flow_run_steps', 'run_id', 'flow_runs');

        // Un mensaje que esperaba y es de una campaña o una automatización de después de la copia: ya no hay quién lo mande.
        foreach (['campaign_id' => 'campaigns', 'flow_id' => 'flows'] as $column => $parent) {
            DB::table('messages')->whereIn('status', ['queued', 'deferred'])->whereNotNull($column)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from($parent)->whereColumn("{$parent}.id", "messages.{$column}"))->delete();
        }
        $this->kept('messages', $tables['messages'])->whereNotNull('conversation_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('conversations')->whereColumn('conversations.id', 'messages.conversation_id'))->update(['conversation_id' => null]);
        $this->kept('conversations', $tables['conversations'])->whereNotNull('assignee_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('users')->whereColumn('users.id', 'conversations.assignee_id'))->update(['assignee_id' => null]);
    }

    /** Las filas de hoy que se pusieron encima de la copia. */
    private function kept(string $table, string $condition): Builder
    {
        // @phpstan-ignore argument.type (la condición la escribe `KeptTables`; lo único que cambia es la hora de la copia, ya con formato)
        return DB::table($table)->whereRaw('('.$condition.')');
    }

    /** Lo que estaba saliendo en ese segundo: los mensajes que esperan por si se deshacen y los envíos a varios chats. */
    private function dropHalfSent(): void
    {
        DB::table('inbox_held_sends')->whereIn('status', ['held', 'releasing'])->update(['status' => 'undone', 'items' => null, 'locked_until' => null]);
        DB::table('inbox_bulk_sends')->where('status', 'running')->update(['status' => 'stopped', 'next_at' => null, 'finished_at' => now()]);
    }

    /** @return array{0: int, 1: int} las que volvieron a borrador y las que quedaron en pausa */
    private function holdCampaigns(): array
    {
        $count = [0, 0];
        $rows = DB::table('campaigns')->where(fn ($q) => $q->whereIn('status', [Campaign::PREPARING, Campaign::SENDING])
            ->orWhere(fn ($q) => $q->where('status', Campaign::SCHEDULED)->where(fn ($q) => $q->whereNull('send_at')->orWhere('send_at', '<=', now()))))->get(['id', 'workspace_id']);
        foreach ($rows as $row) {
            $this->in((string) $row->workspace_id, function (Workspace $workspace) use ($row, &$count): void {
                $campaign = Campaign::query()->find((string) $row->id);
                if ($campaign === null) {
                    return;
                }
                $sending = $campaign->status === Campaign::SENDING;
                $moved = $sending ? $campaign->moveTo(Campaign::PAUSED, [Campaign::SENDING])
                    : $campaign->moveTo(Campaign::DRAFT, [Campaign::SCHEDULED, Campaign::PREPARING], ['compliance_check' => null]);
                if (! $moved) {
                    return;
                }
                $count[$sending ? 1 : 0]++;
                $this->audit->handle('campaign.held_by_restore', $campaign, [], $workspace->id);
                DeliverTeamNotice::for($workspace, new TeamNotice(
                    kind: 'campaign.held_by_restore', group: 'connections',
                    title: $sending ? __('«:name» quedó en pausa', ['name' => $campaign->name]) : __('«:name» volvió a borrador', ['name' => $campaign->name]),
                    body: __('La plataforma volvió a una copia de seguridad y no sabemos si esta campaña ya había salido. Revísala antes de seguir: a quien ya la recibió podría llegarle otra vez.'),
                    path: 'campanas/'.$campaign->publicId(), dedupe: 'campaign.held_by_restore:'.$campaign->id.':'.now()->format('YmdHi'),
                    subjectType: 'campaign', subjectId: $campaign->id, userIds: array_values(array_filter([(string) $campaign->created_by])),
                ));
            });
        }

        return $count;
    }

    /** En un servidor nuevo no se sabe qué salió después de la copia: lo que ya tenía que haber salido no sale otra vez. */
    private function stopOverdue(): int
    {
        $now = now();

        return DB::table('messages')->where('direction', 'out')->whereIn('status', ['queued', 'deferred', 'sending'])
            ->where(fn ($q) => $q->whereNull('deferred_until')->orWhere('deferred_until', '<=', $now))
            ->update(['status' => 'skipped', 'policy_reason' => PolicyDecision::TOO_LATE, 'failed_reason' => PolicyDecision::label(PolicyDecision::TOO_LATE), 'deferred_until' => null, 'updated_at' => $now])
            + DB::table('flow_runs')->whereIn('status', FlowRun::LIVE)->where('next_run_at', '<=', $now)
                ->update(['status' => FlowRun::EXITED, 'exit_reason' => 'restored', 'ended_at' => $now, 'next_run_at' => null, 'waiting_for' => null, 'updated_at' => $now])
            + DB::table('inbox_scheduled_messages')->whereIn('status', ['scheduled', 'sending'])->where('send_at', '<=', $now)
                ->update(['status' => 'cancelled', 'reason' => 'restored', 'cancelled_at' => $now, 'locked_until' => null, 'updated_at' => $now])
            + DB::table('review_requests')->where('status', 'scheduled')->where('scheduled_for', '<=', $now)
                ->update(['status' => 'expired', 'skip_reason' => 'not_sent_in_time', 'updated_at' => $now])
            + DB::table('survey_requests')->where('status', 'scheduled')->where('scheduled_for', '<=', $now)
                ->update(['status' => 'expired', 'skip_reason' => 'not_sent_in_time', 'updated_at' => $now]);
    }

    /** Las personas a quienes se les borraron los datos después de la copia, que la auditoría de hoy recuerda. */
    private function askAgainToErase(CarbonImmutable $since): int
    {
        $count = 0;
        foreach (DB::table('audit_logs')->where('action', 'contact.deleted')->where('created_at', '>=', $since)->whereNotNull('workspace_id')->orderBy('id')->get(['workspace_id', 'changes']) as $log) {
            $contact = (string) (json_decode((string) $log->changes, true)['contact'] ?? '');
            if (preg_match('/^ct_([0-9A-Z]{26})$/Di', $contact, $m) !== 1) {
                continue;
            }
            $id = $m[1];
            $back = DB::table('contacts')->where('workspace_id', $log->workspace_id)->where('id', $id)->exists()
                && ! DB::table('data_requests')->where('contact_id', $id)->where('kind', 'delete')->where('status', '!=', DataRequest::COMPLETED)->exists();
            if ($back) {
                $this->in((string) $log->workspace_id, function (Workspace $workspace) use ($id, &$count): void {
                    $this->requests->handle($workspace, $id, 'delete', null, 'restored');
                    $count++;
                });
            }
        }

        return $count;
    }

    /** Desde el día anterior a la copia: lo que ya está no se repite, porque cada pedido es el mismo. */
    private function askStores(CarbonImmutable $since): int
    {
        $sites = Site::query()->withoutGlobalScopes()->whereCan(SiteCapabilities::ORDERS)->whereCan(SiteCapabilities::COMMANDS)->get()->filter(fn (Site $site) => $site->isActive());
        foreach ($sites as $site) {
            SendSiteOrder::dispatch($site->workspace_id, $site->id, 'backfill.start', ['from' => $since->subDay()->format('Y-m-d')]);
        }

        return $sites->count();
    }

    private function in(string $workspaceId, callable $do): void
    {
        $workspace = Workspace::query()->find($workspaceId);
        if ($workspace !== null) {
            $this->current->run($workspace, fn () => $do($workspace));
        }
    }
}
