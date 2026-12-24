<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;

/**
 * **El mismo mensaje sin el cupón** (0.94.0, docs/diseno/reglas-y-ritmo.md §6): quita lo que habla del cupón, del descuento y de su
 * fecha, y deja lo demás como estaba. De aquí sale el mensaje que se propone para quien compra sin descuento (`PlainMessage`) y el
 * correo o SMS que sigue a un «Dar un cupón» al que no le tocó cupón. No redacta ni inventa nada:
 *
 * - Las condiciones de Liquid que preguntan por el cupón se resuelven como si no hubiera.
 * - Una frase que habla del cupón se corta en la última pausa antes de nombrarlo y queda solo si lo que falta se sostiene («tu carrito
 *   sigue esperando y ahora tiene 10 % con…» → «tu carrito sigue esperando.»); si no, se quita. También se van la frase que la acompaña
 *   («Es solo para ti y vence pronto») y las que prometen un regalo. El saludo, los enlaces y la baja («Responde BAJA…») se quedan.
 * - En un correo se quita el bloque entero que se quedó sin nada; en un botón se cambia el texto y en un enlace, el dato del cupón. Se
 *   trabaja sobre el texto, etiqueta por etiqueta: lo que no habla del cupón sale byte por byte igual (el Liquid y los comentarios de
 *   Outlook incluidos).
 *
 * `talks` responde si a un texto todavía le queda algo del cupón. Lo propuesto siempre se revisa antes de mandarlo.
 */
final class WithoutCoupon
{
    /** Etiquetas que separan un texto de otro en un correo (las demás van dentro de una frase). */
    private const BLOCKS = 'html|head|body|mjml|mj-[a-z-]+|table|thead|tbody|tfoot|tr|td|th|div|p|h[1-6]|ul|ol|li|dl|dt|dd|section|article|header|footer|main|nav|aside|center|blockquote|hr|pre|address|figure|figcaption|title|meta|link|col|colgroup|caption';

    /** Las que se quitan cuando se quedan sin nada, y las que se quedan vacías para no mover las columnas de al lado. */
    private const CONTAINERS = 'table|thead|tbody|tfoot|tr|div|p|h[1-6]|ul|ol|li|dl|dt|dd|section|article|center|blockquote|mj-section|mj-wrapper|mj-group|mj-hero|mj-text|mj-table|mj-raw|mj-preview|mj-title';

    private const ATTRIBUTES = '(?:"[^"]*"|\'[^\']*\'|[^\'">])*';

    /** Marcas mientras se trabaja: `GONE`, aquí había algo; `CELL`…`CLOSE`, una celda que se quedó vacía. */
    private const GONE = "\x01";

    private const CELL = "\x02";

    private const CLOSE = "\x03";

    /** Habla del cupón o del descuento. En la máscara, un dato del cupón es `\x04`. Un 100 % es de otra cosa («100 % algodón»). */
    private const COUPON = '/\x04|\bcup[oó]n(?:es)?\b|\bc[oó]digos?\b(?!\s+(?:postal|qr|de\s+(?:barras|vestir|vestimenta|[eé]tica)))|\bdescuentos?\b|\bdcto\b|(?<![\d.,])(?!100\s?%)\d+(?:[.,]\d+)?\s?%/iu';

    /** Promete un regalo que ya no va («un regalo para que vuelvas»), no un producto para regalar («el regalo ideal para mamá»). */
    private const GIFT = '/\b(?:un|tu|este|mi|su|nuestro)\s+(?:regalo|obsequio|detalle|beneficio|premio)\b(?!\s+(?:perfecto|ideal|para\s+(?:mam|pap|ella|[eé]l\b|quien|una?\b|los\b|las\b|tus?\b|tod|cada|ni[nñ]|beb|amig|pareja|hij|regalar)))|\b(?:te|les|le)\s+(?:regalamos|obsequiamos)\b/iu';

