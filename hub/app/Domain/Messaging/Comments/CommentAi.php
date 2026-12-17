<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * La IA responde los comentarios (0.65.0, modulos.md M11): **la** forma de los ajustes de una cuenta de Messenger o
 * Instagram (`channel_accounts.config.comment_ai`, cifrada con el resto de la configuración) y **la** regla de a quién se
 * le escribe por privado. Cada negocio decide:
 *
 * - **En público** (`public`): `off`, `auto` (la IA responde sola) o `review` (la deja lista y una persona la aprueba).
 * - **Por privado** (`private`): `off`, `auto` o `review`; y a quién (`private_scope`): `interest` = a quien pregunta o
 *   muestra interés (`INTEREST`), o `some` = solo en los casos elegidos (`private_intents`) o si escribe alguna de las
 *   palabras (`private_keywords`, la misma comparación de `CommentReplies::match`).
 * - `hide_spam`: ocultar el spam y los insultos.
 * - `instructions`: indicaciones del dueño para la IA («invita a escribir por WhatsApp»…); sus cifras cuentan como
 *   hechos, así la IA puede repetirlas.
 *
 * Una queja nunca sale sola: queda para el equipo con la respuesta propuesta. Solo comentarios nuevos y de primer nivel.
 *
 * En la página de LinkedIn (0.66.0) solo se responde en público: LinkedIn no deja escribirle por privado a quien comentó
 * ni ocultar un comentario ajeno, así `private` queda `off` y `hide_spam` apagado.
 */
final class CommentAi
{
    /** Las cuentas donde la IA responde comentarios: la página de Facebook, Instagram y la página de LinkedIn. */
    public const PROVIDERS = [...CommentReplies::PROVIDERS, LinkedInPageDriver::PROVIDER];

    public const MODES = ['off', 'auto', 'review'];

    public const SCOPES = ['interest', 'some'];

    /** Lo que quiere quien comenta (lo dice la IA). */
    public const INTENTS = ['price', 'buy', 'info', 'availability', 'praise', 'complaint', 'spam', 'other'];

    /** Las que son una pregunta o interés: a quién se le escribe por privado con `interest` y lo que se puede elegir con `some`. */
    public const INTEREST = ['price', 'buy', 'info', 'availability'];

    public const KEYWORDS_MAX = 10;

    public const INSTRUCTIONS_MAX = 500;

    /** Cuánto espera después de llegar el comentario: las reglas de la palabra clave van primero. */
    public const DELAY_SECONDS = 30;

    /** Tope de comentarios que atiende por cuenta y hora (lo demás queda para el equipo). */
    public const MAX_PER_HOUR = 60;

    /** Una sola respuesta pública de la IA por persona y publicación en este tiempo. */
    public const PUBLIC_PER_PERSON_HOURS = 24;

    /**
     * Los ajustes de la cuenta, normalizados; todo apagado si nunca se configuró.
     *
     * @return array{enabled: bool, public: string, private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>, hide_spam: bool, instructions: string}
     */
    public static function of(ChannelAccount $account): array
    {
        $raw = is_array($account->config['comment_ai'] ?? null) ? $account->config['comment_ai'] : [];

        return self::normalize($raw, CommentApi::network($account));
    }

    /**
     * Limpia lo que llega: modos conocidos, casos de `INTEREST` sin repetir, palabras sin repetir ni vacías (hasta
     * `KEYWORDS_MAX`) e indicaciones recortadas. Encendida sin nada que hacer queda apagada. En una red sin privado ni
     * ocultar (LinkedIn) esas partes quedan apagadas.
     *
     * @param  array<mixed>  $input
     * @return array{enabled: bool, public: string, private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>, hide_spam: bool, instructions: string}
     */
    public static function normalize(array $input, string $network = 'facebook'): array
    {
        $mode = fn (mixed $v): string => is_string($v) && in_array($v, self::MODES, true) ? $v : 'off';
        $intents = array_values(array_unique(array_filter(is_array($input['private_intents'] ?? null) ? $input['private_intents'] : [],
            fn ($i) => is_string($i) && in_array($i, self::INTEREST, true))));
        $keywords = [];
        foreach (is_array($input['private_keywords'] ?? null) ? $input['private_keywords'] : [] as $word) {
            $display = is_string($word) ? trim(preg_replace('/\s+/u', ' ', $word) ?? '') : '';
            $key = CommentReplies::text($display);
            if ($key === '' || mb_strlen($display) > CommentReplies::KEYWORD_MAX || isset($keywords[$key])) {
                continue;
            }
            $keywords[$key] = $display;
        }
        $instructions = is_string($input['instructions'] ?? null) ? trim($input['instructions']) : '';
        $out = [
            'enabled' => ($input['enabled'] ?? false) === true,
            'public' => $mode($input['public'] ?? null),
            'private' => $mode($input['private'] ?? null),
            'private_scope' => in_array($input['private_scope'] ?? null, self::SCOPES, true) ? (string) $input['private_scope'] : 'interest',
            'private_intents' => $intents,
            'private_keywords' => array_slice(array_values($keywords), 0, self::KEYWORDS_MAX),
            'hide_spam' => ($input['hide_spam'] ?? false) === true,
            'instructions' => mb_substr($instructions, 0, self::INSTRUCTIONS_MAX),
        ];
        if (! CommentApi::canReplyPrivately($network)) {
            $out['private'] = 'off';
        }
        if (! CommentApi::canHide($network)) {
            $out['hide_spam'] = false;
        }
        $out['enabled'] = $out['enabled'] && self::hasWork($out);

        return $out;
    }

    /** @param array{public: string, private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>, hide_spam: bool} $settings */
    public static function hasWork(array $settings): bool
    {
        $private = $settings['private'] !== 'off'
            && ($settings['private_scope'] === 'interest' || $settings['private_intents'] !== [] || $settings['private_keywords'] !== []);

        return $settings['public'] !== 'off' || $private || $settings['hide_spam'];
    }

    /**
     * ¿Le escribe por privado a quien comentó con esta intención y este texto? Nunca al spam ni a una queja (la queja la
     * atiende una persona).
     *
     * @param  array{private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>}  $settings
     */
    public static function wantsPrivate(array $settings, string $intent, string $comment): bool
    {
        if ($settings['private'] === 'off' || in_array($intent, ['spam', 'complaint'], true)) {
            return false;
        }
        if ($settings['private_scope'] === 'interest') {
            return in_array($intent, self::INTEREST, true);
        }

        return in_array($intent, $settings['private_intents'], true) || self::keywordHit($settings, $comment);
    }

    /**
     * Las intenciones a las que se les escribiría por privado (para decirle a la IA, antes de saber la intención, cuándo
     * puede decir en público «te escribimos por privado»). Con `some`, una palabra elegida vale para cualquier intención
     * que no sea spam ni queja.
     *
     * @param  array{private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>}  $settings
     * @return list<string>
     */
    public static function privateIntents(array $settings, string $comment): array
    {
        if ($settings['private'] === 'off') {
            return [];
        }
        if ($settings['private_scope'] === 'interest') {
            return self::INTEREST;
        }
        if (self::keywordHit($settings, $comment)) {
            return array_values(array_diff(self::INTENTS, ['spam', 'complaint']));
        }

        return $settings['private_intents'];
    }

    /** @param array{private_keywords: list<string>} $settings */
    private static function keywordHit(array $settings, string $comment): bool
    {
        return $settings['private_keywords'] !== []
            && CommentReplies::match($comment, [['keywords' => $settings['private_keywords'], 'message' => '-']]) !== null;
    }
}
