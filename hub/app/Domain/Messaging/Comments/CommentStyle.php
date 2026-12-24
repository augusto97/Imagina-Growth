<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use Illuminate\Support\Str;

/**
 * Cómo responde la IA en los comentarios de las redes (0.86.0, docs/diseno/comentarios-ia.md): **la** forma, los topes y los
 * valores de fábrica de lo que decide cada negocio, para todas sus cuentas. **Qué hace** en cada una (en público, por privado,
 * ocultar el spam) sigue en `CommentAi`.
 *
 * - **La voz** en público: `tone` (los tonos del agente), `linkedin_formal`, `address`, `length`, `emojis` y `signature`. Por
 *   privado habla como en el chat.
 * - **Qué contesta en público** (`actions`) según lo que quiere quien comentó: `answer` = da el dato (o agradece, o responde),
 *   `invite` = invita a escribir por privado sin decir el dato, `team` = se lo deja al equipo, `none` = no responde. Una queja
 *   siempre es del equipo y no se elige.
 * - **Lo que evita en público:** `topics` (con `topic_action`: al equipo o invitar) y `banned`, las palabras que nunca usa.
 * - **Ejemplos** de cómo responder: enseñan el estilo; sus cifras no respaldan nada.
 * - `use_knowledge`: usar la ficha, la biblioteca y los productos que ya sabe el agente.
 *
 * Los de fábrica son lo que la IA hacía antes de poder elegir, más los datos que el negocio ya escribió.
 *
 * @phpstan-type Example array{id: string, comment: string, reply: string}
 * @phpstan-type Style array{tone: string, linkedin_formal: bool, address: string, length: string, emojis: string, signature: string, actions: array<string, string>, topics: list<string>, topic_action: string, banned: list<string>, examples: list<Example>, use_knowledge: bool}
 */
final class CommentStyle
{
    public const TONES = AgentSettings::STYLES;

    /** `auto`: como escriba la persona. */
    public const ADDRESS = ['auto', ...AgentSettings::ADDRESS];

    /** El largo de la respuesta pública y su tope en letras: una frase, una o dos, hasta cuatro. */
    public const LENGTHS = ['one' => 300, 'short' => 600, 'long' => 1000];

    public const EMOJIS = AgentSettings::EMOJIS;

    public const SIGNATURE_MAX = 30;

    /** Lo que se puede elegir para cada clase de comentario; la primera vez, `DEFAULT_ACTIONS`. */
    public const ACTIONS = [
        'price' => ['answer', 'invite', 'team', 'none'],
        'buy' => ['answer', 'invite', 'team', 'none'],
        'info' => ['answer', 'invite', 'team', 'none'],
        'availability' => ['answer', 'invite', 'team', 'none'],
        'praise' => ['answer', 'team', 'none'],
        'other' => ['answer', 'team', 'none'],
    ];

    private const DEFAULT_ACTIONS = ['price' => 'invite', 'buy' => 'invite', 'info' => 'answer', 'availability' => 'answer', 'praise' => 'answer', 'other' => 'answer'];

    public const TOPICS_MAX = 10;

    public const TOPIC_MAX = 60;

    public const TOPIC_ACTIONS = ['team', 'invite'];

    public const BANNED_MAX = 20;

    public const BANNED_WORD_MAX = 30;

    public const EXAMPLES_MAX = 12;

    public const EXAMPLE_COMMENT_MAX = 300;

    public const EXAMPLE_REPLY_MAX = 500;

    /** @return Style la del negocio, o la de fábrica si nunca la cambió */
    public static function of(string $workspaceId): array
    {
        return self::normalize(CommentAiStyle::query()->where('workspace_id', $workspaceId)->first()->settings ?? []);
    }

