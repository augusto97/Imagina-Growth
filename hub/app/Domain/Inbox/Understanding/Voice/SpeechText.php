<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use App\Domain\Workspaces\Models\Workspace;
use NumberFormatter;

/**
 * **La** regla de qué se dice y qué se escribe cuando el agente responde con voz (0.24.0, docs/diseno/voz.md §3.2).
 *
 * - Quita el formato de WhatsApp (`*negrita*`, `_cursiva_`, `~tachado~`, código), los emojis y las viñetas (cada
 *   renglón queda como una frase).
 * - Lo que se lee mejor no se dice: un enlace, un teléfono, una guía, un correo o un código de cupón se cambian por
 *   «te lo dejo por escrito» (o «el enlace que te dejo por escrito»), y esa respuesta sale también escrita.
 * - Dice en palabras las cifras de dinero en la moneda del espacio de trabajo («$85.000» → «ochenta y cinco mil
 *   pesos»; MXN «pesos», USD «dólares»), las horas («3:30 p. m.» → «tres y treinta de la tarde»), los porcentajes y
 *   los números con separador de miles.
 * - `also_text`: `auto` escribe también si hay enlaces, códigos, listas, botones, más de dos cifras de dinero o una con
 *   decimales; `always` siempre; `never` nunca, y si hay algo que solo se puede leer, no hay voz.
 * - No hay voz (`textOnly`) si la respuesta pasa del tope de caracteres, lleva botones que hay que tocar, es casi toda
 *   enlaces o códigos, una lista larga o queda vacía.
 *
 * Las cifras dichas salen de la misma respuesta que ya pasó por `ReplyGuard`: la voz no agrega hechos.
 */
final class SpeechText
{
    public const ALSO_TEXT = ['auto', 'always', 'never'];

    private const MAX_LIST_ITEMS = 6;

    private const NUM = '\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?';

    /** Lo que se nombra antes de un dato escrito: «el cupón ABC10» → «el cupón que te dejo por escrito». */
    private const NOUNS = 'cup[oó]n|c[oó]digo|gu[ií]a|n[uú]mero|tel[eé]fono|celular|whatsapp|correo|enlace|link|p[aá]gina|sitio|web|direcci[oó]n|referencia|pedido';

    /** @var array<string, NumberFormatter> */
    private static array $formatters = [];

    public static function for(string $reply, Workspace $workspace, string $alsoText = 'auto', ?int $maxChars = null, bool $hasButtons = false): SpeechPlan
    {
        return self::plan($reply, (string) $workspace->currency, $alsoText,
            $maxChars ?? (int) config('igr-ai.voice.max_chars', 600), $hasButtons);
    }

