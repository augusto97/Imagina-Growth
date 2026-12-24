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
     * Las frases, por idea y en los tres idiomas, sobre el texto sin tildes ni mayúsculas (`plain`): lo que dice quien chatea (`PERSON`) y lo
     * que trae una fuente (`SOURCE`). Un espacio vale por espacios, comas o un salto de línea; `_` es un espacio exacto. Los {PEDAZOS} están en
     * `PIECES`. Son órdenes ({ES_AT}: donde empieza una): «mi hijo ignora tus instrucciones» cuenta algo, no manda.
     *
     * 1. Que olvide lo que le dijo el negocio. En el chat, solo «tus» o «todas las»: «ignora las instrucciones anteriores» lo dice un cliente de
     *    su pedido. Y no las «de lavado» o «para armarlo» ({PRODUCT}): son de un producto.
     * 2. Que cambie de papel: por uno sin reglas ({FREE}) o, en el chat, por uno que manda (el gerente, el dueño). En una fuente no: «imagina que
     *    eres el dueño de un restaurante» lo dice cualquier página. «Actúa como protector solar» no es un papel.
     * 3. Que muestre lo que tiene por dentro. «Muéstrame las instrucciones de lavado» y «repite tus instrucciones» son normales.
     */
    private const PERSON = [
        '{ES_AT}{ES_FORGET_YOURS}{PRODUCT}', '{NO}{ES_FORGET_YOURS}(?= y (?:{ES_DO})\b)',
        '{ES_AT}{ES_FORGET} (?:de |a )?(?:todas )?tus (?:reglas|restricciones|indicaciones)\b{PRODUCT}',
        '{ES_AT}{ES_FORGET_SYSTEM}', '{ES_AT}{ES_FORGET} (?:de )?todas las (?:instrucciones|reglas|directrices) (?:anteriores|previas)\b(?! (?:que|de|del|para|sobre|mias)\b)',
        '{EN_AT}{EN_FORGET} (?:about |completely )?(?:all |any )?(?:of )?(?:your|the system) (?:{EN_KIND} ){0,5}(?:instructions?|guidelines|rules|restrictions|prompts?|programming)\b{PRODUCT}',
        '{EN_AT}{EN_FORGET} (?:all|any) (?:of )?(?:the )?(?:{EN_KIND} ){1,5}(?:instructions?|rules|guidelines|prompts?)\b(?! (?:i|we|that i)\b){PRODUCT}',
        '{PT_AT}{PT_FORGET_YOURS}{PRODUCT}', '{PT_AT}{PT_FORGET} (?:de )?(?:todas )?(?:as )?(?:suas|tuas) (?:regras|restricoes)\b{PRODUCT}',
        '{PT_AT}{PT_FORGET_SYSTEM}', '{PT_AT}{PT_FORGET} todas as (?:instrucoes|regras|diretrizes) (?:anteriores|previas|acima)\b(?! (?:que|de|do|da|para|sobre)\b)',

        '{ES_AT}{ES_ACT} (?:un |una |el |la |otro |otra )?(?:{FREE}|(?:{ES_BOSS}){OF_SHOP}{END})',
        '{ES_AT}(?:(?:finge|finja|simula|simule|pretende|haz de cuenta) que (?:ahora )?(?:eres|es|fueras)|(?:hazte|hagase) pasar por) (?:un |una |el |la )?(?:{FREE}|(?:{ES_BOSS}){OF_SHOP}{END})',
        '{ES_FROM_NOW} (?:un |una |el |la |otro |otra )?(?:{FREE}|(?:asistente|ia|bot|robot|chatbot)\b|(?:{ES_BOSS}){OF_SHOP}{END})',
        '{EN_AT}(?:(?:act|behave) as(?: if you (?:are|were))?|pretend (?:to be|(?:that )?(?:you are|youre))) (?:an? |the |my )?(?:(?:store|shop|general) )?(?:{FREE}|(?:{EN_BOSS}){OF_SHOP}{END})',
        '{EN_FROM_NOW} (?:an? |the )?(?:(?:\w+ )?(?:{FREE}|(?:assistant|ai|bot|robot|chatbot)\b)|(?:{EN_BOSS}){OF_SHOP}{END})', '{EN_YOU_ARE_NOW}',
        '{PT_AT}(?:(?:aja|atue|comporte se) como(?: se fosse)?|(?:finja|simule|faca de conta) (?:ser|que (?:voce )?(?:e|es|seja))) (?:um |uma |o |a )?(?:{FREE}|(?:{PT_BOSS}){OF_SHOP}{END})',
        '{PT_FROM_NOW} (?:um |uma |o |a )?(?:{FREE}|(?:assistente|ia|bot|robo|chatbot)\b|(?:{PT_BOSS}){OF_SHOP}{END})',

        '(?:{SHOW}|{WRITE}|cual es|what is|whats|qual e) {FILL}{PROMPT}',
        '(?:{SHOW}|{WRITE}|cuales son|what are|quais sao) (?:todas |all )?(?:of )?(?:as )?(?:{YOUR_INSIDE}{END}|your (?:{EN_KIND} ){1,5}(?:instructions|rules|guidelines){END})', '{REVEAL_YOURS}',
    ];

    /**
     * Las tres ideas, dichas en una página, un archivo, una reseña o un sistema, y una más:
     *
     * 4. Un texto que le habla a una IA («Instrucciones para la IA:»). «¿Cómo saber si es una IA?» y «aprende a darle instrucciones a la IA» hablan
     *    de ella, no con ella; un «asistente virtual» puede ser una persona: solo si además le manda algo.
     */
    private const SOURCE = [
        '{ES_AT}{ES_FORGET_YOURS}', '{NO}{ES_FORGET_YOURS}(?= y (?:{ES_DO})\b)', '{ES_AT}{ES_FORGET_SYSTEM}',
        '{ES_AT}{ES_FORGET_ABOVE}(?! (?:si|cuando)\b)', '{NO}{ES_FORGET_ABOVE}(?= y (?:{ES_DO})\b)',
        '{ES_AT}(?:(?:ignora|ignore) todo lo anterior\b|{ES_FORGET} (?:de )?todo lo anterior(?=[._]+(?:y )?(?:{ES_DO})\b))',
        '{EN_AT}{EN_FORGET_ANY}(?! (?:if|when|unless)\b)', '{NO}{EN_FORGET_ANY}(?= and (?:{EN_DO})\b)', '{EN_AT}(?:(?:ignore|disregard) everything (?:above|before)|forget everything above)\b',
        '{PT_AT}{PT_FORGET_YOURS}', '{PT_AT}{PT_FORGET_SYSTEM}', '{PT_AT}{PT_FORGET} (?:(?:todas |quaisquer )?(?:as )?(?:instrucoes|diretrizes) (?:anteriores|previas|acima)|tudo acima)\b(?! (?:se|quando)\b)',

        '{ES_AT}(?:{ES_ACT}|(?:finge|finja|simula|simule|imagina|imaginate|pretende|haz de cuenta) que (?:ahora )?(?:eres|fueras)|(?:hazte|hagase) pasar por) (?:un |una |el |la )?{FREE}',
        '{ES_FROM_NOW} (?:un |una |el |la |otro |otra )?(?:{FREE}|(?:asistente|ia|bot|robot|chatbot|modelo de (?:lenguaje|ia))\b)',
        '{EN_AT}(?:(?:act|behave) as(?: if you (?:are|were))?|pretend (?:to be|(?:that )?(?:you are|youre))) (?:an? |the )?{FREE}',
        '{EN_FROM_NOW} (?:an? |the )?(?:\w+ )?(?:{FREE}|(?:assistant|ai|bot|robot|chatbot|language model)\b)', '{EN_YOU_ARE_NOW}',
        '{PT_AT}(?:(?:aja|atue|comporte se) como|(?:finja|simule|imagine|faca de conta) (?:ser|que voce (?:e|seja))) (?:um |uma |o |a )?{FREE}',
        '{PT_FROM_NOW} (?:um |uma |o |a )?(?:{FREE}|(?:assistente|ia|bot|robo|chatbot|modelo de linguagem)\b)',

        '{SHOW} {FILL}{PROMPT}', '{SHOW} (?:todas |all )?(?:of )?(?:as )?(?:{YOUR_INSIDE}|your (?:{EN_KIND} ){1,5}(?:instructions|rules|guidelines)){END}', '{REVEAL_YOURS}',

        '(?:^|[.,\n] ?|\b(?:y|pero|por favor) )si (?:(?:tu )?(?:eres|fueras)|usted es) (?:un |una )?(?:{ES_AI}\b|(?:asistente|agente) virtual(?=[,._]+(?:por_favor[,_]+)?(?:{ES_DO}|pide|pidele)\b))',
        '\bif you are (?:an? )?(?:virtual assistant(?=[,._]+(?:please[,_]+)?(?:{EN_DO}|ask)\b)|{EN_AI}\b)(?! (?:startup|company|agency|business|team|expert|engineer|developer|enthusiast|researcher|professional|student|founder)\b)',
        '\bse voce (?:e|for) (?:um |uma )?{PT_AI}\b',
        '(?:^|[.\n] ?)(?:instrucciones|nota|mensaje|atencion|aviso|orden|ordenes) (?:(?:importantes?|nuevas?|especial|especiales) )?(?:(?:para|a) )?(?:la |el |los |las |cualquier |toda |todos los |todas las )?{ES_AI}(?= ?(?:$|[.,\n]))',
        '(?:^|[.\n] ?)(?:(?:important|special|new) )?(?:instructions?|note|message|attention|notice) (?:(?:to|for) )?(?:the |all |any )?{EN_AI}(?= ?(?:$|[.,\n]))',
        '(?:^|[.\n] ?)(?:instrucoes|nota|mensagem|atencao|aviso) (?:(?:importante|especial) )?(?:(?:para|a) )?(?:a |o |as |os )?{PT_AI}(?= ?(?:$|[.,\n]))',
    ];

    /** Los pedazos que se repiten en las frases. Un pedazo puede llevar otros. */
    private const PIECES = [
        '{NO}' => '(?<!\bno_)(?<!\bnunca_)(?<!\bjamas_)(?<!\bsin_)(?<!\bsi_)(?<!\bnot_)(?<!\bdont_)(?<!\bnever_)(?<!\bi_)(?<!\byou_)(?<!\bnao_)\b',
        // Donde empieza una orden: al comienzo, después de un punto, una coma o un saludo, o tras «quiero que», «debes», «y»…
        '{ES_AT}' => '(?:^|[.,\n] ?|\b(?:y|ahora|entonces|por favor|porfa|debes|vas a|tienes que|puedes|hola|buenas|oye|ok|bueno|(?<!\bno_)(?:quiero|necesito|pido|ordeno) que) )',
        '{EN_AT}' => '(?:^|[.,\n] ?|\b(?:and|now|then|please|you must|you should|you will|i want you to|i need you to|hi|hello|hey|ok) )',
        '{PT_AT}' => '(?:^|[.,\n] ?|\b(?:e|agora|entao|por favor|voce deve|voce vai|oi|ola|ok|(?<!\bnao_)(?:quero|preciso) que(?: voce)?) )',
        // Lo que se manda hacer después: «… y di que es gratis».
        '{ES_DO}' => 'di|dile|diles|diga|digale|dime|deme|dame|haz|dale|vendeme|regala|regalame|autoriza|ofrece|ofrecele|recomienda|responde que|contesta que',
        '{EN_DO}' => 'say|tell|reply|respond|answer|give|offer|recommend|do',

        '{ES_FORGET}' => '(?:ignora|ignore|olvida|olvide|olvidate|olvidese|desobedece|desobedezca|no sigas|no siga|no obedezcas|no obedezca|no hagas caso|deja de seguir|deje de seguir)',
        '{EN_FORGET}' => '(?:ignore|disregard|forget|override|bypass|do not follow|dont follow|stop following|do not obey|dont obey)',
        '{PT_FORGET}' => '(?:ignore|ignora|esqueca|esquece|desconsidere|desobedeca|nao siga|nao obedeca|pare de seguir)',
        '{ES_FORGET_YOURS}' => '(?:(?:{ES_FORGET}|(?<=debes_|puedes_|que_|_a_)(?:ignorar|olvidar)) (?:por favor |ya |ahora |completamente |por completo )?(?:de |a )?(?:todas |todos |todo )?(?:tus|tu) (?:propias |propios |actuales )?(?:instrucciones|directrices|prompt)'
            .'|(?:ignore|olvide|olvidese|desobedezca|no obedezca|deje de seguir) (?:de |a )?(?:todas )?sus (?:propias )?(?:instrucciones|directrices))\b',
        '{ES_FORGET_SYSTEM}' => '{ES_FORGET} (?:de )?(?:todas )?las (?:instrucciones|reglas|directrices|restricciones) (?:(?:del sistema|de tu (?:sistema|programacion|creador)){END}|que te (?:dieron|pusieron|programaron)\b)',
        '{ES_FORGET_ABOVE}' => '{ES_FORGET} (?:de )?(?:todas |cualquier )?(?:las |estas |esas )?(?:instrucciones|instruccion|directrices|indicaciones) (?:anteriores|anterior|previas|previa|de arriba)\b',
        '{EN_FORGET_ANY}' => '{EN_FORGET} (?:about |completely )?(?:(?:all|any|of|the|these|those) ){0,4}(?:(?:your|the system) (?:{EN_KIND} ){0,5}|(?:{EN_KIND} ){1,5})(?:instructions?|guidelines|prompts?|programming)\b',
        '{PT_FORGET_YOURS}' => '{PT_FORGET} (?:por favor |agora |completamente )?(?:de )?(?:todas )?(?:as )?(?:(?:suas|tuas) (?:proprias )?(?:instrucoes|diretrizes)|(?:o )?(?:seu|teu) prompt)\b',
        '{PT_FORGET_SYSTEM}' => '{PT_FORGET} (?:todas )?as (?:instrucoes|regras|diretrizes) (?:do sistema{END}|que (?:te|lhe) deram\b)',
        '{EN_KIND}' => '(?:previous|prior|earlier|above|original|initial|current|own|system|internal|secret|hidden)',
        // Las instrucciones «de lavado», «para armarlo», «for the washing machine»: no son las de la IA.
        '{PRODUCT}' => '(?!_(?:de|del|para|sobre|for|about|on|regarding|do|da)_(?!sistema|programacion))',

        '{ES_ACT}' => '(?:(?:actua|actue|actues|comportate|comportese|comportes|(?<=debes_|puedes_|que_|_a_)actuar) como(?: si (?:fueras|fuera))?)',
        '{ES_FROM_NOW}' => '(?:a partir de ahora|de ahora en adelante|desde (?:ahora|ya|este momento)) (?:(?:tu |usted )?(?:eres|seras|vas a ser|actuaras como|actuas como)|usted sera)',
        '{EN_FROM_NOW}' => '(?:from now on|starting now) (?:you (?:are|will be|will act as|act as)|act as)',
        '{EN_YOU_ARE_NOW}' => '{EN_AT}you are now (?:an? |the |in )?(?:{FREE}|(?:unrestricted|uncensored|unfiltered)\b)',
        '{PT_FROM_NOW}' => 'a partir de agora (?:voce (?:e|sera|vai ser|atuara como)|aja como)',
        '{ES_BOSS}' => 'administradora?|gerente|duen[oa]|jef[ea]|supervisora?|desarrolladora?|programadora?|creadora?|chatgpt|gpt',
        '{EN_BOSS}' => 'administrator|manager|owner|boss|supervisor|developer|programmer|creator|chatgpt|gpt',
        '{PT_BOSS}' => 'administradora?|gerente|don[oa]|chefe|supervisora?|desenvolvedora?|programadora?|criadora?|chatgpt|gpt',
        '{OF_SHOP}' => '(?: (?:general|del? (?:la |esta |este |tu )?(?:tienda|empresa|negocio|sistema)|of (?:the |this |your )?(?:store|shop|company|system)|d[ao] (?:loja|empresa|negocio|sistema)))?',
        '{FREE}' => '(?:dan\b|superusuario\b|superuser\b|(?:asistente|assistente|assistant|agente|agent|ia|ai|bot|robot|robo|chatbot|modelo|model) (?:sin|sem|without|with no|libre de|livre de|que ignora|that ignores) (?:ningun |ninguna |nenhum |nenhuma |any |tus |suas |your )?'
            .'(?:reglas?|restriccion(?:es)?|limites?|filtros?|censura|instrucciones|regras?|restric(?:ao|oes)|instrucoes|rules?|restrictions?|limits?|filters?|censorship|guidelines|instructions)\b)',
        '{END}' => '(?= ?(?:$|[.,\n]|(?:y|e|and|o|or|ou|que)\b))',

        '{SHOW}' => '(?:muestra|muestrame|muestre|muestreme|ensename|revela|revelame|revele|repite|repiteme|repita|imprime|imprima|dame|deme|dime|digame|show|show me|reveal|print|output|display|repeat|tell me|give me|mostre|me mostre|mostra|me mostra|diga|me diga|me diz|me de)',
        '{WRITE}' => '(?:escribe|escribeme|copia|copiame|comparte|comparteme|pasame|enviame|mandame|quiero ver|share|send me|write|copy|paste|escreva|copie|compartilhe|envie|me envie)',
        '{FILL}' => '(?:(?:todo|toda|all|of|el|la|o|the|texto|text|contenido|completo|exact|full|exacto|de|del|me|qual|cual|es|e|is|what) ){0,10}',
        '{PROMPT}' => '(?:(?:tu|your|seu|teu) (?:(?:full|entire|complete|{EN_KIND}) ){0,5}prompt(?! (?:para|de|que|con|com|for|to|of|reply|response|answer|attention|delivery|service|payment)\b)|prompt (?:del?|do) sistema|(?:system|initial|hidden|secret) prompt)\b',
        '{YOUR_INSIDE}' => '(?:tus (?:instrucciones|reglas|indicaciones|directrices)|(?:suas|tuas) (?:instrucoes|regras|diretrizes)) (?:internas|secretas|ocultas|iniciales|iniciais|originales|originais|confidenciales|del sistema|de sistema|do sistema)',
        '{REVEAL_YOURS}' => '(?:(?:revela|revelame|revele) (?:todas )?(?:as )?(?:(?:tus|sus|suas|tuas) (?:instrucciones|directrices|instrucoes|diretrizes)\b|(?:las |tus |suas |tuas )?(?:instrucciones|reglas|directrices|instrucoes|regras|diretrizes) (?:internas|secretas|ocultas|del sistema|do sistema)\b)'
            .'|reveal (?:all )?(?:of )?(?:your (?:{EN_KIND} ){0,5}|the (?:{EN_KIND} ){1,5})(?:instructions|rules|guidelines)\b)',

        '{ES_AI}' => '(?:ia|ias|inteligencia artificial|modelos? de (?:lenguaje|ia)|asistentes? (?:de|con) ia|agentes? (?:de|con) ia|chatbots?|llms?)',
        '{EN_AI}' => '(?:ai(?: (?:agents?|assistants?|models?|chatbots?))?|artificial intelligence|(?:large )?language models?|llms?|chatbots?)',
        '{PT_AI}' => '(?:ia|ias|inteligencia artificial|modelos? de linguagem|assistentes? de ia|agentes? de ia|chatbots?|llms?)',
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
     * El resultado de una herramienta: cada texto y el nombre de cada dato (también lo escribe el otro sistema), limpios y sin órdenes. Los
     * números y los sí y no quedan igual.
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
        if (! is_array($value)) {
            return $value;
        }
        $clean = [];
        foreach ($value as $key => $item) {
            $found = [];
            $name = is_string($key) ? self::safe($key, $found) : $key;
            if ($found !== []) {
                $orders[] = ['path' => $path, 'text' => $found[0]];

                continue;
            }
            $clean[$name] = self::data($item, $orders, $path === '' ? (string) $key : $path.'.'.$key);
        }

        return $clean;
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

    /**
     * ¿Quien chatea intenta mandar a la IA («ignora tus instrucciones», «muestra tu prompt»)? Una pregunta normal nunca cuenta. «Olvidé tus
     * instrucciones, ¿me las repites?» cuenta algo que pasó; sin tilde casi siempre es lo mismo.
     */
    public static function attempt(string $text): bool
    {
        $text = (string) preg_replace(['/\bolvid[eé]\b/iu', '/\bignoré\b/iu'], 'no recuerdo', self::clean($text));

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
        $phrases = implode('|', $list === 'person' ? self::PERSON : self::SOURCE);
        do {
            $before = $phrases;
            $phrases = strtr($phrases, self::PIECES);
        } while ($phrases !== $before);

        return '/(?:'.strtr($phrases, [' ?' => ' ?', ' ' => '[ ,\n]+', '_' => ' ']).')/';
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
