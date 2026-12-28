<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Silence;

use App\Domain\Inbox\Says\Phrase;
use App\Domain\Messaging\Models\Message;

/**
 * La conversación ya terminó y lo que llegó no pide nada (0.96.2): «gracias», «chao», un emoji, un sticker. Se decide aquí, sin gastar una llamada a
 * la IA, solo cuando es evidente; ante la duda lo decide ella, que lee todo el chat (`NoReply`).
 *
 * Es evidente si lo que llegó es pura cortesía y el negocio ya se había despedido, o ya le había contestado otra cortesía. «Sí», «listo» o un 👍
 * después de una pregunta la contestan: nunca cuentan.
 */
final class Farewell
{
    /** «Gracias», «chao», una risa, un sticker: no contesta nada. */
    private const BYE = 'bye';

    /** «Ok», «sí», «listo», 👍: contesta, si había una pregunta. */
    private const ACK = 'ack';

    /** «Buenas noches»: se despide o empieza de nuevo, según cuándo. */
    private const GREETING = 'greeting';

    /** Pasado este tiempo, un «gracias» puede ser que retoma: lo lee la IA. */
    private const SAME_CHAT_HOURS = 12;

    private const GREETING_MINUTES = 30;

    /** Tantas despedidas de ida y vuelta seguidas, y ya no hace falta otra aunque traiga más palabras. */
    private const BYES = 3;

    private const PHRASES = [
        '/\bhasta (luego|pronto|manana|la proxima|la vista)\b/',
        '/\b(que )?(tenga|tengas|tengan|ten|pase|pases|pasen|pasa) (un |una )?(muy )?(feliz|lind[oa]|buen[oa]?s?|bonit[oa]|excelente|gran|hermos[oa]|super)? ?(dias?|tardes?|noches?|semana|fin de semana|finde|resto de dia)\b/',
        '/\b(feliz|lind[oa]|bonit[oa]|excelente) (dia|tarde|noche|semana|fin de semana|finde|ano|navidad)\b/', '/\bbuen[oa]? (semana|fin de semana|finde)\b/',
        '/\bnos (vemos|hablamos|estamos hablando)\b/', '/\bestamos (en contacto|hablando)\b/', '/\bdios (te|le|les|los) bendiga\b/', '/\bde nada\b/', '/\b(con )?(mucho |todo el )?gusto\b/',
        '/\bpor (todo|toda) ?(tu|su|la)? ?(ayuda|atencion|informacion|info|tiempo|colaboracion)?\b/', '/\bpor (tu|su|la|el|tanta) (ayuda|atencion|informacion|info|tiempo|servicio|colaboracion|paciencia|amabilidad)\b/',
        '/\bun (abrazo|saludo)\b/', '/\bmuy amables?\b/', '/\ba (ti|usted|ustedes|vos)\b/', '/\bque (amable|amables|bien|bueno|bacano|chevere)\b/',
    ];

    private const BYE_WORDS = ['gracias', 'grax', 'thanks', 'thx', 'thank', 'chao', 'chau', 'adios', 'bye', 'bendiciones', 'igualmente', 'igual', 'saludos', 'cuidate', 'cuidese', 'agradezco', 'agradecido',
        'agradecida', 'amen', 'abrazos', 'besos'];

    private const ACK_WORDS = ['ok', 'okay', 'okey', 'oki', 'okis', 'vale', 'listo', 'lista', 'listos', 'dale', 'perfecto', 'perfecta', 'genial', 'excelente', 'super', 'claro', 'si', 'sip', 'bueno', 'buenisimo',
        'bien', 'ya', 'entiendo', 'entendido', 'acuerdo', 'no', 'hecho', 'bacano', 'chevere', 'great', 'yes'];

    /** Acompañan, pero solas no dicen que terminó. */
    private const FILL = ['muchas', 'muchisimas', 'mil', 'muy', 'amable', 'amables', 'de', 'y', 'a', 'te', 'le', 'les', 'lo', 'se', 'que', 'ti', 'usted', 'ustedes', 'tu', 'you', 'tambien', 'senor', 'senora',
        'senorita', 'amigo', 'amiga', 'todo', 'todos', 'esta', 'para', 'vos', 'oh', 'ah', 'uy', 'ay', 'hey', 'jefe', 'bro', 'por', 'ahora', 'quedo', 'atento', 'atenta', 'pendiente'];

    /** Emojis que contestan que sí. */
    private const YES = ['👍', '👌', '✅', '🆗', '☑', '✔', '🙌', '🤝', '💯', '🫡'];

    /** Molestia o tristeza: eso no es despedirse. */
    private const UPSET = ['👎', '😡', '😠', '🤬', '😤', '😢', '😭', '😞', '😔', '🙁', '☹', '😣', '😩', '💔', '🖕', '😕', '😟', '🤔', '❓', '❔'];

    /** Lo que dice quien se despide o deja la puerta abierta, sin tildes. */
    private const CLOSES = '/\b(que (tenga|tengas|tengan|pases?|pasen)|feliz (dia|tarde|noche|semana|fin)|(buen|excelente|lindo) (dia|fin de semana)|(excelente|linda|buena) (tarde|noche|semana)|hasta (luego|pronto|manana)|nos vemos'
        .'|(aqui|aca|por aqui) (estoy|estamos|estare|estaremos|sigo|seguimos)|(estoy|estamos|quedo|quedamos) (para|atent[oa]s?|pendientes?|a la orden|a tu disposicion|a su disposicion)|a la orden|cualquier (cosa|duda|inquietud|pregunta)'
        .'|(con|mucho) gusto|de nada|gracias a (ti|usted|ustedes)|cuidate|chao|adios|un placer|bendiciones|igualmente)\b/';

