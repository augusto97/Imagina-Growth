<?php

declare(strict_types=1);

namespace App\Domain\Flows\Says;

use App\Domain\Flows\Actions\EnterFlow;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Says\Events\SaysRead;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * «Si el cliente dice…» empieza automatizaciones (0.93.0): cuando una persona dijo una idea, entra a las encendidas que empiezan con ella. Una vez
 * por mensaje (`trigger_key`), con las reglas de siempre (`EnterFlow`: reentrada, exclusiones, contactos unidos). Al recorrido le llega en qué chat
 * y con qué mensaje fue, nunca lo que escribió.
 */
final class EnterBySaying
{
    public function __construct(private readonly EnterFlow $enter, private readonly CurrentWorkspace $current) {}

    public function handle(SaysRead $event): void
    {
        $workspace = $event->said === [] ? null : Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($event): void {
            $flows = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->where('trigger->type', FlowPhrases::TYPE)->orderBy('id')->get();
            $conversation = $flows->isEmpty() ? null : Conversation::query()->find($event->conversationId);
            if ($conversation === null) {
                return;
            }
            $channel = ChannelAccount::query()->find($conversation->channel_account_id)?->channel->value;
            $props = array_filter([
                'conversation_id' => $conversation->publicId(),
                'message_id' => PrefixedId::encode(Message::ID_PREFIX, $event->messageId),
                'channel' => $channel,
                'channel_account_id' => PrefixedId::encode(ChannelAccount::ID_PREFIX, $conversation->channel_account_id),
            ], fn (?string $v): bool => $v !== null);
            foreach ($flows as $flow) {
                $key = Phrase::key((string) ($flow->trigger['phrase'] ?? ''));
                if (isset($event->said[$key])) {
                    KeepGoing::run('igr:flows:says', fn () => $this->enter($flow, $key, $event, $props), ['workspace' => $flow->workspace_id, 'flow' => $flow->id]);
                }
            }
        });
    }

    /** @param array<string, string> $props */
    private function enter(Flow $flow, string $key, SaysRead $event, array $props): void
    {
        // `said`: dónde está la frase en la que se apoyó; se lee del mensaje al mostrarla.
        $run = $this->enter->handle($flow, $event->contactId, self::triggerKey($key, $event->messageId), ['trigger' => FlowPhrases::TYPE, 'props' => $props, 'said' => $event->said[$key]]);
        if ($run !== null) {
            AdvanceFlowRun::dispatch($run->workspace_id, $run->id);
        }
    }

    public static function triggerKey(string $phraseKey, string $messageId): string
    {
        return FlowPhrases::TYPE.':'.$phraseKey.':'.$messageId;
    }
}
