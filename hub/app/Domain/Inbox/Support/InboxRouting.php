<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\SaysReads;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla del reparto de chats (0.39.0, modulos.md M11): qué guarda el espacio de trabajo y cuándo aplica cada
 * regla. `Actions\AssignConversation::auto` la usa al llegar un mensaje a un chat sin dueño.
 *
 * `settings.inbox.rules`: lista ordenada; gana la primera que cumple **todas** sus condiciones (`when`):
 *  - `channel`: whatsapp | messenger | instagram | web
 *  - `account`: un número o una página (`cha_…`)
 *  - `intent`: purchase | support | complaint | other (la intención que leyó la clasificación; `personal` de antes)
 *  - `label`: una etiqueta del chat
 *  - `from_ad`: el chat llegó de un anuncio en este ciclo (`ad_chat_arrivals`)
 *  - `hours`: in | out, dentro o fuera del horario de Tu negocio
 *  - `says` (0.93.0): una idea que dice el cliente («pregunta por ventas al por mayor»), leída con IA en lo que ha escrito desde que se
 *    abrió el chat (`Says\SaysReads::inChat`); si todavía se está leyendo, el chat espera unos segundos (`Says\SaysRouting`)
 * y va (`to`) a una persona (`user`, `usr_…`, aunque tenga la app cerrada: lo pidió el dueño; si está en pausa, en el almuerzo,
 * en reunión o «No disponible», la regla no aplica y sigue la siguiente, 0.88.0, `TeamStatus`) o a un equipo (`team`, `itm_…`,
 * que reparte entre sus miembros disponibles; si no hay nadie, el chat queda en la cola del equipo). Las reglas de antes
 * de la 0.39.0 (`{intent?, label?, user}`) se leen igual (`upgrade`).
 *
 * `settings.inbox.routing`: cómo reparte lo que no toma ninguna regla y los equipos:
 *  - `method`: round_robin (por turnos) | least_busy (a quien tiene menos chats abiertos)
 *  - `max_open`: tope de chats abiertos por persona (null = sin tope); quien llegó al tope no recibe más por turnos
 *  - `sticky`: un chat nuevo de alguien que ya atendió una persona va a esa persona si está disponible
 *  - `reopen_offline`: un chat que vuelve (estaba cerrado) y cuya persona no está disponible se reparte otra vez; si nadie
 *    lo puede tomar, o el reparto está apagado, sigue a su nombre (0.85.0)
 */
final class InboxRouting
{
    public const CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web', 'email'];

    /** `personal` sigue para las reglas de antes de la 0.39.0; la pantalla ya no la ofrece. */
    public const INTENTS = ['purchase', 'support', 'complaint', 'other', 'personal'];

    public const HOURS = ['in', 'out'];

    public const METHODS = ['round_robin', 'least_busy'];

    public const MAX_RULES = 30;

    public const LABEL_MAX = 32;

    public const MAX_OPEN_MAX = 200;

    /** Hasta cuándo se recuerda quién atendió a una persona para «al mismo asesor de antes». */
    public const STICKY_DAYS = 90;

