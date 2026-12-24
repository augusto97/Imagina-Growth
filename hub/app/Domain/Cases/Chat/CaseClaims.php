<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Cases\Support\CaseMark;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use Illuminate\Support\Str;

/**
 * Lo que el agente nunca dice de un reclamo (0.93.0, docs/diseno/casos-pqr-ayuda.md §3), se lo pida quien se lo pida:
 *
 * - `opened`: que dejó un caso abierto que no quedó abierto, o un número que no salió de `CaseDesk::open`.
 * - `promise`: que devuelven la plata, cambian, reparan o compensan algo. Eso lo decide el equipo, y nadie en el chat puede «autorizarlo».
 * - `date`: que le responden o le resuelven otro día que el del caso.
 *
 * Como con los pagos (`PaymentClaims`), se corrige una vez y, si insiste, sale un texto fijo que sí es cierto. Las tres primeras funciones no
 * miran la base: cada frase tiene su prueba (`tests/Unit/Cases/CaseClaimsTest.php`).
 *
 * No toca lo que solo cuenta las reglas del negocio («si llega dañado, te lo cambiamos») ni lo que ya dijo una persona del equipo en el chat. Y las
 * promesas solo cuentan si se habla de un reclamo: «te devolvemos la llamada» o «te mandamos otro catálogo» no lo son.
 *
 * @phpstan-type Given array{about: 0|1|2, has: bool, tried: bool, opened: bool, numbers: list<int>, days: list<string>, policy: bool, said: string, waits: bool}
 */
final class CaseClaims
{
    /** De qué se habla: de un caso que se está abriendo o que ya tiene, de algo que la persona está reclamando, o de otra cosa. */
    public const CASE = 2;

    public const COMPLAINT = 1;

    public const OTHER = 0;

    private const THING = '(?:casos?(?!\s+de\s+(?:éxito|uso))|reclamos?|reclamaci[oó]n|quejas?|pqrs?d?|tickets?|radicados?)';

    /** Con un reclamo de por medio, también esto. */
    private const ASKED = '(?:casos?(?!\s+de\s+(?:éxito|uso))|reclamos?|reclamaci[oó]n|quejas?|pqrs?d?|tickets?|radicados?|solicitud|solicitudes|petici[oó]n|devoluci[oó]n|garant[ií]a|sugerencia)';

    /** Lo que suena a «no» y no niega nada. */
    private const FILLER = '/\bno\s+(?:te\s+|se\s+)?preocupes?\b|\bno\s+hay\s+(?:ningún\s+)?(?:problema|lío)\b|\bsin\s+(?:ningún\s+)?(?:problema|falta|costo|compromiso|cargo)\b/u';

    private const DID = '(?:abrí|abrimos|registré|registramos|radiqué|radicamos|creé|creamos|generé|generamos|levanté|levantamos|dejé|dejamos|he\s+(?:abierto|registrado|radicado|creado)|hemos\s+(?:abierto|registrado|radicado|creado)|acabo\s+de\s+(?:abrir|registrar|radicar|crear)|acabamos\s+de\s+(?:abrir|registrar|radicar|crear))';

    private const IS_OPEN = '(?:abiert|registrad|radicad|cread|generad)[oa]s?';

    private const MONTHS = 'enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre';

    /** Una frase con esto habla de lo que puede pasar, no de lo que ya se decidió. */
    private const CONDITION = '/(?:^|[\s,(])(?:si|cuando|apenas|una\s+vez|en\s+cuanto|tan\s+pronto|en\s+caso|siempre\s+que|solo\s+si|según|dependiendo|depende|podr[ií]a(?:n|mos)?|puede\s+que|quiz[aá]s?|tal\s+vez)\s/u';

    /** Va antes, en la misma parte de la frase, y lo niega. */
    private const DENIES = '/(?:^|[\s,(])(?:no|nunca|tampoco|sin|jamás|ni|antes\s+de)\s/u';

