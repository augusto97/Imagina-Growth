<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\AccountType;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cómo está **de verdad** cada cosa que se le cayó a un cliente (0.87.0), mirando la cosa y no los avisos: varias vuelven sin que nadie
 * lo diga (reconectar una cuenta, que pase la fecha de una restricción). Una consulta por tipo, sin importar cuántas sean.
 */
final class AlertStates
{
    public const DOWN = 'down';

    public const BACK = 'back';

    /** Ya no hay nada que seguir: la quitaron a propósito, el negocio cerró o ya no es de esa agencia. */
    public const GONE = 'gone';

    /**
     * @param  Collection<int, AgencyAlert>  $alerts
     * @return array<string, string> por ID de la caída: DOWN, BACK o GONE
     */
    public static function of(Collection $alerts): array
    {
        $agencies = DB::table('workspaces')->join('accounts', 'accounts.id', '=', 'workspaces.account_id')->whereIn('workspaces.id', $alerts->pluck('workspace_id')->unique()->all())
            ->whereNull('workspaces.closed_at')->where('accounts.type', AccountType::Agency->value)->pluck('workspaces.account_id', 'workspaces.id')->all();
        $things = [];
        foreach ($alerts->groupBy('topic') as $topic => $group) {
            $things[$topic] = self::load((string) $topic, $group->all());
        }
        $again = self::reconnected($things[AgencyAlert::CHANNEL] ?? []);
        $out = [];
        foreach ($alerts as $alert) {
            $thing = $things[$alert->topic][$alert->subject] ?? null;
            $out[$alert->id] = match (true) {
                ($agencies[$alert->workspace_id] ?? null) !== $alert->account_id => self::GONE,
                $thing === null || $thing->getAttribute('workspace_id') !== $alert->workspace_id => self::GONE,
                $thing instanceof ChannelAccount => $alert->topic === AgencyAlert::ASSISTANT ? self::assistant($alert, $thing) : self::channel($thing, isset($again[self::twin($thing)])),
                $thing instanceof OAuthConnection => match (true) {
                    $thing->status === OAuthConnection::REVOKED => self::GONE,
                    default => ConnectionAlerts::stateOf($thing) === ConnectionAlerts::EXPIRED ? self::DOWN : self::BACK,
                },
                $thing instanceof LeadAdSource => ['active' => self::BACK, 'error' => self::DOWN][$thing->status] ?? self::GONE,
                $thing instanceof AiProviderKey => $thing->status === 'active' ? self::BACK : self::DOWN,
                $thing instanceof Site => match (true) {
                    $thing->removed_at !== null || ! in_array($thing->status, [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED], true) => self::GONE,
                    // Dejó de enviar datos o, sin el plugin, ya no tiene el código (0.95.0).
                    default => array_intersect_key($thing->alerts ?? [], [SiteAlerts::SILENT => 1, SiteAlerts::LINE_GONE => 1]) !== [] ? self::DOWN : self::BACK,
                },
                default => self::GONE,
            };
        }

        return $out;
    }

    private static function channel(ChannelAccount $account, bool $again): string
    {
        if ($account->status === 'disconnected' && $again) {
            return self::BACK; // el mismo número o la misma página ya se conectó, en otra cuenta
        }
        if ($account->removed_at !== null) {
            return self::GONE;
        }

        // Al «Comprobar conexión» se quita el motivo y se vuelve a intentar: hasta el primer envío bueno no se sabe si funciona (`ChannelHealth::retry`).
        return $account->status === 'active' && $account->problem === null && $account->alert_state !== ConnectionAlerts::PROBLEM && ! WhatsAppRestriction::active($account)
            ? self::BACK : self::DOWN;
    }

    private static function assistant(AgencyAlert $alert, ChannelAccount $account): string
    {
        $direct = OtherAssistant::date($account, 'direct');

        return match (true) {
            $account->status === 'disconnected' || $account->removed_at !== null => self::GONE,
            $direct !== null && $direct->greaterThanOrEqualTo($alert->opened_at) => self::BACK,
            OtherAssistant::flag($account, 'quiet') || OtherAssistant::date($account, 'since') === null => self::GONE,
            default => self::DOWN,
        };
    }

    /**
     * @param  array<int, AgencyAlert>  $alerts
     * @return array<string, Model> por ID público
     */
    private static function load(string $topic, array $alerts): array
    {
        [$prefix, $query] = match ($topic) {
            AgencyAlert::CHANNEL, AgencyAlert::ASSISTANT => [ChannelAccount::ID_PREFIX, ChannelAccount::withoutWorkspaceScope()],
            AgencyAlert::CONNECTION => [OAuthConnection::ID_PREFIX, OAuthConnection::withoutWorkspaceScope()],
            AgencyAlert::LEADS => [LeadAdSource::ID_PREFIX, LeadAdSource::withoutWorkspaceScope()],
            AgencyAlert::AI => [AiProviderKey::ID_PREFIX, AiProviderKey::withoutWorkspaceScope()],
            AgencyAlert::SITE => [Site::ID_PREFIX, Site::withoutWorkspaceScope()],
            default => [null, null],
        };
        if ($prefix === null || $query === null) {
            return [];
        }
        $ids = array_values(array_filter(array_map(fn (AgencyAlert $a): ?string => PrefixedId::decode($prefix, $a->subject), $alerts)));
        $out = [];
        foreach ($query->whereIn('workspace_id', array_unique(array_map(fn (AgencyAlert $a): string => $a->workspace_id, $alerts)))->whereIn('id', $ids)->get() as $row) {
            $out[$prefix.'_'.$row->getKey()] = $row;
        }

        return $out;
    }

    /**
     * De las cuentas desconectadas, las que ya se conectaron otra vez en una cuenta nueva.
     *
     * @param  array<string, Model>  $accounts
     * @return array<string, true>
     */
    private static function reconnected(array $accounts): array
    {
        $gone = array_filter($accounts, fn (Model $a): bool => $a instanceof ChannelAccount && $a->status === 'disconnected' && $a->external_id !== null);
        if ($gone === []) {
            return [];
        }
        $out = [];
        foreach (ChannelAccount::withoutWorkspaceScope()->whereIn('workspace_id', array_unique(array_map(fn (Model $a) => $a->getAttribute('workspace_id'), $gone)))
            ->whereIn('external_id', array_unique(array_map(fn (Model $a) => $a->getAttribute('external_id'), $gone)))->where('status', 'active')->whereNull('problem')->get() as $row) {
            $out[self::twin($row)] = true;
        }

        return $out;
    }

    private static function twin(ChannelAccount $account): string
    {
        return $account->workspace_id.'|'.$account->provider.'|'.$account->external_id;
    }
}
