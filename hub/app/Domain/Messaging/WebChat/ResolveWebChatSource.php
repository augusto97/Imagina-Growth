<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Analytics\Ch;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * De dónde llegó el visitante del chat de la web (docs/diseno/chat-web.md §3.6, `visitor.source`): el canal del último
 * evento de su navegador en las últimas 24 h (`ChannelClassifier`), con el nombre de la agrupación de canales. Una vez
 * por conversación, fuera de la petición del navegador; si no hay eventos, se recuerda que no hubo.
 */
final class ResolveWebChatSource implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $workspaceId, public readonly string $conversationId, public readonly string $anonymousId)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        if (WebChatPresence::sourceKnown($this->workspaceId, $this->conversationId)) {
            return;
        }
        $workspace = Workspace::query()->find($this->workspaceId);
        if ($workspace === null) {
            return;
        }
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                'SELECT channel FROM events WHERE workspace_id = {workspace_id:UInt32} AND anonymous_id = {aid:String}
                   AND channel != \'\' AND occurred_at > now() - INTERVAL 1 DAY ORDER BY occurred_at DESC LIMIT 1',
                ['aid' => $this->anonymousId],
            );
        } catch (Throwable) {
            return; // sin ClickHouse no se sabe; se intenta con el siguiente mensaje
        }
        $key = (string) ($rows[0]['channel'] ?? '');
        $label = $key !== '' && is_string($text = __('insight.channel.'.$key)) && $text !== 'insight.channel.'.$key ? Str::ucfirst($text) : '';
        WebChatPresence::rememberSource($this->workspaceId, $this->conversationId, $label);
    }
}