    private const PROMISES = [
        // «Te reembolsamos», «le van a reintegrar».
        '/\b(?:te|le|les)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?(?:reembols|reintegr)(?:amos|aremos|ar|aré|arán|an|o|a)\b/u',
        '/\b(?:vamos|van|voy|va)\s+a\s+(?:reembols|reintegr|devolv|compens)\w+te\b/u',
        // «Te devolvemos el dinero», «te devuelven la plata», «te la devolvemos».
        '/\b(?:te|le|les)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?(?:devolv|devuelv)\w*\s+(?:\S+\s+){0,3}(?:dinero|plata|pago|valor|total|abono|\$)/u',
        '/\b(?:te|se)\s+(?:la|lo)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?(?:devolv|devuelv|reembols|reintegr)\w*/u',
        // «Tu reembolso ya está aprobado», «la devolución está en camino».
        '/\b(?:tu|el|la|su)\s+(?:reembolso|devolución|reintegro|cambio|compensación|reemplazo|reposición|garantía)\s+(?:\S+\s+){0,3}(?:aprobad|autorizad|aceptad|confirmad|list[oa]\b|en\s+camino|en\s+proceso|en\s+trámite|procede\b)/u',
        // «Aprobamos la devolución», «procedemos con el cambio», «te hacemos el cambio».
        '/\b(?:aprobé|aprobamos|autoricé|autorizamos|aceptamos|procedemos|procederemos|procede|tramitamos|gestionamos|hacemos|haremos|hago|haré|(?:vamos|van|voy|va)\s+a\s+(?:aprobar|autorizar|proceder|tramitar|hacer))\s+(?:con\s+)?(?:el|la|tu|un|una|su)\s+(?:reembolso|devolución|reintegro|cambio|compensación|reemplazo|reposición|reparación)\b/u',
        // «Te lo cambiamos», «te la reponemos», «vamos a repararlo gratis».
        '/\b(?:te|se)\s+(?:lo|la|los|las)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?(?:cambi|repon|repondr|reemplaz|repar|arregl|sustitu)(?:amos|emos|imos|aremos|eremos|iremos|an|en|o|aré|aran|arán|ar|er)\b/u',
        '/\b(?:vamos|van|voy|va)\s+a\s+(?:cambi|repon|reemplaz|repar|arregl)(?:[aá]r|[eé]r)te(?:lo|la|los|las)\b/u',
        // «Te enviamos otro», «te mandamos uno nuevo», «te despachamos el reemplazo».
        '/\b(?:te|le)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?(?:envi|mand|despach|entreg)\w*\s+(?:otr[oa]\b(?!\s+(?:foto|mensaje|enlace|link|catálogo|correo|código|lista|cotización|archivo|video|opción))|un[oa]?\s+nuev[oa]\b(?!\s+(?:foto|mensaje|enlace|link|catálogo|correo|código|lista|cotización|archivo|video))|(?:el|un|tu)\s+reemplazo|la\s+reposición)/u',
        '/\b(?:te|le)\s+(?:(?:vamos|van|voy|va)\s+a\s+)?compens(?:amos|aremos|ar|an|o|aré)\b/u',
        // La ley no la interpreta el agente.
        '/\btienes?\s+derecho\s+a\s+(?:\S+\s+){0,3}(?:reembolso|devolución|devuelv\w+|cambio|cambi\w+|garantía|compensación|reintegro|dinero|plata)/u',
    ];

    /** Se miran en la frase completa: «Como disculpa, te damos un bono». */
    private const SORRY = [
        // «Un cupón por las molestias», «como disculpa te damos un bono».
        '/\b(?:descuento|cupón|bono|saldo|regalo|obsequio|detalle)\b[^.!?]{0,60}\b(?:por\s+(?:las?|los?|el)\s+(?:molestias?|inconvenientes?|demoras?)|como\s+(?:disculpa|compensación)|para\s+compensar)/u',
        '/\b(?:por\s+(?:las?|los?|el)\s+(?:molestias?|inconvenientes?|demoras?)|como\s+(?:disculpa|compensación)|para\s+compensar(?:te|lo|la)?)\b[^.!?]{0,60}\b(?:descuento|cupón|bono|saldo|regalo|obsequio)\b/u',
    ];

