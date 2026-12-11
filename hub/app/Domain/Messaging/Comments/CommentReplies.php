<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Str;

/**
 * Comentarios de Instagram y Facebook al chat (0.32.0, revisión de módulos C12): **la** forma de las reglas de una cuenta
 * de Messenger o Instagram (`channel_accounts.config.comment_replies`, cifrada con el resto de la configuración) y **la**
 * regla de qué comentario las cumple. Quien comenta una de las palabras («PRECIO») recibe el mensaje de la regla por
 * privado (`ReplyToComment`) y la conversación entra a la bandeja, donde la atiende el agente cuando responda.
 *
 * La comparación es sin mayúsculas, tildes ni signos y por palabras completas («precio?» cumple; «preciosa» no). La SPA
 * repite la misma regla en `features/channels/commentReplies.ts` (`normalizeText`, `matchKeyword`) para «Pruébalo».
 */
final class CommentReplies
{
    public const MAX_RULES = 5;

    public const MAX_KEYWORDS = 5;

    public const KEYWORD_MAX = 30;

    /** Instagram corta a 1.000 caracteres y Messenger a 2.000: una sola medida para los dos. */
    public const MESSAGE_MAX = 900;

    /** Meta deja una respuesta privada por comentario y solo hasta 7 días después **[verificar]**. */
    public const REPLY_DAYS = 7;

    /** Quien comenta varias veces la misma publicación recibe un solo mensaje en este tiempo. */
    public const PER_PERSON_HOURS = 24;

    public const PROVIDERS = ['meta_messenger', 'meta_instagram'];

    /**
     * Las reglas de la cuenta, normalizadas; apagado y sin reglas si nunca se configuró.
     *
     * @return array{enabled: bool, rules: list<array{keywords: list<string>, message: string}>, last_error: array{code: string, message: string, at: string}|null}
     */
    public static function of(ChannelAccount $account): array
    {
        $raw = is_array($account->config['comment_replies'] ?? null) ? $account->config['comment_replies'] : [];
        $saved = self::normalize($raw);
        $error = is_array($raw['last_error'] ?? null) ? $raw['last_error'] : null;

        return $saved + ['last_error' => $error !== null && is_string($error['code'] ?? null) && is_string($error['message'] ?? null) && is_string($error['at'] ?? null)
            ? ['code' => $error['code'], 'message' => $error['message'], 'at' => $error['at']] : null];
    }

    /**
     * Limpia lo que llega: palabras sin repetir ni vacías (hasta `MAX_KEYWORDS`), mensajes recortados y reglas sin
     * palabras o sin mensaje fuera (hasta `MAX_RULES`).
     *
     * @param  array<mixed>  $input
     * @return array{enabled: bool, rules: list<array{keywords: list<string>, message: string}>}
     */
    public static function normalize(array $input): array
    {
        $rules = [];
        foreach (is_array($input['rules'] ?? null) ? $input['rules'] : [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $keywords = [];
            foreach (is_array($rule['keywords'] ?? null) ? $rule['keywords'] : [] as $word) {
                $display = is_string($word) ? trim(preg_replace('/\s+/u', ' ', $word) ?? '') : '';
                $key = self::text($display);
                if ($key === '' || mb_strlen($display) > self::KEYWORD_MAX || isset($keywords[$key])) {
                    continue;
                }
                $keywords[$key] = $display;
            }
            $message = is_string($rule['message'] ?? null) ? trim($rule['message']) : '';
            if ($keywords === [] || $message === '') {
                continue;
            }
            $rules[] = ['keywords' => array_slice(array_values($keywords), 0, self::MAX_KEYWORDS), 'message' => mb_substr($message, 0, self::MESSAGE_MAX)];
            if (count($rules) === self::MAX_RULES) {
                break;
            }
        }

        return ['enabled' => ($input['enabled'] ?? false) === true && $rules !== [], 'rules' => $rules];
    }

    /** Sin mayúsculas, tildes ni signos: solo letras, números y un espacio entre palabras. */
    public static function text(string $value): string
    {
        $plain = Str::lower(Str::ascii($value));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', $plain) ?? '') ?? '');
    }

    /**
     * La primera regla con una palabra en el comentario y la palabra (como la escribió el dueño), o null.
     *
     * @param  list<array{keywords: list<string>, message: string}>  $rules
     * @return array{rule: int, keyword: string, message: string}|null
     */
    public static function match(string $comment, array $rules): ?array
    {
        $text = ' '.self::text($comment).' ';
        if (trim($text) === '') {
            return null;
        }
        foreach ($rules as $i => $rule) {
            foreach ($rule['keywords'] as $keyword) {
                $key = self::text($keyword);
                if ($key !== '' && str_contains($text, ' '.$key.' ')) {
                    return ['rule' => $i, 'keyword' => $keyword, 'message' => $rule['message']];
                }
            }
        }

        return null;
    }
}
