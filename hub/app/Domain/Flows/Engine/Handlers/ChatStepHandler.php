<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\RunChat;
use App\Domain\Flows\Support\StepChat;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\SnoozeChat;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lo que una automatización le hace a un chat (0.93.0, docs/diseno/reglas-y-ritmo.md §2.3): cerrarlo, dejarlo en espera hasta un día, ponerle o
 * quitarle etiquetas, dejar una nota y prender o pausar la IA. Por las mismas puertas que a mano (`UpdateConversation`, `SnoozeChat`), en el
 * chat por el que empezó (`RunChat`), y la historia del chat dice cuál automatización fue (`ChatActor`).
 *
 * Si no hay chat, está bloqueado, alguien lo tomó mientras tanto (`StepChat`) o ya estaba así, el paso no hace nada, lo dice
 * (`skipped`, con `details.reason`) y el recorrido sigue. El grupo de control y las pruebas no tocan nada.
 */
final class ChatStepHandler implements NodeHandler
{
    public const NOTE_MAX = 1000;

    /** Hasta cuánto puede quedar un chat en espera. */
    public const PENDING_MAX = 86400;

    public function __construct(private readonly UpdateConversation $update, private readonly SnoozeChat $snooze, private readonly QuickReplyContent $content) {}

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout()) {
            return Outcome::next(record: 'skipped_holdout');
        }
        if ($state->isTest()) {
            return Outcome::next(details: ['test' => true]);
        }
        $chat = RunChat::of($state->run);
        $result = $chat === null ? ['reason' => 'no_chat'] : DB::transaction(function () use ($state, $chat, $node): array {
            $c = Conversation::query()->whereKey($chat->id)->lockForUpdate()->first();
            $type = (string) $node['type'];

            return $c === null ? ['reason' => 'no_chat'] : (StepChat::why($state->run, $c, $type) ?? $this->run($state, $c, $type, $node['config']));
        });
        InboxNow::forget($state->workspace->id);

        return Outcome::next(record: isset($result['reason']) ? 'skipped' : 'continue', details: $result);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed> lo que se hizo o, con `reason`, por qué no
     */
    private function run(RunState $state, Conversation $c, string $type, array $config): array
    {
        $actor = ChatActor::flow($state->flow->id);
        switch ($type) {
            case NodeTypes::CHAT_CLOSE:
                $outcome = is_string($config['outcome'] ?? null) && $config['outcome'] !== '' ? $config['outcome'] : null;
                if ($outcome !== null ? CloseOutcomes::offered($state->workspace, $outcome) === null : CloseOutcomes::of($state->workspace)['mode'] === 'required') {
                    return ['reason' => 'outcome_gone'];
                }
                // Lo cierra porque quedó quieto: no se le pregunta «¿Cómo te atendimos?».
                $this->update->status($c, 'closed', $actor, outcome: $outcome, survey: WatchedRun::thing($state->run) === null);

                return ['outcome' => $outcome];
            case NodeTypes::CHAT_PENDING:
                if (ChatReminders::snoozed($c)) {
                    return ['reason' => 'snoozed'];
                }
                $until = ($config['mode'] ?? 'for') === 'tomorrow' ? LaterTimes::resolve($state->workspace, 'tomorrow_9', null, $state->now)
                    : $state->now->addSeconds(min(self::PENDING_MAX, Durations::seconds($config['duration'] ?? null) ?? self::PENDING_MAX));
                $this->snooze->handle($c, $until, $actor);

                return ['until' => $until->utc()->toIso8601String()];
            case NodeTypes::CHAT_LABEL:
                $before = array_values((array) $c->labels);
                try {
                    $this->update->changeLabels($c, self::labels($config['add'] ?? []), self::labels($config['remove'] ?? []), $actor);
                } catch (InvalidArgumentException) {
                    return ['reason' => 'labels_full'];
                }
                $now = array_values((array) $c->labels);

                return $now === $before ? ['reason' => 'same'] : ['added' => array_values(array_diff($now, $before)), 'removed' => array_values(array_diff($before, $now))];
            case NodeTypes::CHAT_NOTE:
                try {
                    $this->update->note($c, mb_substr($this->content->render($state->workspace, $state->contact, (string) ($config['text'] ?? '')), 0, 4000), $actor);
                } catch (InvalidArgumentException) {
                    return ['reason' => 'template'];
                }

                return [];
            default:
                return $this->ai($state, $c, ($config['mode'] ?? '') === 'auto', $actor);
        }
    }

    /** @return array<string, mixed> */
    private function ai(RunState $state, Conversation $c, bool $on, string $actor): array
    {
        if ($on && (! AgentSettings::current($state->workspace->id)->enabled || ! ContactRelationship::contactAiReplies($state->contact))) {
            return ['reason' => 'no_ai'];
        }
        if ($on ? $c->ai_mode === 'auto' && $c->ai_hold !== 'handoff' : $c->ai_mode === 'off') {
            return ['reason' => 'same'];
        }
        $this->update->aiMode($c, $on ? 'auto' : 'off', $actor);

        return ['mode' => $on ? 'auto' : 'off'];
    }

    /** @return list<string> */
    private static function labels(mixed $labels): array
    {
        return array_values(array_filter(array_map(fn ($l): string => is_scalar($l) ? trim((string) $l) : '', (array) $labels), fn (string $l): bool => $l !== ''));
    }
}