    /** La frase que acompaña a la del cupón: no lo nombra, pero sin él queda en el aire. */
    private const FOLLOWS = '/\bvence|\bv[aá]lid[oa]s?\b|\b(?:[uú]sa|aprov[eé]cha|canj[eé]a|red[ií]me|ingr[eé]sa|c[oó]pia|p[eé]ga|apl[ií]ca)l[oa]s?\b|\bsolo\s+para\s+ti\b|\bs[oó]lo\s+por\s+(?:hoy|esta)|\bno\s+te\s+l[oa]s?\s+pierdas\b|\bofertas?\b|\bpromo(?:ci[oó]n(?:es)?)?\b/iu';

    /** Lo que no se puede quedar solo cuando se corta una frase del descuento. */
    private const PROMO = '/\bofertas?\b|\bpromo(?:ci[oó]n(?:es)?)?\b|\brebajas?\b|\bahorr[ae]\w*|\bgratis\b/iu';

    private const PAUSE = '/[,;:]|\s[—–·•|-]\s|\s(?:y|e|pero|con|usando|as[ií]\s+que|por\s+eso|entonces|adem[aá]s)\s/iu';

    /** Empieza una idea que no termina («Para que te animes», «Con tu compra»). */
    private const DEPENDENT = '/^[\s¡¿]*(?:para|si|cuando|por|como|con|al|a|en|hasta|desde|s[oó]lo|antes|despu[eé]s|mientras|aunque|porque|ya\s+que|que)\b/iu';

    private const GREETING = '/^\s*¡?\s*(?:(?:hola|buen[oa]s?(?:\s+(?:d[ií]as?|tardes|noches))?|hey|qu[eé]\s+tal|estimad[oa]s?|querid[oa]s?)\b[^,.:;!?]*|X+)\s*(?:[,:;.!]+\s*|$)/iu';

    /** Dice algo completo aunque sea corto. */
    private const COMPLETE = '/\bte\s+(?:extra[nñ]amos|echamos\s+de\s+menos|esperamos)\b|\bgracias\b|\bfeli(?:z|cidades)\b|\bbienvenid/iu';

    private const OPT_OUT = '/(?:responde|escribe|env[ií]a|manda)\s+["«“]?BAJA\b[^.!?\n]*[.!]?/iu';

    /** Lo último que se quitó hablaba del cupón: lo que sigue puede ser su continuación. */
    private bool $cut = false;

    /** @var array{0: int, 1: bool} palabras que quedaron en el correo y si ya se puso el texto de cierre */
    private array $left = [0, false];

    private function __construct(private readonly bool $shipping) {}

    /**
     * El texto de un WhatsApp o un SMS, un asunto o una línea, sin lo del cupón. Vacío si solo hablaba de él.
     *
     * @param  bool  $shipping  el cupón es de envío gratis: también se quita lo que promete el envío
     */
    public static function text(string $text, bool $shipping = false): string
    {
        $self = new self($shipping);

        return $self->mentions(self::mask($text)) ? $self->clean($text) : $text;
    }

    /** El MJML o el HTML de un correo sin lo del cupón. */
    public static function markup(string $markup, bool $shipping = false): string
    {
        $self = new self($shipping);

        return $self->mentions(self::mask(self::visible($markup))) || str_contains($markup, 'cupon.') ? $self->blocks(self::conditions($markup)) : $markup;
    }

    /** ¿Le queda algo del cupón? Mira lo que se lee, no los estilos ni las etiquetas. */
    public static function talks(string $text, bool $shipping = false): bool
    {
        return (new self($shipping))->mentions(self::mask(self::visible($text)));
    }

    /** Lo que se dice cuando el mensaje solo hablaba del cupón. */
    public static function closing(): string
    {
        return __('Aquí estamos para lo que necesites.');
    }