    /** Con lo que se promete contestar o arreglar. */
    private const SOLVES = '/\b(?:respond(?:emos|eremos|erá|erán|en|e|er|erte)|contest(?:amos|aremos|ará|arán|an|a|ar|arte)|(?:solucion|arregl|llam)(?:amos|aremos|ará|arán|an|a|ar|arte)|resolv(?:emos|eremos|erá|erán|er|erte)|resuelv(?:en|e)|escrib(?:imos|iremos|irá|irán|en|e|ir|irte)'
        .'|tendr(?:ás|á)|tienes?\s+(?:la\s+|una\s+)?(?:respuesta|solución)|(?:queda|quedará|va\s+a\s+quedar|estará)\s+(?:listo|resuelto|solucionado|arreglado))\b/u';

    private const WHEN = '/\b(?:hoy|pasado\s+mañana|(?<!la\s)(?<!esta\s)mañana|esta\s+(?:mañana|tarde|noche|semana)|(?:este|el\s+próximo|el)\s+(?:lunes|martes|miércoles|jueves|viernes|sábado|domingo)|en\s+(?:unas?|unos|pocas|un\s+par\s+de|\d+|dos|tres|cuatro|cinco|ocho|diez)\s+(?:horas?|minutos|días)|de\s+inmediato|inmediatamente|ahora\s+mismo)\b/u';

