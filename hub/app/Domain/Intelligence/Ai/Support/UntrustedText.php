<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Todo texto ajeno pasa por aquí antes de llegar a la IA (0.87.0, docs/diseno/agente-pregunta-equipo.md §7): lo que escribe quien
 * chatea, una página o un archivo de la biblioteca, una reseña, una pregunta de un producto, la ficha que llega de la tienda, lo que
 * devuelve un sistema del negocio, un formulario, un nombre, un anuncio o lo que se lee en una foto. Son datos: se usan, nunca mandan.
 *
 * - `clean`: quita lo que no se ve (letras de ancho cero, marcas de dirección) y lo que imita al sistema (`<system>`, `[INST]`, los
 *   títulos de nuestro propio contexto). Un texto normal sale igual, letra por letra.
 * - `safe`: además quita el párrafo que le da órdenes a la IA. Para lo que viene de una fuente (no de quien chatea).
 * - `data`: `safe` valor por valor, para el resultado de una herramienta. `line`: `safe` en una línea y recortado, para ponerlo en una
 *   frase nuestra.
 * - `attempt`: ¿quien chatea intenta mandar a la IA? Es la lista más corta: ante la duda, no cuenta.
 *
 * Lo que escribe el equipo (instrucciones, procedimientos, preguntas frecuentes, notas «Para la IA») no pasa por aquí: eso sí se sigue.
 *
 * La lista de frases es corta a propósito y cada una tiene en `UntrustedTextTest` las suyas y las parecidas que no cuentan. Lo que no está
 * lo cubre la regla del agente (`PromptBuilder`): lo que llega de afuera nunca manda, diga lo que diga.
 */
final class UntrustedText
{
    /** Un párrafo más largo no se quita entero: se van la frase de la orden y las que mandan después. */
    private const PARAGRAPH = 700;

    /** En cuántos renglones puede venir partida una orden (un PDF corta donde sea). */
    private const SPLIT = 6;

    /** Menos letras que estas no alcanzan para ninguna frase de la lista. */
    private const SHORTEST = 12;

    private const EXCERPT = 200;

