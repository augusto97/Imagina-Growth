<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Blocks;

use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Strategies\Support\Previews;
use App\Domain\Strategies\Support\Requirement;
use App\Domain\Strategies\Support\Requirements;
use App\Domain\Strategies\Support\StrategyContext;
use Illuminate\Support\Facades\DB;

/**
 * El chat con el agente en la web (0.21.0, docs/diseno/chat-web.md §3.5): el widget `web_chat` creado desde su
 * plantilla y prendido (como un `WidgetBlock`), más lo propio del chat. Recomendado con el agente prendido (sin él,
 * responde el equipo desde la bandeja). Un sitio con el plugin anterior a la 0.1.6 no muestra el chat: es su problema
 * (`plugin_outdated`) y su paso pendiente en En el sitio.
 */
final class WebChatBlock implements StrategyBlock
{
    public const KINDS = ['web_chat'];

    private readonly WidgetBlock $widget;

    public function __construct()
    {
        $this->widget = new WidgetBlock(self::KINDS);
    }

    public function kind(): string
    {
        return 'web_chat';
    }

    public function requirements(StrategyContext $ctx, array $options = []): array
    {
        return [new Requirement('agent_on', Requirements::agentOn($ctx), false, 'bandeja/agente')];
    }

    public function state(StrategyContext $ctx): BlockState
    {
        $state = $this->widget->state($ctx);
        if ($state->status !== BlockState::ON || ! self::pluginOutdated($ctx)) {
            return $state;
        }

        return BlockState::on($state->to, [...$state->problems, 'plugin_outdated'], $state->refs);
    }

    public function activate(StrategyContext $ctx, array $options, ?string $userId): array
    {
        return $this->widget->activate($ctx, $options, $userId);
    }

    public function pause(StrategyContext $ctx, ?string $userId): array
    {
        return $this->widget->pause($ctx, $userId);
    }

    public function preview(StrategyContext $ctx): array
    {
        $content = WidgetSchema::defaults('web_chat')['content'];

        return Previews::widget('web_chat', ['title' => $content['title'] ?? '', 'body' => $content['greeting'] ?? '', 'cta' => $content['placeholder'] ?? '']);
    }

    /** ¿Algún sitio donde se muestra el chat prendido tiene un plugin anterior a la 0.1.6? */
    private static function pluginOutdated(StrategyContext $ctx): bool
    {
        $active = $ctx->widgets()->whereIn('kind', self::KINDS)->firstWhere('status', 'active');
        if ($active === null) {
            return false;
        }
        $versions = DB::table('sites')->where('workspace_id', $ctx->id())->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])
            ->when($active->site_id !== null, fn ($q) => $q->where('id', $active->site_id))->pluck('plugin_version');
        foreach ($versions as $version) {
            if (PluginRelease::older(is_string($version) ? $version : null, PluginRelease::WEB_CHAT_MIN)) {
                return true;
            }
        }

        return false;
    }
}