    /**
     * Limpia lo que llega: valores conocidos, textos en una línea y recortados, listas sin repetir ni vacíos (hasta su tope) y
     * ejemplos completos, cada uno con su clave.
     *
     * @param  array<mixed>  $input
     * @return Style
     */
    public static function normalize(array $input): array
    {
        $pick = fn (string $key, array $allowed, string $default): string => in_array($input[$key] ?? null, $allowed, true) ? (string) $input[$key] : $default;
        $chosen = is_array($input['actions'] ?? null) ? $input['actions'] : [];
        $actions = [];
        foreach (self::ACTIONS as $intent => $allowed) {
            $actions[$intent] = in_array($chosen[$intent] ?? null, $allowed, true) ? (string) $chosen[$intent] : self::DEFAULT_ACTIONS[$intent];
        }

        return [
            'tone' => $pick('tone', self::TONES, 'warm'),
            'linkedin_formal' => ($input['linkedin_formal'] ?? true) !== false,
            'address' => $pick('address', self::ADDRESS, 'auto'),
            'length' => $pick('length', array_keys(self::LENGTHS), 'short'),
            'emojis' => $pick('emojis', self::EMOJIS, 'few'),
            'signature' => trim(mb_substr(self::line($input['signature'] ?? null), 0, self::SIGNATURE_MAX)),
            'actions' => $actions,
            'topics' => self::words($input['topics'] ?? null, self::TOPIC_MAX, self::TOPICS_MAX),
            'topic_action' => $pick('topic_action', self::TOPIC_ACTIONS, 'team'),
            'banned' => self::words($input['banned'] ?? null, self::BANNED_WORD_MAX, self::BANNED_MAX),
            'examples' => self::examples($input['examples'] ?? null),
            'use_knowledge' => ($input['use_knowledge'] ?? true) !== false,
        ];
    }

    /**
     * Qué hacer en público con un comentario de esta clase: `answer`, `invite`, `team` o `none`. Una queja (o una clase que no
     * se conoce) es del equipo; el spam no se contesta.
     *
     * @param  array{actions: array<string, string>}  $style
     */
    public static function actionFor(array $style, string $intent): string
    {
        return $style['actions'][$intent] ?? ($intent === 'spam' ? 'none' : 'team');
    }

    /**
     * La respuesta pública con la firma en su propia línea. La pone el código, no la IA, y no la repite si el texto ya la trae.
     *
     * @param  array{signature: string}  $style
     */
    public static function sign(array $style, string $text): string
    {
        return $style['signature'] === '' ? $text : self::unsigned($style, $text)."\n".$style['signature'];
    }

    /** @param array{signature: string} $style */
    public static function unsigned(array $style, string $text): string
    {
        $text = trim($text);
        $signature = $style['signature'];

        return $signature !== '' && mb_strtolower(mb_substr($text, -mb_strlen($signature))) === mb_strtolower($signature)
            ? trim(mb_substr($text, 0, -mb_strlen($signature))) : $text;
    }

    /** Un texto en una sola línea, sin espacios de más. */
    private static function line(mixed $value): string
    {
        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';
    }

    /**
     * Palabras o temas sin repetir (sin contar mayúsculas ni tildes; un emoji, tal cual) ni vacíos; uno más largo que el tope no
     * entra.
     *
     * @return list<string>
     */
    private static function words(mixed $list, int $max, int $count): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $text = self::line($item);
            if ($text !== '' && mb_strlen($text) <= $max) {
                $out[CommentReplies::text($text) ?: $text] ??= $text;
            }
        }

        return array_slice(array_values($out), 0, $count);
    }

    /**
     * Lo que comentan va sin correos ni teléfonos: puede ser el comentario de una persona de verdad. Lo que responde el negocio
     * queda como lo escribió.
     *
     * @return list<Example>
     */
    private static function examples(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $comment = is_array($item) && is_string($item['comment'] ?? null) ? trim((string) PiiScrubber::scrub($item['comment'])) : '';
            $reply = is_array($item) && is_string($item['reply'] ?? null) ? trim($item['reply']) : '';
            if ($comment === '' || $reply === '') {
                continue;
            }
            $id = is_string($item['id'] ?? null) && preg_match('/^[a-z0-9]{4,16}$/', $item['id']) === 1 && ! isset($out[$item['id']]) ? $item['id'] : Str::lower(Str::random(8));
            $out[$id] = ['id' => $id, 'comment' => trim(mb_substr($comment, 0, self::EXAMPLE_COMMENT_MAX)), 'reply' => trim(mb_substr($reply, 0, self::EXAMPLE_REPLY_MAX))];
        }

        return array_slice(array_values($out), 0, self::EXAMPLES_MAX);
    }
}