    public static function plan(string $reply, string $currency, string $alsoText = 'auto', int $maxChars = 600, bool $hasButtons = false): SpeechPlan
    {
        $alsoText = in_array($alsoText, self::ALSO_TEXT, true) ? $alsoText : 'auto';
        $text = trim(str_replace(["\r\n", "\r"], "\n", $reply));
        if ($text === '') {
            return SpeechPlan::textOnly('empty');
        }
        if ($hasButtons) {
            return SpeechPlan::textOnly('buttons');
        }
        if (mb_strlen($text) > max(1, $maxChars)) {
            return SpeechPlan::textOnly('long');
        }

        /** @var list<array{kind: string}> $written */
        $written = [];
        $writtenChars = 0;
        $hold = function (string $kind, string $value) use (&$written, &$writtenChars): string {
            $written[] = ['kind' => $kind];
            $writtenChars += mb_strlen($value);

            return "\u{E000}".(count($written) - 1)."\u{E001}";
        };

        // 1. Enlaces y correos (antes que nada: llevan puntos y números).
        $text = (string) preg_replace_callback('~(?:https?://|www\.)[^\s<>()]*[^\s<>().,;:!?¡¿"\'»]~iu',
            fn (array $m): string => $hold('link', $m[0]), $text);
        $text = (string) preg_replace_callback('~\b(?:wa\.me|[a-z0-9-]+\.(?:com|co|mx|ve|net|org|shop|store|online|app))/\S*[^\s.,;:!?)»]~iu',
            fn (array $m): string => $hold('link', $m[0]), $text);
        $text = (string) preg_replace_callback('~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u', fn (array $m): string => $hold('email', $m[0]), $text);

        // 2. Formato de WhatsApp y emojis.
        $text = (string) preg_replace('~```(.*?)```~su', '$1', $text);
        $text = (string) preg_replace('~`([^`\n]*)`~u', '$1', $text);
        $text = (string) preg_replace('/(?<![\w*_~])([*_~])(?=\S)([^\n]*?\S)\1(?![\w*_~])/u', '$2', $text);
        $text = (string) preg_replace('~[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{1F1E6}-\x{1F1FF}\x{FE0F}\x{200D}\x{20E3}\x{2190}-\x{21FF}\x{2700}-\x{27BF}]~u', '', $text);

        // 3. Dinero, porcentajes y horas en palabras.
        $money = 0;
        $decimals = false;
        $text = self::money($text, $currency, $money, $decimals);
        $text = (string) preg_replace_callback('~(?<![\w.,])('.self::NUM.')\s?%~u', function (array $m): string {
            [$int, $frac] = self::parseNumber($m[1]);

            return self::decimalWords($int, $frac).' '.__('por ciento');
        }, $text);
        $text = self::hours($text);

        // 4. Teléfonos, guías y códigos (lo que queda con muchos dígitos o letras y números juntos).
        $text = (string) preg_replace_callback('~(?<![\w$\x{E000}])\+?\d[\d \-()]{5,}\d(?![\w\x{E001}])~u', function (array $m) use ($hold): string {
            return strlen((string) preg_replace('~\D~', '', $m[0])) >= 7 ? $hold('phone', $m[0]) : $m[0];
        }, $text);
        $text = (string) preg_replace_callback('~(?<![\w\x{E000}])\d{7,}(?![\w\x{E001}])~u', fn (array $m): string => $hold('phone', $m[0]), $text);
        $text = (string) preg_replace_callback('~\b(?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9][A-Z0-9-]{3,}\b~u', fn (array $m): string => $hold('code', $m[0]), $text);
        $text = (string) preg_replace_callback('~\b((?:cup[oó]n|c[oó]digo)(?:\s+de\s+descuento)?(?:\s+es)?\s*:?\s+)([A-ZÁÉÍÓÚÑ]{4,})\b~u',
            fn (array $m): string => $m[1].$hold('code', $m[2]), $text);

        // 5. Los números que quedan con separador de miles («10.000 pedidos»).
        $text = (string) preg_replace_callback('~(?<![\w.,])\d{1,3}(?:([.,])\d{3})(?:\1\d{3})*(?![\w]|[.,]\d)~u', function (array $m): string {
            [$int] = self::parseNumber($m[0]);

            return self::words($int);
        }, $text);

        // 6. Renglones y viñetas: cada renglón, una frase.
        $items = 0;
        $sentences = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('~^(?:[-•*·▪◦]|\d{1,2}[.)])\s+(.+)$~u', $line, $m) === 1) {
                $items++;
                $line = trim($m[1]);
            }
            if (preg_match('~[.!?…:;,]$~u', $line) !== 1) {
                $line .= '.';
            }
            $sentences[] = $line;
        }
        $text = implode(' ', $sentences);

        // 7. Lo escrito, dicho como «por escrito».
        $text = self::sayWritten($text, $written);
        $text = (string) preg_replace(['~\s+([,.;:!?])~u', '~([,;:])\1+~u', '~\.{2,}~u', '~\s{2,}~u', '~^[\s,.;:]+~u'], ['$1', '$1', '.', ' ', ''], $text);
        $text = trim($text);

        $reasons = [];
        $kinds = array_column($written, 'kind');
        if (in_array('link', $kinds, true)) {
            $reasons[] = 'links';
        }
        if (array_intersect($kinds, ['phone', 'code', 'email']) !== []) {
            $reasons[] = 'codes';
        }
        if ($items > 0) {
            $reasons[] = 'list';
        }
        if ($money > 2) {
            $reasons[] = 'money';
        }
        if ($decimals) {
            $reasons[] = 'decimals';
        }

        $original = max(1, mb_strlen((string) preg_replace('~\s+~u', '', $reply)));
        $plain = trim((string) preg_replace(['~'.preg_quote(__('te dejo el enlace por escrito'), '~').'~u', '~'.preg_quote(__('te lo dejo por escrito'), '~').'~u', '~'.preg_quote(__('que te dejo por escrito'), '~').'~u'], '', $text));
        if ($text === '' || str_word_count(self::ascii($plain)) < 1) {
            return SpeechPlan::textOnly('empty');
        }
        if ($writtenChars / $original > 0.5) {
            return SpeechPlan::textOnly('mostly_written');
        }
        if ($items > self::MAX_LIST_ITEMS) {
            return SpeechPlan::textOnly('long_list');
        }
        if ($alsoText === 'never' && $written !== []) {
            return SpeechPlan::textOnly('written_needed');
        }

        $writtenToo = match ($alsoText) {
            'always' => true,
            'never' => false,
            default => $reasons !== [],
        };
        if ($alsoText === 'always') {
            $reasons[] = 'always';
        }

        return new SpeechPlan($text, $writtenToo, false, array_values(array_unique($reasons)));
    }

    /**
     * Las cifras de dinero en palabras («$85.000» → «ochenta y cinco mil pesos»), con la moneda escrita o la del
     * espacio de trabajo. Cuenta cuántas hay y si alguna lleva centavos.
     */
    private static function money(string $text, string $currency, int &$count, bool &$decimals): string
    {
        $words = '(?:\s?(mil|mill[oó]n|millones))?';
        $unit = '(?:\s?(COP|MXN|USD|VES|EUR|pesos?|d[oó]lar(?:es)?|bol[ií]vares|euros?))?';
        $render = function (string $number, string $scale, string $explicit) use ($currency, &$count, &$decimals): string {
            [$int, $frac] = self::parseNumber($number);
            $scale = mb_strtolower($scale);
            if ($scale === 'mil') {
                [$int, $frac] = self::scale($int, $frac, 1000);
            } elseif ($scale !== '') {
                [$int, $frac] = self::scale($int, $frac, 1_000_000);
            }
            $count++;
            $decimals = $decimals || $frac > 0;

            return self::amountWords($int, $frac, self::currencyOf($explicit, $currency));
        };

        // «$85.000», «US$ 20», «COP 85.000», «$1,2 millones», «$85 mil pesos».
        $text = (string) preg_replace_callback('~(?<![\w])(US\$|\$|COP|MXN|USD|VES|EUR|€)\s?('.self::NUM.')'.$words.$unit.'(?![\w])~iu',
            function (array $m) use ($render): string {
                $explicit = ($m[4] ?? '') !== '' ? $m[4] : $m[1];

                return $render($m[2], $m[3] ?? '', $explicit);
            }, $text);

        // «85.000 pesos», «20 dólares», «1,5 millones de pesos».
        return (string) preg_replace_callback('~(?<![\w.,])('.self::NUM.')'.$words.'(?:\s+de)?\s?(COP|MXN|USD|VES|EUR|pesos?|d[oó]lar(?:es)?|bol[ií]vares|euros?)(?![\w])~iu',
            fn (array $m): string => $render($m[1], $m[2], $m[3]), $text);
    }

    /**
     * @return array{0: int, 1: int} parte entera y centésimas
     */
    private static function scale(int $int, int $frac, int $factor): array
    {
        $cents = $int * 100 + $frac;
        $total = intdiv($cents * $factor, 100);

        return [$total, 0];
    }

    /**
     * «85.000» → [85000, 0]; «12,50» → [12, 50]; «1,234.56» → [1234, 56]. Un separador seguido de exactamente tres
     * dígitos es de miles (en COP, MXN y USD por igual: un precio con tres decimales no existe); el último con uno o dos
     * dígitos, de decimales.
     *
     * @return array{0: int, 1: int}
     */
    private static function parseNumber(string $number): array
    {
        if (preg_match('~^\d{1,3}([.,])\d{3}(?:\1\d{3})*$~', $number) === 1) {
            return [(int) preg_replace('~\D~', '', $number), 0];
        }
        if (preg_match('~^(.*?)([.,])(\d{1,2})$~', $number, $m) === 1) {
            $int = (int) preg_replace('~\D~', '', $m[1]);

            return [$int, (int) str_pad($m[3], 2, '0')];
        }

        return [(int) preg_replace('~\D~', '', $number), 0];
    }

    private static function currencyOf(string $explicit, string $currency): string
    {
        $explicit = mb_strtolower($explicit);

        return match (true) {
            in_array($explicit, ['us$', 'usd'], true), str_starts_with($explicit, 'd') => 'USD',
            $explicit === 'mxn' => 'MXN',
            $explicit === 'cop' => 'COP',
            in_array($explicit, ['ves'], true), str_starts_with($explicit, 'bol') => 'VES',
            in_array($explicit, ['eur', '€'], true), str_starts_with($explicit, 'euro') => 'EUR',
            str_starts_with($explicit, 'peso') => in_array($currency, ['COP', 'MXN'], true) ? $currency : 'COP',
            default => strtoupper($currency),
        };
    }

    private static function amountWords(int $int, int $cents, string $currency): string
    {
        [$one, $many] = match ($currency) {
            'USD' => [__('dólar'), __('dólares')],
            'VES' => [__('bolívar'), __('bolívares')],
            'EUR' => [__('euro'), __('euros')],
            default => [__('peso'), __('pesos')],
        };
        $words = self::words($int).' ';
        if ($int >= 1_000_000 && $int % 1_000_000 === 0) {
            $words .= __('de').' ';
        }
        $words .= $int === 1 ? $one : $many;
        if ($cents > 0) {
            $words .= ' '.__('con').' '.self::words($cents).' '.($cents === 1 ? __('centavo') : __('centavos'));
        }

        return $words;
    }

    private static function decimalWords(int $int, int $frac): string
    {
        if ($frac === 0) {
            return self::words($int);
        }
        $digits = rtrim(str_pad((string) $frac, 2, '0', STR_PAD_LEFT), '0');

        return self::words($int).' '.__('coma').' '.(str_starts_with($digits, '0') ? self::words(0).' '.self::words((int) $digits) : self::words((int) $digits));
    }

    /** Un número en palabras, en masculino («un», «veintiún mil»). */
    public static function words(int $number, string $ruleset = '%spellout-cardinal-masculine'): string
    {
        $formatter = self::$formatters[$ruleset] ??= (function () use ($ruleset): NumberFormatter {
            $f = new NumberFormatter('es', NumberFormatter::SPELLOUT);
            $f->setTextAttribute(NumberFormatter::DEFAULT_RULESET, $ruleset);

            return $f;
        })();

        return (string) $formatter->format($number);
    }

    /** «3:30 p. m.» → «tres y treinta de la tarde»; «15:00» → «tres de la tarde»; «a las 3:30» → «tres y treinta». */
    private static function hours(string $text): string
    {
        return (string) preg_replace_callback('~(?<![\w:.,])([01]?\d|2[0-3]):([0-5]\d)(?:\s*([ap])\.?\s?m\.?)?(?![\w:])~iu', function (array $m): string {
            $hour = (int) $m[1];
            $minutes = (int) $m[2];
            $marker = strtolower($m[3] ?? '');
            if ($marker === 'p' && $hour < 12) {
                $hour += 12;
            } elseif ($marker === 'a' && $hour === 12) {
                $hour = 0;
            }
            $period = match (true) {
                $marker === '' && $hour <= 12 && $hour > 0 => '',
                $hour === 0 => __('de la noche'),
                $hour < 12 => __('de la mañana'),
                $hour === 12 => __('del mediodía'),
                $hour < 19 => __('de la tarde'),
                default => __('de la noche'),
            };
            $h12 = $hour % 12 === 0 ? 12 : $hour % 12;
            $said = self::words($h12, '%spellout-cardinal-feminine');
            if ($minutes > 0) {
                $said .= ' '.__('y').' '.self::words($minutes);
            }

            return trim($said.' '.$period);
        }, $text);
    }

    /**
     * Cambia cada dato escrito por cómo se dice según lo que viene antes: «Tu cupón es X» → «Tu cupón te lo dejo por
     * escrito»; «el cupón X» → «el cupón que te dejo por escrito»; «Entra a X» → «Entra al enlace que te dejo por escrito».
     *
     * @param  list<array{kind: string}>  $written
     */
    private static function sayWritten(string $text, array $written): string
    {
        $text = (string) preg_replace_callback('~(\b(?:es|son)\s*:?\s*|:\s*)?\x{E000}(\d+)\x{E001}~u', function (array $m) use ($written): string {
            $kind = $written[(int) $m[2]]['kind'] ?? 'code';
            $end = $kind === 'link' ? __('te dejo el enlace por escrito') : __('te lo dejo por escrito');
            $prefix = $m[1];
            if ($prefix !== '') {
                return str_contains($prefix, ':') && ! preg_match('~\b(?:es|son)\b~u', $prefix) ? ': '.$end : $end;
            }

            return "\u{E002}".$kind."\u{E003}";
        }, $text);

        // Lo que no siguió a «es» ni a dos puntos: con su sustantivo antes o con uno propio.
        $text = (string) preg_replace_callback('~(\S+)?(\s*)\x{E002}(\w+)\x{E003}~u', function (array $m): string {
            $before = $m[1];
            if ($before !== '' && preg_match('~^(?:'.self::NOUNS.')$~iu', trim($before, '«»"\'')) === 1) {
                return $before.' '.__('que te dejo por escrito');
            }
            $noun = match ($m[3]) {
                'link' => __('enlace'),
                'phone' => __('número'),
                'email' => __('correo'),
                default => __('código'),
            };

            return $before.$m[2].__('el :noun que te dejo por escrito', ['noun' => $noun]);
        }, $text);

        return (string) preg_replace(['~\b([Aa])l?\s+el\s+~u', '~\b([Dd])el?\s+el\s+~u'], ['$1l ', '$1el '], $text);
    }

    private static function ascii(string $text): string
    {
        return (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text);
    }
}