    public const DEFAULTS = ['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false];

    /** @return array{method: string, max_open: int|null, sticky: bool, reopen_offline: bool} */
    public static function options(Workspace $workspace): array
    {
        $saved = (array) $workspace->setting('inbox.routing', []);
        $method = in_array($saved['method'] ?? null, self::METHODS, true) ? (string) $saved['method'] : 'round_robin';
        $max = isset($saved['max_open']) && is_numeric($saved['max_open']) ? (int) $saved['max_open'] : null;

        return [
            'method' => $method,
            'max_open' => $max !== null && $max >= 1 ? min($max, self::MAX_OPEN_MAX) : null,
            'sticky' => ($saved['sticky'] ?? false) === true,
            'reopen_offline' => ($saved['reopen_offline'] ?? false) === true,
        ];
    }

    /**
     * Las reglas guardadas con la forma de la 0.39.0.
     *
     * @return list<array{when: array<string, string|bool>, to: array{user?: string, team?: string}}>
     */
    public static function rules(Workspace $workspace): array
    {
        $out = [];
        foreach ((array) $workspace->setting('inbox.rules', []) as $rule) {
            $rule = self::upgrade((array) $rule);
            if ($rule !== null) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /**
     * Una regla en la forma de la 0.39.0 (también las de antes: `{intent?, label?, user}`), sin condiciones vacías.
     *
     * @param  array<mixed>  $rule
     * @return array{when: array<string, string|bool>, to: array{user?: string, team?: string}}|null
     */
    public static function upgrade(array $rule): ?array
    {
        $when = isset($rule['when']) ? (array) $rule['when'] : array_intersect_key($rule, array_flip(['intent', 'label']));
        $to = isset($rule['to']) ? (array) $rule['to'] : (isset($rule['user']) ? ['user' => $rule['user']] : []);
        $clean = [];
        if (in_array($when['channel'] ?? null, self::CHANNELS, true)) {
            $clean['channel'] = (string) $when['channel'];
        }
        if (is_string($when['account'] ?? null) && str_starts_with($when['account'], ChannelAccount::ID_PREFIX.'_')) {
            $clean['account'] = $when['account'];
        }
        if (in_array($when['intent'] ?? null, self::INTENTS, true)) {
            $clean['intent'] = (string) $when['intent'];
        }
        $label = is_string($when['label'] ?? null) ? mb_substr(trim($when['label']), 0, self::LABEL_MAX) : '';
        if ($label !== '') {
            $clean['label'] = $label;
        }
        if (($when['from_ad'] ?? false) === true) {
            $clean['from_ad'] = true;
        }
        if (in_array($when['hours'] ?? null, self::HOURS, true)) {
            $clean['hours'] = (string) $when['hours'];
        }
        $says = Phrase::clean($when['says'] ?? null);
        if ($says !== '') {
            $clean['says'] = mb_substr($says, 0, Phrase::MAX);
        }
        $target = match (true) {
            is_string($to['team'] ?? null) && $to['team'] !== '' => ['team' => (string) $to['team']],
            is_string($to['user'] ?? null) && $to['user'] !== '' => ['user' => (string) $to['user']],
            default => null,
        };
        if ($clean === [] || $target === null) {
            return null;
        }

        return ['when' => $clean, 'to' => $target];
    }

    /**
     * ¿El chat cumple todas las condiciones? `$facts` se piden solo si hacen falta (llegó de un anuncio, fuera de horario).
     *
     * @param  array<string, string|bool>  $when
     * @param  array{from_ad?: bool, out_of_hours?: bool, said?: list<string>}  $memo  lo ya calculado para este chat (se completa aquí)
     */
    public static function matches(array $when, Conversation $conversation, Workspace $workspace, array &$memo): bool
    {
        foreach ($when as $key => $value) {
            $ok = match ($key) {
                'channel' => self::channelOf($conversation) === $value,
                'account' => PrefixedId::encode(ChannelAccount::ID_PREFIX, $conversation->channel_account_id) === $value,
                'intent' => $conversation->intent === $value,
                'label' => in_array($value, (array) $conversation->labels, true),
                'from_ad' => $memo['from_ad'] ??= self::fromAd($conversation),
                'hours' => ($memo['out_of_hours'] ??= AgentAttention::outOfHours($workspace, AgentSettings::current($workspace->id))) === ($value === 'out'),
                'says' => in_array(Phrase::key((string) $value), $memo['said'] ??= app(SaysReads::class)->inChat($conversation), true),
                default => false,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** El chat llegó de un anuncio en este ciclo (o en el último día, si el ciclo aún no tiene hora de apertura). */
    public static function fromAd(Conversation $conversation): bool
    {
        $since = $conversation->getAttribute('opened_at') ?? now()->subDay();

        return DB::table('ad_chat_arrivals')->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)->where('arrived_at', '>=', $since)->exists();
    }

    private static function channelOf(Conversation $conversation): ?string
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account?->channel;

        return $channel instanceof \BackedEnum ? (string) $channel->value : ($channel !== null ? (string) $channel : null);
    }
}
