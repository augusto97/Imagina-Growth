<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Las reglas de «A quién va cada chat» (0.23.0, docs/diseno/varios-agentes.md §3.1 y §3.3): una lista ordenada (hasta
 * `MAX_RULES`) de `{agent, conditions}` guardada en `ai_agent_settings.routing` (entra en el borrador que se publica).
 * Gana la primera que se cumple; si ninguna, el principal (`AgentRouter`).
 *
 * Las condiciones combinan las comunes de `AgentConditions` (canales, de dónde llegó, cliente y horario) con las cuentas
 * concretas (`accounts`: ids públicos `cha_…`) y el **tema** (uno de fábrica o uno propio con `topic_text`).
 */
final class AgentRouting
{
    public const MAX_RULES = 20;

    /** Los temas de fábrica y el propio (`custom`, con su descripción en `topic_text`). */
    public const TOPICS = ['purchase', 'order', 'complaint', 'payment', 'booking', 'custom'];

    public const TOPIC_TEXT_MAX = 200;

    public const ACCOUNTS_MAX = 20;

    /**
     * Las reglas limpias: agente con clave válida (o `main`), condiciones conocidas, sin repetir cuentas, el tema propio
     * solo con su texto y como mucho `MAX_RULES`.
     *
     * @return list<array{agent: string, conditions: array{channels: list<string>, accounts: list<string>, source: string, customer: string, hours: string, topic: string|null, topic_text: string|null}}>
     */
    public static function normalize(mixed $rules): array
    {
        $out = [];
        foreach (is_array($rules) ? array_values($rules) : [] as $rule) {
            if (! is_array($rule) || count($out) >= self::MAX_RULES) {
                continue;
            }
            $agent = (string) ($rule['agent'] ?? '');
            if ($agent !== AgentProfile::MAIN && preg_match(AgentProfile::KEY, $agent) !== 1) {
                continue;
            }
            $out[] = ['agent' => $agent, 'conditions' => self::conditions($rule['conditions'] ?? null)];
        }

        return $out;
    }

    /**
     * @return array{channels: list<string>, accounts: list<string>, source: string, customer: string, hours: string, topic: string|null, topic_text: string|null}
     */
    public static function conditions(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $common = AgentConditions::normalize($value);
        $accounts = array_values(array_unique(array_filter(array_map('strval', (array) ($value['accounts'] ?? [])),
            fn (string $id) => preg_match('/^'.ChannelAccount::ID_PREFIX.'_[0-9A-Z]{26}$/', $id) === 1)));
        $topic = in_array($value['topic'] ?? null, self::TOPICS, true) ? (string) $value['topic'] : null;
        $text = trim((string) ($value['topic_text'] ?? ''));
        $text = $text !== '' ? mb_substr($text, 0, self::TOPIC_TEXT_MAX) : null;
        if ($topic === 'custom' && $text === null) {
            $topic = null;
        }

        return ['channels' => $common['channels'], 'accounts' => array_slice($accounts, 0, self::ACCOUNTS_MAX), 'source' => $common['source'],
            'customer' => $common['customer'], 'hours' => $common['hours'], 'topic' => $topic, 'topic_text' => $topic === 'custom' ? $text : null];
    }

    /**
     * ¿Se cumplen las condiciones sin tema? (canal, cuenta, anuncio, cliente y horario; sin IA)
     *
     * @param  array{channels: list<string>, accounts: list<string>, source: string, customer: string, hours: string, topic: string|null, topic_text: string|null}  $c
     * @param  array{hours: string, channel: string, customer: string, source?: string}  $situation
     */
    public static function matchesWithoutTopic(array $c, array $situation, ?string $accountId): bool
    {
        if ($c['accounts'] !== [] && ($accountId === null || ! in_array($accountId, $c['accounts'], true))) {
            return false;
        }

        return AgentConditions::matches(['hours' => $c['hours'], 'channels' => $c['channels'], 'customer' => $c['customer'], 'source' => $c['source']], $situation);
    }

    /**
     * Los temas de fábrica para la SPA, con su nombre en palabras.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function topics(): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'label' => self::topicLabel($key)], array_values(array_diff(self::TOPICS, ['custom'])));
    }

    public static function topicLabel(string $topic, ?string $text = null): string
    {
        return $topic === 'custom' && $text !== null ? $text : (string) __('agents.topics.'.$topic);
    }

    /**
     * Una regla en una frase, para «Antes / Después» y el historial: «Si llega por WhatsApp y habla de pagos o cobros → Cobranza».
     *
     * @param  array{agent: string, conditions: array<string, mixed>}  $rule
     * @param  array<string, string>  $names  clave → nombre del agente
     * @param  array<string, string>  $accountNames  id público → nombre de la cuenta
     */
    public static function describe(array $rule, array $names, array $accountNames = []): string
    {
        $c = self::conditions($rule['conditions']);
        $parts = [];
        if ($c['accounts'] !== []) {
            $parts[] = __('agents.rule.accounts', ['list' => implode(', ', array_map(fn (string $id) => $accountNames[$id] ?? $id, $c['accounts']))]);
        } elseif ($c['channels'] !== []) {
            $parts[] = __('agents.rule.channels', ['list' => implode(', ', array_map(fn (string $ch) => Channel::from($ch)->label(), $c['channels']))]);
        }
        if ($c['source'] === 'ad') {
            $parts[] = __('agents.rule.ad');
        }
        if ($c['customer'] !== 'any') {
            $parts[] = __('agents.rule.customer_'.$c['customer']);
        }
        if ($c['hours'] !== 'any') {
            $joined = $c['accounts'] !== [] || $c['channels'] !== [];
            $parts[] = __('agents.rule.hours_'.$c['hours'].($joined ? '_joined' : ''));
        }
        if ($c['topic'] !== null) {
            $parts[] = $c['topic'] === 'custom'
                ? __('agents.rule.topic', ['topic' => self::topicLabel($c['topic'], $c['topic_text'])])
                : __('agents.rule.topic_'.$c['topic']);
        }
        $who = $names[$rule['agent']] ?? $rule['agent'];

        return ($parts === [] ? __('agents.rule.always') : __('agents.rule.if', ['conditions' => implode(' '.__('agents.rule.and').' ', $parts)])).' → '.$who;
    }
}
