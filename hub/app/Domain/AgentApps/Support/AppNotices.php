<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Los avisos de las apps conectadas (0.90.0, docs/avisos.md), a dueños y administradores («Mis avisos» → Conexiones). Uno por la app, no uno por
 * cada cosa que hace. Todos abren esa app en Agente → Acciones.
 */
final class AppNotices
{
    /** No contesta (`down`) o ya no nos deja entrar (`login`). */
    public static function stopped(AgentApp $app): void
    {
        $login = $app->status === 'login';
        self::send($app, 'agent.app_'.$app->status, $login ? __('Tu agente ya no puede entrar a :app', ['app' => $app->name]) : __(':app no está contestando', ['app' => $app->name]),
            AppProblems::text((string) $app->problem, $app->name, $app->auth, alone: true).' '.($login ? __('Mientras tanto, tu agente no la usa.') : __('Tu agente dejó de usarla y la vuelve a intentar solo.')));
    }

    public static function back(AgentApp $app, ?string $exceptUserId = null): void
    {
        self::send($app, 'agent.app_back', __(':app volvió a funcionar', ['app' => $app->name]), __('Tu agente ya la usa otra vez.'), $exceptUserId);
    }

    /** @param  Collection<int, AgentAction>  $actions  las que se pausaron porque cambiaron */
    public static function changed(AgentApp $app, Collection $actions): void
    {
        $first = $actions->first();
        if ($first === null) {
            return;
        }
        $one = $actions->count() === 1;
        $names = '«'.$actions->take(3)->pluck('name')->implode('», «').'»';
        $row = ((array) ($first->request['change'] ?? []))['rows'][0] ?? null;
        self::send($app, 'agent.app_changed',
            $one ? __('«:name» cambió en :app: revísala para volver a usarla', ['name' => $first->name, 'app' => $app->name])
                : __(':count cosas que tu agente hacía en :app cambiaron: revísalas para volver a usarlas', ['count' => $actions->count(), 'app' => $app->name]),
            ($one ? (is_array($row) ? $row['title'].(($row['after'] ?? null) !== null ? ': '.rtrim(mb_substr((string) $row['after'], 0, 160), ' .') : '').'. ' : '') : $names.($actions->count() > 3 ? '…' : '').'. ')
                .($one ? __('Mientras tanto, tu agente no la usa.') : __('Mientras tanto, tu agente no las usa.')));
    }

    /** @param  Collection<int, AgentAction>  $actions  las que habían cambiado y la app dejó otra vez como estaban */
    public static function restored(AgentApp $app, Collection $actions): void
    {
        if ($actions->isNotEmpty()) {
            self::send($app, 'agent.app_back', __(':app dejó como estaba lo que había cambiado', ['app' => $app->name]),
                '«'.$actions->take(3)->pluck('name')->implode('», «').'»'.($actions->count() > 3 ? '…' : '').'. '.__('Tu agente ya lo usa otra vez.'));
        }
    }

    private static function send(AgentApp $app, string $kind, string $title, string $body, ?string $exceptUserId = null): void
    {
        $workspace = Workspace::query()->find($app->workspace_id);
        if ($workspace !== null) {
            DeliverTeamNotice::for($workspace, new TeamNotice(kind: $kind, group: 'connections', title: $title, body: trim($body), path: 'bandeja/agente?seccion=atiende&parte=acciones&app='.$app->publicId(),
                dedupe: $kind.':'.$app->id.':'.now()->format('U.u'), subjectType: 'agent_app', subjectId: $app->id, excludeUserId: $exceptUserId));
        }
    }
}