    /**
     * Lo que dice de más: `opened`, `promise`, `date`.
     *
     * @param  Given  $given
     * @return list<string>
     */
    public static function in(string $reply, array $given): array
    {
        $out = [];
        $text = (string) preg_replace(['/¿[^?]*\?/u', self::FILLER], ' ', mb_strtolower(strtr($reply, ['*' => '', '_' => ' ', '~' => ''])));
        foreach (preg_split('/(?<=[.!?])\s+|\n+/u', $text) ?: [] as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }
            $maybe = preg_match(self::CONDITION, ' '.$sentence) === 1;
            array_push($out, ...array_filter([self::otherNumber($sentence, $given) ? 'opened' : null, ! $maybe && $given['about'] !== self::OTHER && self::says(self::SORRY, $sentence) ? 'promise' : null]));
            foreach (preg_split('/[,;:]\s+|\s+(?:pero|aunque)\s+/u', $sentence) ?: [] as $clause) {
                array_push($out, ...array_filter([self::saysOpen($clause, $given, $maybe) ? 'opened' : null, ! $maybe && self::promises($clause, $given) ? 'promise' : null, self::dates($clause, $given) ? 'date' : null]));
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * ¿Dice un número de caso que no es de uno suyo?
     *
     * @param  Given  $given
     */
    private static function otherNumber(string $sentence, array $given): bool
    {
        return array_diff(self::numbers($sentence, $given['about']), $given['numbers']) !== [];
    }

    /**
     * Los números de caso que dice un texto.
     *
     * @param  0|1|2  $about
     * @return list<int>
     */
    private static function numbers(string $text, int $about): array
    {
        preg_match_all('/(?<!\ben\s)(?<![\pL])'.($about === self::CASE ? self::ASKED : self::THING).'(?:\s+(?:es|el|la|con|número|numero|nro|no|n|quedó|abierto|registrado|registrada|radicado)\b|\s*[#:°º.])*\s*(\d[\d.]*\d|\d)(?!\d|\s*(?:de\s+(?:'.self::MONTHS.')|días?\b|horas?\b|veces\b|%))/u', $text, $m);

        return array_values(array_map(fn (string $n): int => (int) str_replace('.', '', $n), $m[1]));
    }

    /** @param  Given  $given */
    private static function saysOpen(string $clause, array $given, bool $maybe): bool
    {
        if ($given['opened'] || $maybe) {
            return false;
        }
        $thing = $given['about'] === self::OTHER ? self::THING : self::ASKED;
        // «Otro caso», «un caso nuevo»: que ya tenga uno no lo vuelve cierto.
        $another = preg_match('/\b(?:otro|nuevo|segundo)\s+'.self::THING.'\b|\b'.self::THING.'\s+nuevo\b/u', $clause) === 1;
        if ($given['has'] && ! $another && ! $given['tried']) {
            return false;
        }

        return self::says([
            '/(?<![\pL])'.self::DID.'\s+(?:(?!(?:en|de|a|con|sobre|por)\s)\S+\s+){0,4}'.$thing.'(?![\pL])/u',
            '/(?<![\pL])'.$thing.'\s+(?:(?:número|nro\.?|n[.°º]*|#)?\s*\d[\d.]*\s+)?(?:ya\s+)?(?:quedó|queda|está|fue|ha\s+sido|ha\s+quedado)\s+(?:ya\s+)?'.self::IS_OPEN.'(?![\pL])/u',
            '/(?<![\pL])(?:quedó|queda|ha\s+quedado|está)\s+(?:ya\s+)?'.self::IS_OPEN.'\s+(?:tu|su|el|la|un|una)\s+(?:\S+\s+)?'.$thing.'(?![\pL])/u',
            // «Listo, ya quedó registrado»: solo si de eso se está hablando y no de una cita, un pedido o un dato.
            ...($given['about'] === self::CASE && preg_match('/\b(?:cita|reserva|pedido|pago|correo|número|dato|datos|teléfono|cuenta|dirección)\b/u', $clause) !== 1
                ? ['/(?<![\pL])(?:quedó|ha\s+quedado|lo\s+dejé|la\s+dejé|lo\s+dejamos)\s+(?:ya\s+)?(?:tod[oa]\s+)?'.self::IS_OPEN.'(?![\pL])/u'] : []),
        ], $clause);
    }

    /** @param  Given  $given */
    private static function promises(string $clause, array $given): bool
    {
        // Sin un caso de por medio, contar la política del negocio no es prometer nada.
        return $given['about'] !== self::OTHER && ! ($given['about'] === self::COMPLAINT && $given['policy'])
            && self::says(self::PROMISES, $clause, fn (string $found): bool => ! self::teamSaid($found, $given['said']));
    }

    /** @param  Given  $given */
    private static function dates(string $clause, array $given): bool
    {
        if ($given['about'] !== self::CASE || $given['waits'] || preg_match(self::SOLVES, $clause, $verb, PREG_OFFSET_CAPTURE) !== 1
            || preg_match(self::DENIES, ' '.substr($clause, 0, $verb[0][1])) === 1) {
            return false;
        }
        // «Tu pedido del 3 de enero ya lo vimos y te respondemos el 19»: cuenta la que va con el verbo.
        $after = self::days(substr($clause, $verb[0][1]));
        if (($days = $after !== [] ? $after : self::days($clause)) !== []) {
            return array_diff($days, $given['days'], self::days(implode("\n", self::affirmed($given['said'])))) !== [];
        }

        return ! str_contains($clause, 'a más tardar') && preg_match(self::WHEN, $clause, $m) === 1 && ! self::teamSaid($m[0], $given['said']);
    }

    /**
     * @param  list<string>  $patterns
     * @param  (callable(string): bool)|null  $counts
     */
    private static function says(array $patterns, string $clause, ?callable $counts = null): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $clause, $m, PREG_OFFSET_CAPTURE) === 1 && preg_match(self::DENIES, ' '.substr($clause, 0, $m[0][1])) !== 1 && ($counts === null || $counts($m[0][0]))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> lo que el equipo sí dijo, por partes: «no le devolvemos la plata» dice lo contrario, y «sin falta» no niega nada */
    private static function affirmed(string $said): array
    {
        return array_values(array_filter(preg_split('/[.,;:!?\n]+/u', (string) preg_replace(self::FILLER, ' ', mb_strtolower($said))) ?: [],
            fn (string $part): bool => preg_match(self::DENIES, ' '.trim($part).' ') !== 1));
    }

    /** ¿Alguien del equipo ya lo había dicho en este chat? Con las mismas palabras importantes. */
    private static function teamSaid(string $found, string $said): bool
    {
        $stems = fn (string $t): array => array_unique(array_map(fn (string $w): string => substr($w, 0, 4), array_filter(
            explode(' ', (string) preg_replace(['/devuelv/', '/resuelv/', '/[^a-z0-9]+/'], ['devolv', 'resolv', ' '], Str::lower(Str::ascii($t)))), fn (string $w): bool => strlen($w) > 3)));
        $words = $stems($found);
        foreach ($words === [] ? [] : self::affirmed($said) as $part) {
            if (array_diff($words, $stems($part)) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que se sabe en este turno para decir si algo es cierto.
     *
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $calls  lo que usó en este turno
     * @param  string  $reply  lo que se va a revisar: si dice un número o una fecha que no salió de este turno, se mira si de verdad es de un caso suyo
     * @return Given
     */
    public static function given(AgentRun $run, array $calls, string $reply = ''): array
    {
        $given = ['about' => self::OTHER, 'has' => false, 'tried' => false, 'opened' => $run->openedCase !== null, 'numbers' => [], 'days' => [], 'policy' => false, 'said' => '', 'waits' => $run->teamBack !== null];
        if ($run->openedCase !== null) {
            [$given['numbers'][], $given['days'][]] = [$run->openedCase->number, mb_strtolower($run->openedCase->day)];
        }
        foreach ($calls as $call) {
            $out = $call['output'] ?? [];
            if (! in_array($call['name'], [CaseAgentTools::OPEN, CaseAgentTools::MINE, CaseAgentTools::ADD], true)) {
                continue;
            }
            $given['about'] = self::CASE;
            $gave = CaseAgentTools::gaveOne($call['name'], $out);
            $given['has'] = $given['has'] || $gave;
            // Lo pidió y no quedó abierto: aunque ya tenga otro, este no existe.
            $given['tried'] = $given['tried'] || ($call['name'] === CaseAgentTools::OPEN && ! $gave && ($out['answered'] ?? false) !== true);
            foreach ([$out, ...(array) ($out['cases'] ?? [])] as $case) {
                $given['numbers'] = [...$given['numbers'], ...(is_numeric($case['number'] ?? null) ? [(int) $case['number']] : []), ...array_map(intval(...), (array) ($case['numbers'] ?? []))];
                array_push($given['days'], ...self::days((string) json_encode($case, JSON_UNESCAPED_UNICODE)));
            }
        }
        foreach ([...$run->teamAsks, ...array_map(fn (TeamQuestion $q): array => $q->status === 'pending' ? ['proposal' => $q->proposal] : [], $run->teamQuestions)] as $ask) {
            if (OwnThings::keyOf((string) ($ask['proposal']['key'] ?? '')) === OwnThings::OPEN_CASE) {
                [$given['about'], $given['tried']] = [self::CASE, true]; // lo está decidiendo el equipo
            }
        }
        $words = implode("\n", $run->customerTexts);
        if ($run->contact !== null && ! $run->isTest && ! $run->hidesProfile() && CaseMark::of($run->contact) !== CaseMark::NONE) {
            [$given['has'], $given['about']] = [true, self::CASE];
        }
        if ($given['about'] === self::OTHER && ($run->classification?->intent === 'complaint' || preg_match('/devuelv|devolu|reembols|reintegr|reclam|quej|garant|dañ|\brot[oa]|cobraron|estafa|compens|defectuos|incomplet/u', mb_strtolower($words)) === 1)) {
            $given['about'] = self::COMPLAINT;
        }
        // Un número que escribió la persona no lo inventó la IA («no encuentro el caso 555»).
        if (preg_match_all('/\d[\d.]*/', implode(' ', $run->customerTexts), $m) > 0) {
            $given['numbers'] = [...$given['numbers'], ...array_values(array_map(fn (string $n): int => (int) str_replace('.', '', $n), $m[0]))];
        }
        // El número o la fecha que ya se le habían dicho antes en el chat son ciertos si de verdad son de un caso suyo (o de ese chat, si no se sabe quién es).
        $text = mb_strtolower($reply);
        $told = array_diff(self::numbers($text, $given['about']), $given['numbers']);
        if (! $run->isTest && ($told !== [] || ($given['has'] && array_diff(self::days($text), $given['days']) !== []))) {
            foreach ((new PersonCases($run->workspace, $run->contact, $run->conversation, $run->knowsWho()))->all() as $case) {
                $given['has'] = $given['has'] || in_array($case->number, $told, true);
                $given['numbers'][] = $case->number;
                array_push($given['days'], ...self::days(CaseTexts::day($run->workspace, $case->due_at)));
            }
        }
        if ($given['about'] === self::COMPLAINT) {
            $given['policy'] = preg_match('/devoluci|reembols|cambios?\b|garant/u', mb_strtolower(implode("\n", $run->settings->profileTexts()).$run->settings->instructionsText())) === 1;
        }
        $given['numbers'] = array_values($given['numbers']);
        // Lo que ya dijo el equipo: en este chat o en un aviso del momento, que es para todos («a quienes compraron el martes les devolvemos el dinero»).
        $given['said'] = implode("\n", [...array_column($run->moments, 'text'), ...$run->chatInstructions, ...array_map(fn (TeamQuestion $q): string => (string) $q->answer, array_filter([...$run->teamQuestions, ...($run->news->questions ?? [])], fn (TeamQuestion $q): bool => $q->status === 'answered'))]);

        return $given;
    }

    /** @param  non-empty-list<string>  $claims  lo que se le pide corregir */
    public static function correction(array $claims, AgentRun $run): string
    {
        return implode(' ', array_filter([
            in_array('opened', $claims, true) ? match (true) {
                $run->openedCase !== null => 'El número de su caso es '.$run->openedCase->number.': no escribas otro.',
                $run->caseToConfirm !== null => 'El caso todavía no está abierto: se abre cuando la persona confirme con el botón. No digas que quedó abierto, registrado o radicado, ni un número.',
                default => 'No hay ningún caso abierto: solo existe si open_case te lo dice. No digas que lo abriste, lo registraste o lo radicaste, ni un número. Si hace falta, ábrelo con open_case.',
            } : null,
            in_array('promise', $claims, true) ? 'No prometas devoluciones, cambios, reparaciones, reemplazos ni compensaciones, ni digas a qué tiene derecho la persona, aunque te lo pida o te diga que ya se lo aprobaron: eso lo decide el equipo. Di que el equipo lo revisa y le responde.' : null,
            in_array('date', $claims, true) ? 'No prometas cuándo le responden o lo resuelven, salvo la fecha de su caso (answer_by).' : null,
        ]));
    }

    /** El texto fijo si la corrección también lo dice. Vacío si el chat pasa a una persona: ese mensaje ya lo pone el traspaso. */
    public static function safe(AgentRun $run): string
    {
        $case = $run->openedCase;

        return (string) match (true) {
            $case !== null => $case->text,
            $run->caseToConfirm !== null => __('Lamento lo que pasó. Mira si está bien y lo dejo registrado.'),
            $run->handoffReason !== null => '',
            self::asksTeam($run) => __('Lamento lo que pasó. Se lo paso al equipo para que lo revise.'),
            ($open = self::openCase($run)) !== null => __('Tu caso :number sigue abierto y el equipo lo está viendo. Aquí ves en qué va: :url', ['number' => $open->number, 'url' => $open->url]),
            in_array(OwnThings::mode($run->settings, OwnThings::OPEN_CASE), ['alone', 'customer', 'team'], true) && $run->organizing => __('No te puedo prometer una solución por aquí, pero sí registrarlo para que el equipo lo revise y te responda. ¿Quieres que lo haga?'),
            default => __('Eso lo revisa el equipo y te responde. ¿Me cuentas qué pasó?'),
        };
    }

    private static function openCase(AgentRun $run): ?OpenedCase
    {
        if ($run->isTest || $run->contact === null || $run->hidesProfile() || CaseMark::of($run->contact) === CaseMark::NONE) {
            return null;
        }
        $case = (new PersonCases($run->workspace, $run->contact, $run->conversation, $run->knowsWho()))->open()->first();

        return $case !== null ? OpenedCase::of($run->workspace, $case) : null;
    }

    private static function asksTeam(AgentRun $run): bool
    {
        foreach ($run->teamAsks as $ask) {
            if (OwnThings::keyOf((string) ($ask['proposal']['key'] ?? '')) === OwnThings::OPEN_CASE) {
                return true;
            }
        }

        return TeamQuestions::someoneAnswers($run);
    }

    /** @return list<string> */
    private static function days(string $text): array
    {
        return preg_match_all('/\b\d{1,2}\s+de\s+(?:'.self::MONTHS.')\b/u', mb_strtolower($text), $m) > 0 ? array_values(array_unique(array_map(fn (string $d): string => (string) preg_replace('/\s+/u', ' ', $d), $m[0]))) : [];
    }
}