    /**
     * Los datos del mensaje sin cupón a partir del que lo lleva, listos para crear otro (sin nombre ni dueño). En WhatsApp es otra
     * plantilla: queda sin enlazar a Meta, con su pie y sus botones.
     *
     * @return array{channel: string, category: string, subject: string|null, preheader: string|null, body_mjml: string|null, body_html: string|null, body_text: string|null,
     *     sms_allow_multipart: bool, editor_state: null, wa_template_id: null, variables: null, wa_compose: array<string, mixed>|null}
     */
    public static function message(Template $template, bool $shipping = false): array
    {
        $channel = $template->channel;
        $out = [
            'channel' => $channel, 'category' => $template->category, 'subject' => $template->subject, 'preheader' => $template->preheader, 'body_mjml' => $template->body_mjml,
            'body_html' => $template->body_html, 'body_text' => $template->body_text, 'sms_allow_multipart' => $template->sms_allow_multipart, 'editor_state' => null, 'wa_template_id' => null,
            'variables' => null, 'wa_compose' => null,
        ];
        if ($channel === 'email') {
            $subject = self::text((string) $template->subject, $shipping);
            $out['subject'] = $subject === $template->subject || self::substance($subject) > 0 ? $subject : __("{{ contacto.nombre | default: 'Hola' }}, te esperamos en {{ tienda.nombre }}");
            $out['preheader'] = self::text((string) $template->preheader, $shipping);
            foreach (['body_mjml', 'body_html'] as $body) {
                $out[$body] = $template->{$body} !== null ? self::markup((string) $template->{$body}, $shipping) : null;
            }
            $out['body_text'] = $template->body_text !== null ? self::text((string) $template->body_text, $shipping) : null;

            return $out;
        }
        $text = self::text(self::source($template), $shipping);
        if ($channel === 'sms') {
            $out['body_text'] = self::substance($text) > 1 ? $text : self::beforeOptOut($text, __('Te esperamos.'));

            return $out;
        }
        $ready = fn (string $body): bool => self::substance($body) > 1 && WhatsAppTemplateRules::check(WhatsAppLibrary::compile(['key' => 'wa'], $body)['body']) === [];
        $out['body_text'] = $ready($text) ? $text : self::beforeOptOut($text, self::closing());
        $compose = SubmitWhatsAppTemplate::compose($template);
        $footer = (string) $compose['footer'];
        $compose['footer'] = $footer !== '' && self::talks($footer, $shipping) ? __('Responde BAJA si no quieres recibir más mensajes.') : $compose['footer'];
        $compose['buttons'] = array_map(function (array $button) use ($shipping): array {
            $button['text'] = self::talks($button['text'], $shipping) ? ($button['type'] === 'QUICK_REPLY' ? __('Quiero saber más') : self::label($button['url'] ?? '')) : $button['text'];

            return isset($button['url']) ? ['url' => self::link($button['url'])] + $button : $button;
        }, $compose['buttons']);
        $out['wa_compose'] = $compose;

        return $out;
    }

    /** La misma plantilla sin lo del cupón, solo para armar un envío: no se guarda. En WhatsApp sale como texto, sin su plantilla de Meta. */
    public static function of(Template $template, bool $shipping = false): Template
    {
        // El diseño del editor no se envía: no hay que limpiarlo.
        $copy = (clone $template)->forceFill(['body_mjml' => $template->channel === 'email' ? null : $template->body_mjml]);

        return $copy->forceFill(array_diff_key(self::message($copy, $shipping), ['channel' => 1, 'category' => 1, 'editor_state' => 1, 'sms_allow_multipart' => 1]));
    }

    /** ¿A este mensaje todavía le queda algo del cupón o del descuento, donde lo lee la persona? */
    public static function leftIn(Template $template, bool $shipping = false): bool
    {
        $compose = $template->channel === 'whatsapp' ? SubmitWhatsAppTemplate::compose($template) : ['footer' => null, 'buttons' => []];
        foreach ([$template->subject, $template->preheader, $template->body_html ?? $template->body_mjml, self::source($template), $compose['footer'], ...array_column($compose['buttons'], 'text')] as $text) {
            if (trim((string) $text) !== '' && self::talks((string) $text, $shipping)) {
                return true;
            }
        }

        return false;
    }

    /** Lo que dice un botón que invitaba a usar el cupón, según a dónde lleva. */
    private static function label(string $link): string
    {
        return str_contains($link, 'carrito.') ? __('Ver mi carrito') : __('Conocer más');
    }