    /** Lo que se le pide a la persona sin signo de pregunta. */
    private const EXPECTS = '/\b((avisa|escribe|confirma|envia|manda|di|cuenta|responde|indica|comparte|pasa|deja|regala|digame|avise|escriba|confirme|envie|mande|cuente|responda|indique|comparta|pase)(me|nos)?'
        .'|(me|nos) (avisas?|escribes?|confirmas?|envias?|mandas?|cuentas?|dices?|indicas?|pasas?|compartes?|regalas?)|atent[oa]s? a (tu|tus|su|sus|la|el|que)|en cuanto|apenas|necesit(o|amos)|falta(n|ria)?)\b/';

    /** @param  list<ChatRound>  $rounds */
    public static function over(array $rounds): bool
    {
        $now = $rounds[0] ?? null;
        $seconds = $now?->seconds();
        if ($now === null || $seconds === null || $seconds > self::SAME_CHAT_HOURS * 3600) {
            return false;
        }
        if (self::endless($rounds)) {
            return true;
        }
        if (! self::courteous($now)) {
            return false;
        }
        $closed = ! $now->asked() && self::closes($now->said());
        if (self::greets($now)) {
            return $closed && $seconds < self::GREETING_MINUTES * 60;
        }
        $before = $rounds[1] ?? null;

        return $closed || ($before !== null && $before->out !== [] && self::courteous($before) && ! self::greets($before));
    }

    /** ¿Un texto se despide? Con una pregunta, no: espera algo. */
    public static function closes(string $text): bool
    {
        return ! str_contains($text, '?') && preg_match(self::CLOSES, Phrase::fold($text)) === 1;
    }

    /** ¿Todo lo que contestó es cortesía? No, si con eso contestó una pregunta del negocio. */
    private static function courteous(ChatRound $round): bool
    {
        $kinds = array_map(self::kind(...), $round->in);

        return $kinds !== [] && ! in_array(null, $kinds, true) && ! (in_array(self::ACK, $kinds, true) && (! $round->afterAi() || $round->asked() || self::expects($round->said())));
    }

    /** «Escríbeme «listo» cuando pagues», «quedo atenta a tu confirmación»: sin pregunta, pero un «listo» lo contesta. */
    private static function expects(string $text): bool
    {
        foreach (preg_split('/[.!\n;]+/u', $text) ?: [] as $sentence) {
            $fold = Phrase::fold($sentence);
            if (preg_match(self::EXPECTS, $fold) === 1 && preg_match('/\b(cualquier|si (tienes|tiene|necesitas|necesita|te|le)|cuando (quieras|quiera|necesites|gustes|guste))\b/', $fold) !== 1) {
                return true;
            }
        }

        return false;
    }

    private static function greets(ChatRound $round): bool
    {
        return in_array(self::GREETING, array_map(self::kind(...), $round->in), true);
    }

    /** @param  list<ChatRound>  $rounds */
    private static function endless(array $rounds): bool
    {
        $byes = 0;
        foreach (array_slice($rounds, 0, self::BYES) as $round) {
            if ($round->out === [] || ! self::closes($round->said()) || ! (self::closes($round->answered()) || self::courteous($round))) {
                break;
            }
            $byes++;
        }

        return $byes >= self::BYES;
    }

    private static function kind(Message $m): ?string
    {
        $payload = (array) $m->payload;
        $type = $payload['type'] ?? 'text';
        if ($type === 'sticker') {
            return self::BYE;
        }
        if ($type !== 'text' || isset($payload['button_payload']) || ($payload['optout_doubt'] ?? false) === true) {
            return null;
        }

        return self::of(is_string($payload['text'] ?? null) ? $payload['text'] : '');
    }

    /** Qué es un texto: `bye`, `ack`, `greeting`, o null si dice algo. */
    public static function of(string $text): ?string
    {
        if (trim($text) === '' || preg_match('/[?¿@\d]|https?:/u', $text) === 1) {
            return null;
        }
        $has = fn (array $emojis): bool => array_filter($emojis, fn (string $e): bool => str_contains($text, $e)) !== [];
        if ($has(self::UPSET)) {
            return null;
        }
        [$yes, $emoji] = [$has(self::YES), preg_match('/\p{Extended_Pictographic}/u', $text) === 1];
        $left = Phrase::fold((string) preg_replace('/[\p{Extended_Pictographic}\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]/u', ' ', $text));
        if ($left === '') {
            return $yes ? self::ACK : ($emoji ? self::BYE : null);
        }
        // «Graciassss» y «okkk» son lo mismo.
        $left = (string) preg_replace('/([a-z])\1+\b/', '$1', $left);
        $kept = (string) preg_replace(self::PHRASES, ' ', $left);
        $rest = (string) preg_replace('/\bbuen[oa]?s? (dias?|tardes?|noches?)\b/', ' ', $kept);
        [$bye, $ack, $greeting] = [$kept !== $left, $yes, $rest !== $kept];
        $words = array_filter(explode(' ', $rest));
        foreach ($words as $word) {
            $laugh = preg_match('/^(j[aeij]+|(ja|je|ji|ha|he)+[jh]?|lol)$/', $word) === 1;
            if ($laugh || in_array($word, self::BYE_WORDS, true)) {
                $bye = true;
            } elseif (in_array($word, self::ACK_WORDS, true)) {
                $ack = true;
            } elseif (! in_array($word, self::FILL, true)) {
                return null;
            }
        }
        // «No, gracias» es cortesía; «no», «sí» o «no está bien» contestan algo.
        if (! $bye && array_intersect(['no', 'si', 'sip', 'yes'], $words) !== []) {
            return null;
        }

        return $ack ? self::ACK : ($bye ? self::BYE : ($greeting ? self::GREETING : null));
    }
}
