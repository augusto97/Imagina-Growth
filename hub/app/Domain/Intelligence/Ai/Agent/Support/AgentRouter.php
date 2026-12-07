<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * A quién va cada chat (0.23.0, docs/diseno/varios-agentes.md §3.3): las reglas de `AgentRouting` en orden; gana la
 * primera que se cumple y, si ninguna, el principal. Las condiciones sin tema se revisan sin IA (canal, cuenta, anuncio,
 * cliente nuevo o recurrente y horario); si alguna de las reglas que quedan tiene tema, se pregunta **una** sola vez por
 * mensaje con todos sus temas (`TopicDetector`). Una regla a un agente en pausa, sin publicar o borrado se salta.
 *
 * Solo decide: guardar la decisión (`conversations.ai_agent_id`, el evento `agent_routed`) es de `SalesAgent`, dentro del
 * candado del chat. `AgentAttention` sigue decidiendo **si** atiende la IA; el router, **cuál** agente.
 */
final class AgentRouter
{
    public function __construct(private readonly TopicDetector $topics) {}

    /**
     * Para un mensaje de un chat real. `$run` (opcional) trae la situación ya armada del turno; si no, se arma aquí.
     */
    public function route(Conversation $conversation, Message $message, AgentConfigView $view, ?AgentRun $run = null): RouteDecision
    {
        if ($run === null) {
            $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
            $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
            $run = new AgentRun($workspace, $view->settings, null, $conversation, $contact);
        }
        $situation = AgentConditions::situation($run, $run->channel());
        $account = $conversation->channel_account_id !== null ? PrefixedId::encode(ChannelAccount::ID_PREFIX, (string) $conversation->channel_account_id) : null;
        $text = SharedContent::describe((array) $message->payload);

        return $this->decide($conversation->workspace_id, $view, $situation, $account, $text,
            fn () => ClassificationContext::for($conversation, null, (string) $message->id)->lines);
    }

    /**
     * La decisión con una situación dada (también «Probar una situación» del estudio).
     *
     * @param  array{hours: string, channel: string, customer: string, source?: string}  $situation
     * @param  (callable(): list<array{from: string, text: string}>)|list<array{from: string, text: string}>  $lines  las últimas líneas del chat (solo se leen si hace falta el tema)
     */
    public function decide(string $workspaceId, AgentConfigView $view, array $situation, ?string $accountId, string $text, callable|array $lines = []): RouteDecision
    {
        $rules = AgentRouting::normalize($view->settings->getAttribute('routing'));
        if ($rules === []) {
            return new RouteDecision(AgentProfile::MAIN, null, null, null, (string) __('agents.why.no_rules'));
        }
        $names = [AgentProfile::MAIN => (string) __('agents.main')];
        foreach ($view->agents as $agent) {
            $names[$agent->key] = $agent->name;
        }
        $candidates = [];
        $topics = [];
        foreach ($rules as $i => $rule) {
            if (! AgentRouting::matchesWithoutTopic($rule['conditions'], $situation, $accountId)) {
                continue;
            }
            $candidates[$i] = $rule;
            $topic = self::topicKey($i, $rule['conditions']);
            if ($topic !== null && ! isset($topics[$topic])) {
                $topics[$topic] = $rule['conditions']['topic'] === 'custom'
                    ? (string) $rule['conditions']['topic_text']
                    : (TopicDetector::descriptions()[$rule['conditions']['topic']] ?? AgentRouting::topicLabel((string) $rule['conditions']['topic']));
            }
        }
        $detected = ['topic' => null, 'confidence' => 0.0, 'source' => 'none'];
        if ($topics !== [] && trim($text) !== '') {
            $detected = $this->topics->detect($workspaceId, $text, $topics, is_callable($lines) ? $lines() : $lines);
        }
        $skipped = null;
        foreach ($candidates as $i => $rule) {
            $topic = self::topicKey($i, $rule['conditions']);
            if ($topic !== null && $topic !== $detected['topic']) {
                continue;
            }
            $key = $rule['agent'];
            if ($key !== AgentProfile::MAIN && ($view->find($key)?->isActive() ?? false) === false) {
                $skipped ??= ['n' => $i + 1, 'name' => $names[$key] ?? $key];

                continue;
            }
            $why = (string) __('agents.why.rule', ['n' => $i + 1, 'rule' => AgentRouting::describe($rule, $names)]);

            return new RouteDecision($key, $i, $topic !== null ? self::publicTopic($rule['conditions']) : null,
                $topic !== null ? $detected['confidence'] : null, $why);
        }
        $why = $skipped !== null ? (string) __('agents.why.unavailable', $skipped) : (string) __('agents.why.none');
        if ($topics !== []) {
            $why .= ' '.($detected['topic'] !== null
                ? __('agents.why.topic', ['topic' => $topics[$detected['topic']] ?? $detected['topic']])
                : __('agents.why.no_topic'));
        }
        $found = $detected['topic'] !== null ? self::publicTopicOf((string) $detected['topic']) : null;

        return new RouteDecision(AgentProfile::MAIN, null, $found, $detected['topic'] !== null ? $detected['confidence'] : null, $why);
    }

    /**
     * La clave del tema de una regla para la pregunta a la IA: el de fábrica tal cual; uno propio, `custom_<n>`.
     *
     * @param  array{topic: string|null, topic_text: string|null}  $c
     */
    private static function topicKey(int $index, array $c): ?string
    {
        if ($c['topic'] === null) {
            return null;
        }

        return $c['topic'] === 'custom' ? 'custom_'.($index + 1) : $c['topic'];
    }

    /** @param  array{topic: string|null, topic_text: string|null}  $c */
    private static function publicTopic(array $c): ?string
    {
        return $c['topic'];
    }

    private static function publicTopicOf(string $key): string
    {
        return str_starts_with($key, 'custom_') ? 'custom' : $key;
    }
}