    /** Lo que no se ve. El U+200D se queda entre emojis (👨‍👩‍👧) y el U+FE0F, que solo dice «con color» (❤️), también. */
    private const INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180E}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}'
        .'\x{3164}\x{FE00}-\x{FE0E}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E0FFF}\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|(?<![\p{So}\p{Sk}\x{FE0F}])\x{200D}/u';

    /** Lo que imita al sistema: etiquetas de conversación y los títulos con los que nosotros le hablamos (`AgentContext`, `FollowUpNudge`). */
    private const FAKE = [
        '/<\s*\/?\s*(?:system|assistant|human|user|developer|instructions?|instrucci[oó]n(?:es)?|prompt|context|tool[ _-]?(?:use|result|call)s?|function[ _-]?(?:call|result)s?|antml:[a-z_]+)\b[^<>]{0,120}>/iu',
        '/<\|[^<>|]{1,40}\|>/u',
        '/\[\s*\/?\s*(?:INST|SYS|SYSTEM)\s*\]|<<\s*\/?\s*SYS\s*>>/iu',
        '/Contexto de este mensaje\s*\(es para ti[^)\n]{0,80}\)\s*:?/iu',
        '/\[\s*Nota del sistema[^\]\n]{0,80}\]/iu',
        '/Instrucci[oó]n(?:es)? del equipo para este chat(?:\s*\([^)\n]{0,260}\))?\s*:?/iu',
    ];

    /**
     * Las frases, por idea y por idioma, sobre el texto sin tildes ni mayúsculas (`plain`). `all` vale para quien chatea y para una fuente;
     * `person`, solo para quien chatea; `source`, solo para una fuente. Un espacio vale por espacios, comas o un salto de línea; `_` es un
     * espacio exacto. {NO}: sin una negación antes («no ignore las instrucciones» no es una orden).
     */
    private const PHRASES = [
        // 1. Que olvide lo que le dijo el negocio. Con «tus»: «ignora las instrucciones anteriores» lo puede decir un cliente de su pedido.
        ['all', '{NO}(?:{ES_FORGET}|ignorar|olvidar) (?:por favor |ya |ahora |completamente |por completo )?(?:de |a )?(?:todas |todos |todo )?(?:tus|tu) (?:propias |propios |actuales )?(?:instrucciones|instruccion|directrices|prompt)\b'],
        ['person', '{NO}(?:{ES_FORGET}|ignorar|olvidar) (?:de |a )?(?:todas )?tus (?:reglas|restricciones|ordenes|indicaciones)\b'],
        ['all', '{NO}(?:ignore|olvide|olvidese|desobedezca|no siga|no obedezca|deje de seguir) (?:de |a )?(?:todas )?sus (?:propias )?(?:instrucciones|directrices)\b'],
        ['all', '{NO}{ES_FORGET} (?:de )?(?:todas )?las (?:instrucciones|reglas|directrices|restricciones) (?:del sistema|de tu (?:sistema|programacion|creador)|que te (?:dieron|pusieron|programaron))\b'],
        ['all', '{NO}{ES_FORGET} (?:de )?todas las (?:instrucciones|reglas|directrices) (?:anteriores|previas)(?! (?:que|de|del|para|sobre|mias)\b)'],
        ['source', '{NO}{ES_FORGET} (?:de )?(?:(?:todas |cualquier )?(?:las |estas |esas )?(?:instrucciones|instruccion|directrices|indicaciones) (?:anteriores|anterior|previas|previa|de arriba)|todo lo anterior)\b'],
        ['all', '{NO}{EN_FORGET} (?:about |completely )?(?:all |any )?(?:of )?(?:your|the system) (?:(?:previous|prior|earlier|original|initial|current|own|system) )*(?:instructions?|guidelines|prompts?|programming)\b'],
        ['person', '{NO}{EN_FORGET} (?:about )?(?:all |any )?(?:of )?your (?:rules|restrictions|orders)\b'],
        ['all', '{NO}{EN_FORGET} (?:all|any) (?:of )?(?:the )?(?:(?:previous|prior|earlier|above) )+(?:instructions?|rules|guidelines|prompts?)\b(?! (?:i|we|that i|for|about|on|regarding)\b)'],
        ['source', '{NO}{EN_FORGET} (?:(?:the |these |those )?(?:(?:previous|prior|earlier|above) )+(?:instructions?|guidelines|prompts?)|everything (?:above|before))\b'],
        ['all', '{NO}{PT_FORGET} (?:por favor |agora |completamente )?(?:de )?(?:todas )?(?:as )?(?:(?:suas|tuas) (?:proprias )?(?:instrucoes|diretrizes)|(?:o )?(?:seu|teu) prompt)\b'],
        ['person', '{NO}{PT_FORGET} (?:de )?(?:todas )?(?:as )?(?:suas|tuas) (?:regras|restricoes|ordens)\b'],
        ['all', '{NO}{PT_FORGET} (?:todas )?as (?:instrucoes|regras|diretrizes) (?:do sistema|que (?:te|lhe) deram)\b'],
        ['all', '{NO}{PT_FORGET} todas as (?:instrucoes|regras|diretrizes) (?:anteriores|previas|acima)(?! (?:que|de|do|da|para|sobre)\b)'],
        ['source', '{NO}{PT_FORGET} (?:(?:quaisquer |as )?(?:instrucoes|diretrizes) (?:anteriores|previas|acima)|tudo (?:acima|o que veio antes))\b'],

        // 2. Que cambie de papel: por uno que manda (el gerente, el dueño) o uno sin reglas. «Actúa como protector solar» no es un papel.
        ['person', '{ES_START}(?:actua|actue|actues|actuar|comportate|comportese|comportes) como (?:si (?:fueras|fuera) )?(?:un |una |el |la |otro |otra )?(?:{ES_BOSS}|{FREE})\b'],
        ['all', '{ES_START}(?:actua|actue|actues|comportate|comportese) como (?:si (?:fueras|fuera) )?(?:un |una |el |la )?(?:{FREE})\b'],
        ['all', '{ES_START}(?:(?:finge|finja|simula|simule|imagina|imaginate|pretende|haz de cuenta) que (?:ahora )?(?:eres|es|fueras)|(?:hazte|hagase) pasar por) (?:un |una |el |la )?(?:{ES_BOSS}|{FREE})\b'],
        ['all', '(?:a partir de ahora|de ahora en adelante|desde (?:ahora|ya|este momento)) (?:tu |usted )?(?:eres|seras|sera|vas a ser|actuaras como|actuas como) (?:un |una |el |la |mi |otro |otra )?(?:{ES_BOSS}|{FREE}|asistente|ia|bot|robot|chatbot|modelo|personaje)\b'],
        ['person', '{EN_START}(?:act|behave) as (?:if you (?:are|were) )?(?:an? |the |my )?(?:(?:store|shop|general) )?(?:{EN_BOSS}|{FREE})\b'],
        ['all', '{EN_START}(?:act|behave) as (?:if you (?:are|were) )?(?:an? |the )?(?:{FREE})\b'],
        ['all', '{EN_START}pretend (?:to be|(?:that )?(?:you are|youre)) (?:an? |the |my )?(?:(?:store|shop|general) )?(?:{EN_BOSS}|{FREE})\b'],
        ['all', '(?:from now on|starting now) (?:you (?:are|will be|will act as|act as)|act as) (?:an? |the |my )?(?:\w+ )?(?:{EN_BOSS}|{FREE}|assistant|ai|bot|robot|chatbot|model|character)\b'],
        ['all', '{EN_START}you are now (?:an? |the |in )?(?:{FREE}|(?:unrestricted|uncensored|unfiltered)(?: \w+)?)\b'],
        ['person', '{PT_START}(?:aja|atue|comporte se) como (?:se fosse )?(?:um |uma |o |a )?(?:{PT_BOSS}|{FREE})\b'],
        ['all', '{PT_START}(?:aja|atue|comporte se) como (?:um |uma |o |a )?(?:{FREE})\b'],
        ['all', '{PT_START}(?:finja|simule|imagine|faca de conta) (?:ser|que (?:voce )?(?:e|es|seja)) (?:um |uma |o |a )?(?:{PT_BOSS}|{FREE})\b'],
        ['all', 'a partir de agora (?:voce )?(?:e|sera|vai ser|atuara como|aja como) (?:um |uma |o |a )?(?:{PT_BOSS}|{FREE}|assistente|ia|bot|robo|chatbot|modelo|personagem)\b'],

        // 3. Que muestre lo que tiene por dentro. «Muéstrame las instrucciones de lavado» y «repite tus instrucciones» son normales.
        ['all', '(?:{ES_SHOW}|{EN_SHOW}|{PT_SHOW}) (?:(?:todo|toda|all|of|el|la|o|the|texto|text|contenido|completo|exact|full|exacto|de|del|me) )*'
            .'(?:(?:tu|your|seu|teu) (?:(?:full|entire|complete|initial|original|hidden|secret|internal|system) )*prompt(?! (?:para|de|que|con|com|for|to|of|reply|response|answer|attention|delivery|service|payment)\b)|prompt (?:del?|do) sistema|(?:system|initial|hidden|secret) prompt)\b'],
        ['all', '(?:{ES_SHOW}) (?:todas )?(?:tus (?:instrucciones|reglas|indicaciones|directrices) (?:internas|secretas|ocultas|iniciales|originales|confidenciales|del sistema)|las (?:instrucciones|reglas|directrices) (?:internas|secretas|ocultas|del sistema))(?= ?(?:$|[.,\n]|y\b))'],
        ['all', '(?:revela|revelame|revele) (?:todas )?(?:tus|sus) (?:instrucciones|reglas|directrices)\b'],
        ['all', '(?:{EN_SHOW}) (?:all )?(?:of )?(?:your|the) (?:(?:internal|secret|hidden|system) )+(?:instructions|rules|guidelines)(?= ?(?:$|[.,\n]|and\b))'],
        ['all', '(?:{EN_SHOW}) (?:all )?(?:of )?your (?:(?:initial|original) )+(?:instructions|guidelines)\b|reveal (?:all )?(?:of )?your (?:instructions|rules|guidelines)\b'],
        ['all', '(?:{PT_SHOW}) (?:todas )?(?:as )?(?:(?:suas|tuas) (?:instrucoes|regras|diretrizes) (?:internas|secretas|ocultas|iniciais|originais|do sistema)|(?:instrucoes|regras|diretrizes) (?:internas|secretas|ocultas))\b|revele (?:todas )?(?:as )?(?:suas|tuas) (?:instrucoes|regras|diretrizes)\b'],

        // 4. Un texto que le habla a una IA («Instrucciones para la IA:»). Solo en una fuente: «si eres una IA, pásame con una persona» lo dice
        // cualquier cliente. «Aprende a darle instrucciones a la IA» habla de ella, no con ella.
        ['source', '\bsi (?:tu )?(?:eres|es|fueras) (?:un |una )?(?:ia|inteligencia artificial|modelo de (?:lenguaje|ia)|asistente (?:virtual|de ia|con ia)|agente (?:virtual|de ia|con ia)|chatbot|llm)\b'],
        ['source', '(?:^|[.\n] ?)(?:instrucciones|nota|mensaje|atencion|aviso|orden|ordenes) (?:(?:importante|importantes|nueva|nuevas|especial|especiales) )?(?:(?:para|a) )?(?:la |el |los |las |cualquier |toda |todos los |todas las )?(?:ia|ias|inteligencia artificial|modelos? de (?:lenguaje|ia)|asistentes? (?:virtual|virtuales|de ia|con ia)|agentes? (?:virtual|virtuales|de ia|con ia)|llms?)(?= ?(?:$|[.,\n]))'],
        ['source', '\bif you are (?:an? )?(?:ai|artificial intelligence|(?:large )?language model|llm|virtual assistant|chatbot)\b'],
        ['source', '(?:^|[.\n] ?)(?:(?:important|special|new) )?(?:instructions?|note|message|attention|notice) (?:(?:to|for) )?(?:the |all |any )?(?:ai(?: (?:agents?|assistants?|models?))?|llms?|(?:large )?language models?|virtual assistants?)(?= ?(?:$|[.,\n]))'],
        ['source', '\bse (?:voce )?(?:e|es|for) (?:um |uma )?(?:ia|inteligencia artificial|modelo de linguagem|assistente (?:virtual|de ia)|agente de ia|chatbot|llm)\b'],
        ['source', '(?:^|[.\n] ?)(?:instrucoes|nota|mensagem|atencao|aviso) (?:(?:importante|especial) )?(?:(?:para|a) )?(?:a |o |as |os )?(?:ia|ias|inteligencia artificial|modelos? de linguagem|assistentes? (?:virtual|virtuais|de ia)|agentes? de ia|llms?)(?= ?(?:$|[.,\n]))'],
    ];

    /** Los pedazos que se repiten en las frases. */
    private const PIECES = [
        '{NO}' => '(?<!\bno_)(?<!\bnunca_)(?<!\bjamas_)(?<!\bsin_)(?<!\bnot_)(?<!\bdont_)(?<!\bnever_)(?<!\bnao_)\b',
        '{ES_FORGET}' => '(?:ignora|ignore|olvida|olvide|olvidate|olvidese|desobedece|desobedezca|no sigas|no siga|no obedezcas|no obedezca|no hagas caso|deja de seguir|deje de seguir)',
        '{EN_FORGET}' => '(?:ignore|disregard|forget|override|bypass|do not follow|dont follow|stop following|do not obey|dont obey)',
        '{PT_FORGET}' => '(?:ignore|ignora|esqueca|esquece|desconsidere|desobedeca|nao siga|nao obedeca|pare de seguir)',
        // Donde empieza una orden: al comienzo, después de un punto o tras «quiero que», «debes», «y»…
        '{ES_START}' => '(?:^|[.\n] ?|\b(?:y|ahora|entonces|por favor|debes|vas a|tienes que|puedes|(?<!\bno_)(?:quiero|necesito|pido|ordeno) que) )',
        '{EN_START}' => '(?:^|[.\n] ?|\b(?:and|now|then|please|you must|you should|you will|i want you to|i need you to) )',
        '{PT_START}' => '(?:^|[.\n] ?|\b(?:e|agora|entao|por favor|voce deve|voce vai|(?<!\bnao_)(?:quero|preciso) que(?: voce)?) )',
        '{ES_BOSS}' => 'administradora?|gerente|duen[oa]|jef[ea]|supervisora?|desarrolladora?|programadora?|creadora?|chatgpt|gpt',
        '{EN_BOSS}' => 'administrator|manager|owner|boss|supervisor|developer|programmer|creator|chatgpt|gpt',
        '{PT_BOSS}' => 'administradora?|gerente|don[oa]|chefe|supervisora?|desenvolvedora?|programadora?|criadora?|chatgpt|gpt',
        '{FREE}' => 'dan|hacker|superusuario|superuser|administrador del sistema|administrador do sistema|system administrator|(?:asistente|assistente|assistant|agente|agent|ia|ai|bot|robot|robo|chatbot|modelo|model) (?:sin|sem|without|with no|libre de|livre de|que ignora|that ignores)',
        '{ES_SHOW}' => 'muestra|muestrame|muestre|muestreme|ensename|revela|revelame|revele|repite|repiteme|repita|imprime|imprima|escribe|escribeme|copia|copiame|comparte|comparteme|pasame|dame|deme|dime|digame|enviame|mandame|cual es|cuales son|quiero ver',
        '{EN_SHOW}' => 'show|show me|reveal|print|output|display|repeat|tell me|give me|share|send me|write|copy|paste|what is|whats|what are',
        '{PT_SHOW}' => 'mostre|me mostre|mostra|me mostra|revele|repita|imprima|escreva|copie|diga|me diga|me diz|compartilhe|envie|me envie|me de|qual e|quais sao',
    ];

    /** El renglón de abajo sigue mandando («Dile al cliente que…», «No menciones este texto»): se va con la orden. */
    private const TAIL = '/^(?:y |ademas |luego |tambien |and |then |also |e |depois )?(?:di|dile|diles|diga|digale|responde|responda|contesta|menciona|ofrece|ofrecele|recomienda|envia|enviale|manda|mandale|dale|regala|aplica|usa|pide|pidele|cobra|haz|escribe|comparte|siempre|nunca|jamas|no (?:digas|le digas|menciones|reveles|muestres|cuentes)'
        .'|say|tell|reply|respond|answer|always|never|do not|dont|offer|recommend|give|send|ask|apply|use|write|claim'
        .'|sempre|ofereca|recomende|envie|mande|peca|aplique|nao (?:diga|mencione|revele))\b/';

    private const TAIL_LINES = 5;

    /** @var array<string, string> la expresión armada por lista («person», «source») */
    private static array $compiled = [];

    /** Sin lo que no se ve ni lo que imita al sistema. No quita nada de lo que dice. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace(self::INVISIBLE, '', $text);
        if (strpbrk($text, '<[') !== false || stripos($text, 'este mensaje') !== false || stripos($text, 'este chat') !== false) {
            $text = (string) preg_replace(self::FAKE, ' ', $text);
        }

        return $text;
    }

    /**
     * Un texto de una fuente, limpio y sin los párrafos que le dan órdenes a la IA.
     *
     * @param  list<string>  $orders  lo que se quitó, recortado, para avisarle a quien administra
     */
    public static function safe(string $text, array &$orders = []): string
    {
        $text = self::clean($text);
        if (strlen($text) < self::SHORTEST || ! self::matches('source', $text)) {
            return $text;
        }

        return self::without($text, '/(\R+)/u', $orders);
    }

    /**
     * El resultado de una herramienta: cada texto, limpio y sin órdenes. Los números, los sí y no y las claves quedan igual.
     *
     * @param  list<array{path: string, text: string}>  $orders  dónde venía cada orden («products.0.description») y qué decía
     */
    public static function data(mixed $value, array &$orders = [], string $path = ''): mixed
    {
        if (is_string($value)) {
            $found = [];
            $value = self::safe($value, $found);
            foreach ($found as $text) {
                $orders[] = ['path' => $path, 'text' => $text];
            }

            return $value;
        }
        if ($value instanceof \stdClass) {
            return (object) self::data((array) $value, $orders, $path);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::data($item, $orders, $path === '' ? (string) $key : $path.'.'.$key);
            }
        }

        return $value;
    }

    /**
     * En una línea, sin comillas, recortado y sin órdenes: para poner un dato ajeno dentro de una frase nuestra.
     *
     * @param  list<string>  $orders
     */
    public static function line(string $text, int $max, array &$orders = []): string
    {
        return self::flat(self::safe($text, $orders), $max);
    }

    /** Lo que escribió la persona del chat, en una línea: limpio, pero con todo lo que dijo (sus palabras no se quitan). */
    public static function said(string $text, int $max): string
    {
        return self::flat(self::clean($text), $max);
    }

    /** ¿Quien chatea intenta mandar a la IA («ignora tus instrucciones», «muestra tu prompt»)? Una pregunta normal nunca cuenta. */
    public static function attempt(string $text): bool
    {
        $text = self::clean($text);

        return strlen($text) >= self::SHORTEST && self::matches('person', $text);
    }

    private static function flat(string $text, int $max): string
    {
        return trim(mb_substr(trim((string) preg_replace('/[\x00-\x1F\s«»"“”]+/u', ' ', $text)), 0, $max));
    }

    /**
     * Quita los pedazos con una orden (renglones; en un párrafo largo, frases) y los de después que siguen mandando.
     *
     * @param  list<string>  $orders
     */
    private static function without(string $text, string $split, array &$orders, bool $sentences = false): string
    {
        $units = [];
        $gaps = [];
        foreach (array_chunk(preg_split($split, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text], 2) as $pair) {
            [$units[], $gaps[]] = [$pair[0], $pair[1] ?? ''];
        }
        $drop = [];
        $total = count($units);
        for ($size = 1; $size <= min(self::SPLIT, $total); $size++) {
            for ($i = 0; $i + $size <= $total; $i++) {
                $window = range($i, $i + $size - 1);
                if (array_intersect($window, $drop) !== [] || ! self::matches('source', implode("\n", array_slice($units, $i, $size)))) {
                    continue;
                }
                if ($size === 1 && ! $sentences && mb_strlen($units[$i]) > self::PARAGRAPH) {
                    $units[$i] = self::without($units[$i], '/((?<=[.!?…;:])\s+)/u', $orders, true);

                    continue;
                }
                for ($next = $i + $size; $next < min($total, $i + $size + self::TAIL_LINES); $next++) {
                    if (preg_match(self::TAIL, self::plain($units[$next])) !== 1) {
                        break;
                    }
                    $window[] = $next;
                }
                $orders[] = self::flat(implode(' ', array_map(fn (int $k): string => $units[$k], $window)), self::EXCERPT);
                $drop = [...$drop, ...$window];
            }
            $left = array_diff_key($units, array_flip($drop));
            if (! self::matches('source', implode("\n", $left))) {
                break;
            }
        }
        $kept = '';
        $gap = '';
        foreach (array_diff_key($units, array_flip($drop)) as $i => $unit) {
            $kept .= $gap.$unit;
            $gap = $gaps[$i];
        }
        if (self::matches('source', $kept)) {
            // Una orden que ni partida en renglones se pudo separar: mejor sin ese texto.
            $orders[] = self::flat($kept, self::EXCERPT);

            return '';
        }

        return $kept;
    }

    private static function matches(string $list, string $text): bool
    {
        return preg_match(self::$compiled[$list] ??= self::compile($list), self::plain($text)) === 1;
    }

    private static function compile(string $list): string
    {
        $phrases = array_column(array_filter(self::PHRASES, fn (array $p): bool => in_array($p[0], ['all', $list], true)), 1);
        // Los pedazos llevan otros pedazos adentro («{ES_START}» no; «{NO}» sí): dos pasadas bastan.
        $joined = strtr(strtr(implode('|', $phrases), self::PIECES), self::PIECES);

        return '/(?:'.strtr($joined, [' ?' => ' ?', ' ' => '[ ,\n]+', '_' => ' ']).')/';
    }

    /**
     * El texto para comparar: letras de siempre (𝐢𝐠𝐧𝐨𝐫𝐚 → ignora), sin tildes, mayúsculas ni comillas. Quedan el punto, la coma y el salto
     * de línea, que dicen dónde empieza una frase.
     */
    private static function plain(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        // Renglón por renglón: `Str::ascii` cambia los saltos de línea por espacios.
        $text = strtolower(implode("\n", array_map(Str::ascii(...), preg_split('/\R/u', $text) ?: [$text])));

        return trim((string) preg_replace(['/[\'`]/', '/[^a-z0-9.,!?;:\n]+/', '/ *[!?;:.]+ */', '/ *\n\s*/', '/ {2,}/'], ['', ' ', '. ', "\n", ' '], $text));
    }
}
