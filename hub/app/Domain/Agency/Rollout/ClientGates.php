<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Por qué una pieza no se puede llevar a un cliente (0.94.0, docs/diseno/para-la-agencia.md §2): su plan no la incluye, no tiene conectado con qué
 * saldría o la campaña ya tiene fecha. Todo leído de una vez para la lista entera.
 *
 * Lo del plan vale siempre; lo de conectar algo, solo para quien no la tiene: a quien ya la tiene se le pone al día aunque hoy tenga el canal
 * caído.
 */
final class ClientGates
{
    private const MODULES = ['widget' => 'onsite', 'agent' => 'ai_agent'];

    /** @var array<string, array<string, true>> negocio => canales conectados */
    private array $channels = [];

    /** @var array<string, true> */
    private array $sites = [];

    /** @var array<string, array<string, bool>> negocio => módulo => lo que decidió la plataforma para él */
    private array $overrides = [];

    /** @var array<string, true> las campañas que ya tienen fecha o ya salieron */
    private array $sent = [];

    public function __construct(private readonly PlanResolver $plans) {}

    /**
     * @template K of array-key
     *
     * @param  Collection<K, Workspace>  $workspaces
     * @param  list<string>  $campaigns  los ULID de las campañas de esos clientes
     */
    public function load(Collection $workspaces, array $campaigns = []): self
    {
        $ids = array_values($workspaces->map(fn (Workspace $w): string => (string) $w->id)->all());
        $this->channels = $this->sites = $this->overrides = $this->sent = [];
        foreach (DB::table('channel_accounts')->whereIn('workspace_id', $ids)->whereNull('removed_at')->whereIn('status', ChannelAccount::CONNECTED)->distinct()->get(['workspace_id', 'channel']) as $row) {
            $this->channels[(string) $row->workspace_id][(string) $row->channel] = true;
        }
        foreach (DB::table('sites')->whereIn('workspace_id', $ids)->whereNull('removed_at')->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->distinct()->pluck('workspace_id') as $id) {
            $this->sites[(string) $id] = true;
        }
        foreach (DB::table('workspace_feature_overrides')->whereIn('workspace_id', $ids)->whereIn('feature', array_values(self::MODULES))->get(['workspace_id', 'feature', 'enabled']) as $row) {
            $this->overrides[(string) $row->workspace_id][(string) $row->feature] = (bool) $row->enabled;
        }
        foreach ($campaigns === [] ? [] : DB::table('campaigns')->whereIn('workspace_id', $ids)->whereIn('id', $campaigns)->where('status', '!=', Campaign::DRAFT)->pluck('id') as $id) {
            $this->sent[(string) $id] = true;
        }

        return $this;
    }

    /**
     * El motivo, en palabras; null si se puede.
     *
     * @param  array<string, mixed>  $bundle  la pieza que se lleva
     * @param  bool  $has  ¿ya la tiene?
     */
    public function why(Workspace $workspace, array $bundle, bool $has, ?string $campaign = null): ?string
    {
        $id = (string) $workspace->id;
        $kind = (string) ($bundle['kind'] ?? '');
        $module = self::MODULES[$kind] ?? null;
        $say = fn (string $key): string => (string) __('agency_rollout.blocked.'.$key);
        if ($module !== null && ! ($this->overrides[$id][$module] ?? $this->included($workspace, $module))) {
            return $say('plan_'.$module);
        }
        if ($campaign !== null && isset($this->sent[$campaign])) {
            return $say('campaign_sent');
        }
        if ($has) {
            return null;
        }
        if ($kind === 'widget' && ! isset($this->sites[$id])) {
            return $say('no_site');
        }
        foreach (self::needs($bundle) as $options) {
            if (array_filter($options, fn (string $channel): bool => isset($this->channels[$id][$channel])) === []) {
                return trans()->has($key = 'agency_rollout.blocked.no_'.$options[0]) ? (string) __($key) : $say('no_channel');
            }
        }

        return null;
    }

    private function included(Workspace $workspace, string $module): bool
    {
        $plan = $this->plans->planFor($workspace);

        return $plan === null || in_array($module, (array) $plan->modules, true);
    }

    /**
     * Con qué sale: por cada paso, los canales entre los que puede escoger.
     *
     * @param  array<string, mixed>  $bundle
     * @return list<list<string>>
     */
    private static function needs(array $bundle): array
    {
        $item = (array) ($bundle['item'] ?? []);
        if (in_array($bundle['kind'] ?? null, ['template', 'campaign'], true)) {
            return is_string($item['channel'] ?? null) ? [[$item['channel']]] : [];
        }
        if (($bundle['kind'] ?? null) !== 'flow') {
            return [];
        }
        $out = [];
        foreach ((array) ($item['graph']['nodes'] ?? []) as $node) {
            if (is_array($node) && ($options = FlowChannels::options((string) ($node['type'] ?? ''), (array) ($node['config'] ?? []))) !== []) {
                $out[] = $options;
            }
        }

        return $out;
    }
}