    /** El texto con sus datos: el escrito o, en una enlazada sin texto propio, el que aprobó Meta con lo que llena cada `{{n}}`. */
    private static function source(Template $template): string
    {
        $own = trim((string) $template->body_text);
        $wa = $own === '' && $template->wa_template_id !== null ? WaTemplate::query()->find($template->wa_template_id) : null;
        if ($wa === null) {
            return $own;
        }
        $body = '';
        foreach ($wa->components ?? [] as $component) {
            $body = strtoupper((string) ($component['type'] ?? '')) === 'BODY' ? (string) ($component['text'] ?? '') : $body;
        }
        $map = (array) ($template->variables['body'] ?? []);

        return trim((string) preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn (array $m): string => is_string($map[$m[1]] ?? null) && trim($map[$m[1]]) !== '' ? $map[$m[1]] : '', $body));
    }

    /** Palabras de lo que se dice, sin el saludo, los datos, los enlaces ni la baja. */
    private static function substance(string $text): int
    {
        $mask = (string) preg_replace([self::OPT_OUT, '~https?://\S+~i'], ' ', self::mask($text));

        return preg_match(self::COMPLETE, $mask) === 1 ? 9 : self::words((string) preg_replace(self::GREETING, '', $mask));
    }

    private static function beforeOptOut(string $text, string $sentence): string
    {
        $text = trim($text);
        if (preg_match(self::OPT_OUT, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            return trim(rtrim(substr($text, 0, $m[0][1])).' '.$sentence).' '.substr($text, $m[0][1]);
        }

        return trim($text.' '.$sentence);
    }

    private static function capital(string $sentence): string
    {
        return mb_strtoupper(mb_substr($sentence, 0, 1)).mb_substr($sentence, 1);
    }

    private function mentions(string $mask): bool
    {
        return preg_match(self::COUPON, $mask) === 1 || preg_match(self::GIFT, $mask) === 1
            || ($this->shipping && preg_match('/\benv[ií]os?\s+(?:es\s+|va\s+)?grat(?:is|uitos?)\b/iu', $mask) === 1);
    }

    private function clean(string $text): string
    {
        $out = trim($this->lines(self::conditions($text), '/(\R)/u'));
        // La baja nunca se pierde, tampoco si iba en la misma frase del cupón.
        if (preg_match(self::OPT_OUT, $text, $m) === 1 && preg_match(self::OPT_OUT, $out) !== 1) {
            $out = trim($out.' '.self::capital($m[0]));
        }

        return $out;
    }

    /** Línea por línea, sin dejar los huecos de las que se fueron. */
    private function lines(string $text, string $break): string
    {
        $parts = preg_split($break, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        $pending = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $pending[] = $part;

                continue;
            }
            $line = $this->sentences($part);
            if (trim($line) === '' && trim($part) !== '') {
                array_pop($pending);

                continue;
            }
            if ($line === '') {
                continue;
            }
            $out .= ($out === '' && $line !== $part ? '' : implode('', array_slice($pending, 0, max(2, count($pending) - 1)))).$line;
            $pending = [];
        }

        return $out;
    }

    private function sentences(string $line): string
    {
        $mask = self::mask($line);
        $out = '';
        $changed = false;
        foreach (self::split($line, $mask) as [$from, $to]) {
            $sentence = substr($line, $from, $to - $from);
            $seen = substr($mask, $from, $to - $from);
            if (trim($seen) === '') {
                $out .= $sentence;

                continue;
            }
            $optOut = preg_match(self::OPT_OUT, $seen, $m, PREG_OFFSET_CAPTURE) === 1 && trim(substr($seen, 0, $m[0][1])) === '';
            $follows = $this->cut && (preg_match(self::FOLLOWS, $seen) === 1 || preg_match('/^\s*\p{Ll}/u', $seen) === 1);
            if ($optOut || (! $this->mentions($seen) && ! $follows)) {
                $out .= $optOut && $this->cut ? self::capital($sentence) : $sentence;
                $this->cut = $this->cut && $optOut;

                continue;
            }
            $this->cut = $changed = true;
            [$kept, $dropped] = $this->head($sentence, $seen);
            $links = implode(' ', self::links($dropped));
            $tags = self::leftover($dropped);
            // Lo que se cierra va pegado a lo anterior; lo que se abre, a lo que sigue.
            $out = $kept === '' && preg_match('/^(?:<\/|\{%-?\s*end)/', $tags) === 1 ? rtrim($out) : $out;
            $out .= $kept.$tags.($links !== '' ? ($kept !== '' ? ' ' : '').$links : '').($kept !== '' || $links !== '' ? ' ' : '');
        }

        return $changed ? rtrim($out) : $out;
    }

    /**
     * Lo que se queda de una frase que habla del cupón y lo que se quita.
     *
     * @return array{0: string, 1: string}
     */
    private function head(string $sentence, string $mask): array
    {
        preg_match('/[.!?…]*\s*$/u', rtrim($mask), $tail);
        $end = trim($tail[0] ?? '');
        $at = strlen($mask);
        foreach ([self::COUPON, self::GIFT, self::FOLLOWS] as $pattern) {
            if (preg_match($pattern, $mask, $m, PREG_OFFSET_CAPTURE) === 1) {
                $at = min($at, $m[0][1]);
            }
        }
        $before = substr($mask, 0, $at);
        $greeting = preg_match(self::GREETING, $before, $g) === 1 ? $g[0] : '';
        $prefix = preg_match('/^\s*X+\s*:\s*/', $before, $p) === 1 ? $p[0] : '';
        $lead = strlen($prefix !== '' ? $prefix : $greeting);
        preg_match_all(self::PAUSE, $before, $pauses, PREG_OFFSET_CAPTURE);
        $to = $pauses[0] === [] ? 0 : $pauses[0][count($pauses[0]) - 1][1];
        $body = $to > $lead ? substr($before, $lead, $to - $lead) : '';
        $body = (string) preg_replace('/(?:\s+(?:y|e|o|pero|con|de|en|a|que|para|por|tu|un|una|el|la|te|ahora)|[\s,;:])+$/iu', '', $body);
        $stands = $body !== '' && preg_match(self::DEPENDENT, $body) !== 1 && preg_match(self::PROMO, $body) !== 1
            && (self::words($body) > 3 || preg_match(self::COMPLETE, $body) === 1);
        if ($stands) {
            $cut = $lead + strlen($body);
            $kept = rtrim(substr($sentence, 0, $cut));
            $close = match (true) {
                substr_count($kept, '¡') > substr_count($kept, '!') => '!',
                substr_count($kept, '¿') > substr_count($kept, '?') => '?',
                default => $end !== '' ? '.' : '',
            };

            return [$kept.$close, substr($sentence, $cut)];
        }
        if ($prefix !== '') {
            return [rtrim(substr($sentence, 0, $lead)), substr($sentence, $lead)];
        }
        $hello = (string) preg_replace('/[\s,:;.]+$/u', '', substr($sentence, 0, $lead));

        return $hello !== '' ? [$hello.(str_contains($hello, '¡') && ! str_contains($hello, '!') ? '!' : (str_ends_with($hello, '!') ? '' : '.')), substr($sentence, $lead)] : ['', $sentence];
    }

    /**
     * Dónde empieza y termina cada frase. La baja es una aparte aunque no lleve punto antes.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function split(string $line, string $mask): array
    {
        $cuts = [];
        preg_match_all('/[.!?…]+(?=[\s"”»)]|$)|\s(?=(?:responde|escribe|env[ií]a|manda)\s+["«“]?BAJA\b)/iu', $mask, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$mark, $at]) {
            preg_match('/\G(?:<\/[^>]+>|\{%-?\s*end\w*\s*-?%\}|[»"”)\]])*\s*/u', $line, $closing, 0, $at + strlen($mark));
            $cuts[] = $at + strlen($mark) + strlen($closing[0] ?? '');
        }
        $cuts[] = strlen($line);
        $from = 0;
        $out = [];
        foreach (array_unique($cuts) as $to) {
            if ($to > $from) {
                $out[] = [$from, $to];
                $from = $to;
            }
        }

        return $out;
    }

    /** Del mismo largo: los datos son `X`, los del cupón `\x04` y las etiquetas, espacios. Así cada posición es la del texto. */
    private static function mask(string $text): string
    {
        return (string) preg_replace_callback('/\{\{.*?\}\}|\{%.*?%\}|<\/?[a-zA-Z][^>]*>|<!--.*?-->|&nbsp;/s', fn (array $m): string => str_repeat(match (true) {
            $m[0][0] === '{' && str_contains($m[0], 'cupon.') => "\x04",
            str_starts_with($m[0], '{{') => 'X',
            default => ' ',
        }, strlen($m[0])), $text);
    }

    private static function words(string $mask): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]+/u', $mask);
    }

    /** Lo que se lee de un correo. */
    private static function visible(string $markup): string
    {
        return (string) preg_replace('~<!--.*?-->|<(style|mj-style|mj-attributes)\b.*?</\1>~is', ' ', $markup);
    }

    /** @return list<string> los enlaces de un texto que se quita, sin los del cupón ni los que van dentro de una etiqueta */
    private static function links(string $dropped): array
    {
        preg_match_all('~\{\{\s*[\w.]*\burl\w*\b[^}]*\}\}|https?://[^\s<]+~', (string) preg_replace('/<[^>]*>/', ' ', $dropped), $m);

        return array_values(array_filter($m[0], fn (string $url): bool => ! str_contains($url, 'cupon.')));
    }

    /** Las etiquetas y condiciones que se abren o se cierran fuera de lo que se quita: sin ellas el resto queda mal cerrado. */
    private static function leftover(string $dropped): string
    {
        preg_match_all('~<(/?)([a-zA-Z][\w:-]*)[^>]*?(/?)>|\{%-?\s*(end)?(if|unless|for|case|capture|tablerow)\b.*?%\}|\{%-?\s*(else|elsif|when)\b.*?%\}~s', $dropped, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $closed = '';
        $open = [];
        foreach ($tokens as $t) {
            $middle = $t[6] ?? null;
            $name = strtolower((string) ($t[2] ?? $t[5] ?? ''));
            if ($middle !== null) {
                $closed .= array_filter($open, fn (array $o): bool => $o[2]) === [] ? $t[0] : '';
            } elseif (($t[3] ?? '') === '/' || in_array($name, ['br', 'img', 'hr', 'wbr'], true)) {
                continue;
            } elseif (($t[1] ?? '') === '/' || ($t[4] ?? null) !== null) {
                if ($open !== [] && end($open)[0] === $name) {
                    array_pop($open);
                } else {
                    $closed .= $t[0];
                }
            } else {
                $open[] = [$name, $t[0], ($t[5] ?? null) !== null];
            }
        }

        return $closed.implode('', array_column($open, 1));
    }

    /** Las condiciones que preguntan por el cupón, resueltas como si no hubiera; las demás quedan igual. */
    private static function conditions(string $text): string
    {
        if (preg_match('/\{%[^%]*\bcupon\b/', $text) !== 1) {
            return $text;
        }
        $parts = preg_split('/(\{%.*?%\})/s', (string) preg_replace('/\{%-?\s*assign\s+[^%]*\bcupon\.[^%]*%\}/', '', $text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $at = 0;

        return self::branch($parts, $at, false);
    }

    /**
     * @param  list<string>  $parts
     */
    private static function branch(array $parts, int &$at, bool $inside): string
    {
        $out = '';
        for (; $at < count($parts); $at++) {
            $part = $parts[$at];
            if (preg_match('/^\{%-?\s*(\w+)\s*(.*?)\s*-?%\}$/s', $part, $m) !== 1) {
                $out .= $part;

                continue;
            }
            if ($inside && in_array($m[1], ['elsif', 'else', 'endif', 'endunless'], true)) {
                return $out;
            }
            if (! in_array($m[1], ['if', 'unless'], true)) {
                $out .= $part;

                continue;
            }
            $branches = [];
            $source = $part;
            [$tag, $condition] = [$m[1], $m[2]];
            do {
                $at++;
                $body = self::branch($parts, $at, true);
                $branches[] = [$tag, $condition, $body];
                $close = $parts[$at] ?? '';
                $source .= $body.$close;
                preg_match('/^\{%-?\s*(\w+)\s*(.*?)\s*-?%\}$/s', $close, $m);
                [$tag, $condition] = [$m[1] ?? 'endif', $m[2] ?? ''];
            } while (in_array($tag, ['elsif', 'else'], true));
            $about = array_filter($branches, fn (array $b): bool => str_contains($b[1], 'cupon'));
            $out .= $about === [] ? $source : self::resolved($branches);
        }

        return $out;
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $branches */
    private static function resolved(array $branches): string
    {
        $kept = [];
        foreach ($branches as [$tag, $condition, $body]) {
            $truth = $tag === 'else' ? true : self::truth($condition);
            if ($tag === 'unless' && is_bool($truth)) {
                $truth = ! $truth;
            }
            if ($truth === false) {
                continue;
            }
            $kept[] = [$tag === 'unless' ? 'unless' : 'if', $truth, $body];
            if ($truth === true) {
                break;
            }
        }
        $out = '';
        foreach ($kept as $i => [$tag, $truth, $body]) {
            $out .= match (true) {
                $truth !== true => '{% '.($i === 0 ? $tag : 'elsif').' '.$truth.' %}',
                $i > 0 => '{% else %}',
                default => '',
            }.$body;
        }

        return $kept !== [] && $kept[0][1] !== true ? $out.'{% end'.$kept[0][0].' %}' : $out;
    }

    /** Lo que vale una condición sin cupón: sí, no, o lo que todavía depende de otros datos. */
    private static function truth(string $condition): bool|string
    {
        $or = [];
        foreach (preg_split('/\s+or\s+/', trim(html_entity_decode($condition, ENT_QUOTES))) ?: [] as $group) {
            $and = [];
            foreach (preg_split('/\s+and\s+/', $group) ?: [] as $atom) {
                if (! str_contains($atom, 'cupon')) {
                    $and[] = trim($atom);
                } elseif (preg_match('/==\s*(?:""|\'\'|nil|null|blank|empty|false)/', $atom) !== 1) {
                    continue 2;
                }
            }
            if ($and === []) {
                return true;
            }
            $or[] = implode(' and ', $and);
        }

        return $or === [] ? false : implode(' or ', $or);
    }

    /** El enlace sin el dato del cupón. */
    private static function link(string $url): string
    {
        if (! str_contains($url, 'cupon.')) {
            return $url;
        }
        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
        if (str_contains($base, 'cupon.')) {
            return '{{ tienda.url }}';
        }
        $parts = explode('#', $query, 2);
        [$query, $hash] = [$parts[0], $parts[1] ?? null];
        $and = str_contains($query, '&amp;') ? '&amp;' : '&';
        $kept = array_filter(explode($and, $query), fn (string $pair): bool => $pair !== '' && ! str_contains($pair, 'cupon.'));

        return $base.($kept !== [] ? '?'.implode($and, $kept) : '').($hash !== null && ! str_contains($hash, 'cupon.') ? '#'.$hash : '');
    }

    /** Un correo, texto por texto entre sus etiquetas. */
    private function blocks(string $markup): string
    {
        // Primero los atributos: el enlace pierde el dato del cupón y una imagen que lo anuncia se va.
        $markup = (string) preg_replace_callback('/\b(href|src|alt|title|background-url)=("[^"]*\bcupon\.[^"]*"|\'[^\']*\bcupon\.[^\']*\')/i',
            fn (array $m): string => $m[1].'='.$m[2][0].(in_array(strtolower($m[1]), ['alt', 'title'], true) ? '' : self::link(substr($m[2], 1, -1))).$m[2][0], $markup);
        $markup = (string) preg_replace_callback('~<(?:img|mj-image)\b'.self::ATTRIBUTES.'>(?:\s*</mj-image>)?~i',
            fn (array $m): string => preg_match('/\balt=("[^"]*"|\'[^\']*\')/i', $m[0], $alt) === 1 && $this->mentions(self::mask($alt[1])) ? self::GONE : $m[0], $markup);
        $markup = (string) preg_replace_callback('/&(?:[aeiounAEIOUN](?:acute|tilde|uml)|iexcl|iquest);/', fn (array $m): string => html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $markup);
        $parts = preg_split('~(<!--(?:(?!-->).)*-->|<style\b(?:(?!</style>).)*</style>|<mj-style\b(?:(?!</mj-style>).)*</mj-style>|</?(?:'.self::BLOCKS.')\b'.self::ATTRIBUTES.'>)~is', $markup, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$markup];
        $gone = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $parts[$i] = str_starts_with($part, '<!--') ? $this->comment($part) : $part;

                continue;
            }
            $parts[$i] = $this->run($part, $i > 0 && preg_match('/^<mj-button\b/i', $parts[$i - 1]) === 1 ? $parts[$i - 1] : null);
            if ($parts[$i] === self::GONE && trim(self::mask($part)) !== '') {
                $gone[] = $i;
            }
        }
        if ($this->left[0] < 3 && $gone !== []) {
            $parts[$gone[0]] = self::closing();
        }

        return $this->collapse(implode('', $parts));
    }

    /** El texto entre dos etiquetas de bloque. Un botón conserva su enlace y cambia de texto. */
    private function run(string $run, ?string $button): string
    {
        $mask = self::mask($run);
        if (trim($mask) === '' || str_contains($run, 'enlaces.')) {
            return $run;
        }
        $only = preg_match('~^\s*(?:<(?!a\b)\w[^>]*>\s*)*<a\b'.self::ATTRIBUTES.'>(?:(?!</?a\b).)*</a>(?:\s*</\w+>)*\s*$~is', $run) === 1;
        if ($button !== null || $only) {
            if (! $this->mentions($mask)) {
                return $run;
            }
            preg_match('~^(\s*(?:<[^>]+>\s*)*)(.*?)((?:\s*</[^>]+>)*\s*)$~s', $run, $m);

            return ($m[1] ?? '').self::label($button ?? $run).($m[3] ?? '');
        }
        $out = $this->lines($run, '/(<br\b[^>]*>)/i');
        if ($out === $run) {
            $this->left[0] += self::words((string) preg_replace('/X+/', ' ', $mask));

            return $run;
        }
        $rest = self::mask($out);
        if (trim($rest) === '' && stripos($out, '<img') === false) {
            return self::GONE;
        }
        $this->left[0] += self::words((string) preg_replace('/X+/', ' ', $rest));
        preg_match('/^\s*/', $run, $before);
        preg_match('/\s*$/', $run, $after);

        return ($before[0] ?? '').trim($out).($after[0] ?? '');
    }

    /** Los comentarios solo los lee Outlook: su botón dice lo mismo que el otro. */
    private function comment(string $comment): string
    {
        if (! str_starts_with($comment, '<!--[if') || ! $this->mentions(self::mask((string) preg_replace('/^<!--|-->$/', '', $comment)))) {
            return $comment;
        }
        $label = stripos($comment, 'roundrect') !== false ? self::label($comment) : '';

        return (string) preg_replace_callback('/(?<=>)[^<>]+(?=<)/', fn (array $m): string => trim($m[0]) !== '' && $this->mentions(self::mask($m[0])) ? $label : $m[0], $comment);
    }

    /** Quita los bloques que se quedaron sin nada. Una celda o una columna vacía se queda si las de al lado dicen algo. */
    private function collapse(string $markup): string
    {
        $empty = '((?:\s++|<!--(?:(?!-->).)*+-->|'.self::GONE.'|'.self::CELL.'[^'.self::CLOSE.']*+'.self::CLOSE.')*+)';
        do {
            $before = $markup;
            $markup = (string) preg_replace_callback('~<((?:'.self::CONTAINERS.'|td|th|mj-column))\b('.self::ATTRIBUTES.')>'.$empty.'</\1>~is', function (array $m): string {
                if (strpbrk($m[3], self::GONE.self::CELL) === false) {
                    return $m[0];
                }
                $cell = in_array(strtolower($m[1]), ['td', 'th', 'mj-column'], true) || str_contains($m[2], 'mj-column-');

                return $cell ? self::CELL.'<'.$m[1].$m[2].'></'.$m[1].'>'.self::CLOSE : self::GONE;
            }, $markup);
        } while ($markup !== $before);

        return str_replace([self::GONE, self::CELL, self::CLOSE], '', $markup);
    }
}
