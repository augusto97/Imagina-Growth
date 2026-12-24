<?php

declare(strict_types=1);

namespace Tests\Feature\Kits\Support;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureTemplates;
use App\Domain\Onboarding\Kits\Kit;
use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Onboarding\Kits\KitText;
use App\Domain\Onboarding\Support\AgentTemplates;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Services\Verticals\ApplyVerticalDefaults;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Library\TemplateLibrary;
use Illuminate\Support\Facades\Validator;

/**
 * Lo que tiene que cumplir un oficio (`resources/kits/*.json`, 0.89.0): el molde, los largos que acepta cada cosa, que las
 * claves existan y que no invente nada del negocio. Devuelve **todos** los problemas con el lugar del archivo donde están,
 * para corregirlos de una vez. La guía para escribir uno es `resources/kits/LEEME.md`.
 */
final class KitRules
{
    /** Lo que puede llevar cada cosa, además de `co`, `mx` y `ve`: una clave mal escrita se perdería sin avisar. */
    private const SHAPE = [
        '' => ['name', 'icon', 'vertical', 'position', 'match', 'search', 'examples', 'summary', 'blanks', 'agent', 'procedures', 'faqs', 'pipeline', 'labels', 'fields', 'flows', 'templates',
            'services', 'quick_replies', 'tests'],
        'blanks' => ['key', 'label', 'question', 'example', 'profile', 'chips'],
        'agent' => ['personality', 'scope', 'sections'],
        'agent.personality' => ['style', 'address', 'emojis', 'length'],
        'agent.sections' => ['key', 'title', 'body'],
        'procedures' => ['key', 'name', 'trigger', 'steps', 'cautions', 'handoff', 'tools', 'example', 'same_as'],
        'faqs' => ['question', 'answer', 'hint'],
        'pipeline' => ['name', 'stages'],
        'pipeline.stages' => ['key', 'label', 'kind'],
        'labels' => ['name', 'when'],
        'fields' => ['label', 'type', 'options', 'sensitive', 'ai_fill', 'ai_hint'],
        'services' => ['name', 'description', 'duration_min', 'location', 'offer_when'],
        'quick_replies' => ['shortcut', 'title', 'body'],
        'tests' => ['name', 'messages', 'criteria', 'situation', 'expect'],
        'tests.criteria' => ['kind', 'text'],
    ];

    /** Lo que trae cada oficio: ni tan poco que no sirva ni tanto que nadie lo revise. */
    private const COUNTS = ['blanks' => [5, 8], 'sections' => [3, 6], 'procedures' => [6, 10], 'faqs' => [10, 10], 'labels' => [4, 8], 'fields' => [2, 6], 'flows' => [3, 8],
        'templates' => [1, 6], 'services' => [0, 8], 'quick_replies' => [4, 10], 'tests' => [4, 8], 'match' => [2, 16], 'search' => [4, 30]];

    /** Donde se llenan los espacios. En las instrucciones y las situaciones se dice «la ficha»: así valen aunque el dato falte o cambie. */
    private const FILLS = '/^(faqs\[\d+\]\.answer|quick_replies\[\d+\]\.body|tests\[\d+\]\.(messages|criteria)\[\d+\])$/';

    /** Marcas, pasarelas, transportadoras y ciudades: son de cada negocio. */
    private const NAMES = ['nequi', 'daviplata', 'bancolombia', 'davivienda', 'pse', 'efecty', 'addi', 'sistecredito', 'mercado pago', 'mercadopago', 'wompi', 'paypal', 'mastercard',
        'oxxo', 'spei', 'zelle', 'pago movil', 'binance', 'cashea', 'banesco', 'rappi', 'uber', 'didi', 'ifood', 'pedidosya', 'servientrega', 'interrapidisimo',
        'dhl', 'fedex', 'mrw', 'tealca', 'invisalign', 'google', 'facebook', 'instagram', 'tiktok', 'shein', 'zara', 'nike', 'adidas', 'fincaraiz', 'metrocuadrado', 'inmuebles24', 'airbnb',
        'booking', 'bogota', 'medellin', 'cali', 'barranquilla', 'bucaramanga', 'pereira', 'manizales', 'cartagena', 'cdmx', 'monterrey', 'guadalajara', 'puebla', 'queretaro', 'caracas', 'maracaibo', 'valencia', 'barquisimeto'];

    /** Marcas que también son una palabra: cuentan con mayúscula en medio de la frase («tarjeta Visa», no «una visa»). */
    private const NAMES_ALSO_WORDS = ['Visa', 'Envía', 'Envia', 'Coordinadora', 'Mercantil', 'Bold', 'Clip', 'Zoom', 'Estafeta'];

    /** Lo que no existe en todos los países: va en la parte del suyo, nunca en el texto común (lo leen los trece que atendemos). */
    private const LOCAL = [
        'CO' => ['EPS', 'ARL', 'DIAN', 'SOAT', 'INVIMA', 'RUT', 'NIT', 'SENA', 'ICETEX', 'Cámara de Comercio', 'prepagada'],
        'MX' => ['IMSS', 'ISSSTE', 'SAT', 'INE', 'CURP', 'RFC', 'CFDI', 'COFEPRIS', 'PROFECO', 'INFONAVIT'],
        'VE' => ['SENIAT', 'RIF', 'SUNDDE', 'SAREN', 'IVSS'],
    ];

    /** Palabras nuestras que un dueño no usa con su cliente. */
    private const JARGON = ['lead', 'leads', 'prospecto', 'prospectos', 'ticket', 'checkout', 'funnel', 'feedback', 'follow-up', 'template', 'chatbot', 'handoff'];

    /**
     * Todo lo que hay que corregir en un oficio, en el texto común y en el de cada país.
     *
     * @param  array<string, mixed>  $raw  el archivo, leído
     * @return list<string>
     */
    public static function problems(string $key, array $raw): array
    {
        $out = self::shape($key, $raw);
        if ($out !== []) {
            return $out;
        }
        foreach ([null, ...KitCatalog::COUNTRIES] as $country) {
            $kit = KitCatalog::fromArray($key, $raw, $country);
            $where = $key.($country !== null ? ' ('.$country.')' : '');
            $out = [...$out, ...array_map(fn (string $p): string => $where.' · '.$p, [
                ...self::counts($kit), ...self::head($kit), ...self::blanks($kit), ...self::agent($kit), ...self::procedures($kit), ...self::faqs($kit), ...self::pipeline($kit),
                ...self::organizing($kit), ...self::library($kit), ...self::services($kit), ...self::quickReplies($kit), ...self::tests($kit), ...self::words($kit), ...self::local($kit, $country),
            ])];
        }

        return array_values(array_unique([...$out, ...self::deadWords($key, $raw)]));
    }

    /**
     * El molde: las partes que faltan y las claves que nadie lee.
     *
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function shape(string $key, array $raw): array
    {
        $out = [];
        if (preg_match('/^[a-z][a-z0-9_]{2,39}$/', $key) !== 1) {
            $out[] = "{$key} · el nombre del archivo va en minúsculas, sin tildes y con guion bajo";
        }
        foreach (array_diff(self::SHAPE[''], array_keys($raw)) as $missing) {
            $out[] = "{$key} · falta «{$missing}» (si no aplica, déjalo vacío: [] o null)";
        }
        $check = function (mixed $node, string $path, string $shape, bool $variant = false) use (&$check, &$out, $key): void {
            if (! is_array($node)) {
                return;
            }
            if (array_is_list($node)) {
                foreach ($node as $i => $item) {
                    $check($item, $path."[{$i}]", $shape, $variant);
                }

                return;
            }
            $allowed = self::SHAPE[$shape] ?? null;
            if ($allowed === null) {
                return;
            }
            foreach ($node as $k => $item) {
                if (in_array($k, array_map(strtolower(...), KitCatalog::COUNTRIES), true) && ! $variant) {
                    $check(is_array($item) ? array_diff_key($item, $shape === '' ? ['words' => true] : []) : $item, trim("{$path}.{$k}", '.'), $shape, true);

                    continue;
                }
                if (! in_array($k, $allowed, true)) {
                    $out[] = "{$key} · ".trim("{$path}.{$k}", '.').': esa clave no existe en el molde';

                    continue;
                }
                $check($item, trim("{$path}.{$k}", '.'), trim("{$shape}.{$k}", '.'), $variant);
            }
        };
        $check($raw, '', '');

        return $out;
    }

    /** @return list<string> */
    private static function counts(Kit $kit): array
    {
        $out = [];
        $n = ['blanks' => count($kit->blanks), 'sections' => count($kit->agent['sections']), 'procedures' => count($kit->procedures), 'faqs' => count($kit->faqs), 'labels' => count($kit->labels),
            'fields' => count($kit->fields), 'flows' => count($kit->flows), 'templates' => count($kit->templates), 'services' => count($kit->services), 'quick_replies' => count($kit->quickReplies),
            'tests' => count($kit->tests), 'match' => count($kit->match), 'search' => count($kit->search)];
        foreach (self::COUNTS as $part => [$min, $max]) {
            if ($n[$part] < $min || $n[$part] > $max) {
                $out[] = "{$part}: trae {$n[$part]} y van ".($min === $max ? (string) $min : "de {$min} a {$max}");
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function head(Kit $kit): array
    {
        $out = [...self::length('name', $kit->name, 3, 40), ...self::length('examples', $kit->examples, 15, 42), ...self::length('summary', $kit->summary, 30, 110)];
        if (preg_match('/, | y /u', $kit->examples) !== 1 || str_ends_with($kit->examples, '.')) {
            $out[] = 'examples: nombra dos o más negocios de ese oficio, sin punto final';
        }
        $words = [...$kit->match, ...$kit->search];
        foreach ($words as $word) {
            if (KitCatalog::plainText($word) !== $word) {
                $out[] = "match y search: «{$word}» va en minúscula y sin tildes";
            }
        }
        foreach (array_keys(array_filter(array_count_values($words), fn (int $n): bool => $n > 1)) as $word) {
            $out[] = "match y search: «{$word}» está dos veces (las de match también sirven para buscarlo)";
        }
        if (! Verticals::valid($kit->vertical)) {
            $out[] = "vertical: «{$kit->vertical}» no existe en config/igr-verticals.php";
        }
        if (! in_array($kit->icon, self::icons(), true)) {
            $out[] = "icon: «{$kit->icon}» no está en resources/js/features/kits/icons.ts";
        }

        return $out;
    }

    /** @return list<string> los iconos que sabe dibujar el panel */
    public static function icons(): array
    {
        preg_match_all("/^    '?([a-z0-9-]+)'?: [A-Z]/m", (string) file_get_contents(resource_path('js/features/kits/icons.ts')), $m);

        return $m[1];
    }

    /** @return list<string> */
    private static function blanks(Kit $kit): array
    {
        $out = self::unique('blanks', array_column($kit->blanks, 'key'), 'clave');
        $out = [...$out, ...self::unique('blanks', array_map(KitText::name(...), array_column($kit->blanks, 'label')), 'nombre')];
        foreach ($kit->blanks as $i => $b) {
            $at = "blanks[{$i}]";
            $out = [...$out, ...self::length("{$at}.label", $b['label'], 3, 58), ...self::length("{$at}.question", $b['question'], 10, 120), ...self::length("{$at}.example", $b['example'], 10, 160)];
            if (preg_match(KitText::BLANK, "[{$b['key']}]") !== 1) {
                $out[] = "{$at}.key: «{$b['key']}» va en minúsculas, sin tildes y con guion bajo";
            }
            if (! in_array($b['profile'], AgentSettings::PROFILE_KEYS, true)) {
                $out[] = "{$at}.profile: «{$b['profile']}» no es una parte de la ficha (".implode(', ', AgentSettings::PROFILE_KEYS).')';
            }
            if (! str_starts_with($b['question'], '¿')) {
                $out[] = "{$at}.question: escríbela como pregunta (¿…?)";
            }
            $out = [...$out, ...self::chips("{$at}.chips", $b['chips'])];
        }

        return $out;
    }

    /**
     * Las respuestas de un toque: se juntan con comas y «y», y entran después de dos puntos.
     *
     * @param  list<string>  $chips
     * @return list<string>
     */
    private static function chips(string $at, array $chips): array
    {
        if ($chips === []) {
            return [];
        }
        $out = count($chips) < 2 || count($chips) > 6 ? ["{$at}: trae ".count($chips).' y van de 2 a 6 (o ninguna)'] : [];
        foreach ($chips as $i => $chip) {
            $out = [...$out, ...self::length("{$at}[{$i}]", $chip, 3, 60)];
            if (mb_strtolower(mb_substr($chip, 0, 1)) !== mb_substr($chip, 0, 1) || preg_match('/[.,;]$/u', $chip) === 1) {
                $out[] = "{$at}[{$i}]: empieza en minúscula y va sin punto final (entra en medio de una frase)";
            }
            if (preg_match('/[,;:]\s/u', $chip) === 1) {
                $out[] = "{$at}[{$i}]: «{$chip}» lleva una coma por dentro y las opciones se unen con comas; dilo de corrido";
            }
            foreach ($chips as $j => $other) {
                if ($i !== $j && str_contains(mb_strtolower($other), mb_strtolower($chip))) {
                    $out[] = "{$at}[{$i}]: «{$chip}» está dentro de «{$other}» y no se podrían elegir por separado";
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function agent(Kit $kit): array
    {
        $out = [];
        foreach (['style' => AgentSettings::STYLES, 'address' => AgentSettings::ADDRESS, 'emojis' => AgentSettings::EMOJIS, 'length' => AgentSettings::LENGTHS] as $field => $options) {
            if (! in_array($kit->agent['personality'][$field] ?? null, $options, true)) {
                $out[] = "agent.personality.{$field}: elige uno de ".implode(', ', $options);
            }
        }
        $scope = (string) $kit->agent['scope'];
        $out = [...$out, ...self::length('agent.scope', $scope, 5, 120)];
        if (preg_match('/^(el|la|los|las) /u', $scope) !== 1 || str_ends_with($scope, '.')) {
            $out[] = 'agent.scope: completa la frase «Atiendes solo temas de…», por ejemplo «la clínica dental y sus tratamientos»';
        }
        $sections = $kit->agent['sections'];
        $out = [...$out, ...self::unique('agent.sections', array_column($sections, 'key'), 'clave')];
        foreach (['limites' => 'lo que no hace', 'casos' => 'los casos que pasan a una persona'] as $key => $what) {
            if (! in_array($key, array_column($sections, 'key'), true)) {
                $out[] = "agent.sections: falta la sección «{$key}» ({$what})";
            }
        }
        $total = 0;
        foreach ($sections as $i => $s) {
            $out = [...$out, ...self::length("agent.sections[{$i}].title", $s['title'], 3, AgentSettings::SECTION_TITLE_MAX), ...self::length("agent.sections[{$i}].body", $s['body'], 40, AgentSettings::SECTION_MAX)];
            $total += mb_strlen($s['body']);
            if (preg_match(AgentSettings::SECTION_KEY, $s['key']) !== 1) {
                $out[] = "agent.sections[{$i}].key: «{$s['key']}» no sirve como clave";
            }
        }
        // Se dejan 3.000 caracteres para lo que escriba el negocio.
        if ($total > AgentSettings::INSTRUCTIONS_MAX - 3000) {
            $out[] = "agent.sections: suman {$total} caracteres y van hasta ".(AgentSettings::INSTRUCTIONS_MAX - 3000);
        }

        return $out;
    }

    /** @return list<string> */
    private static function procedures(Kit $kit): array
    {
        $out = [...self::unique('procedures', array_column($kit->procedures, 'key'), 'clave'), ...self::unique('procedures', array_map(KitText::name(...), array_column($kit->procedures, 'name')), 'nombre')];
        $known = SaveAgentProcedure::toolChoices();
        foreach ($kit->procedures as $i => $p) {
            $at = "procedures[{$i}]";
            $out = [...$out, ...self::length("{$at}.name", $p['name'], 4, 60), ...self::length("{$at}.trigger", $p['trigger'], 20, AgentProcedure::TRIGGER_MAX),
                ...self::length("{$at}.steps", $p['steps'], 80, 1800), ...self::length("{$at}.cautions", (string) $p['cautions'], 20, AgentProcedure::CAUTIONS_MAX),
                ...self::length("{$at}.handoff", (string) $p['handoff'], 10, AgentProcedure::HANDOFF_MAX), ...self::length("{$at}.example", (string) $p['example'], 8, AgentProcedure::EXAMPLE_MAX)];
            if (preg_match(AgentProcedure::KEY, $p['key']) !== 1) {
                $out[] = "{$at}.key: «{$p['key']}» no sirve como clave";
            }
            foreach (array_diff($p['tools'], $known) as $tool) {
                $out[] = "{$at}.tools: «{$tool}» no es una herramienta del agente";
            }
            preg_match_all('/\b[a-z]+(?:_[a-z]+)+\b/', implode("\n", [$p['steps'], (string) $p['cautions'], (string) $p['handoff']]), $m);
            foreach (array_unique($m[0]) as $word) {
                if (! in_array($word, $p['tools'], true) && ! in_array($word, array_column($kit->blanks, 'key'), true)) {
                    $out[] = "{$at}: nombra «{$word}» y no está en sus herramientas (tools)";
                }
            }
            // Quien lo revisa lee los pasos sin el nombre de la herramienta: «Busca horarios con offer_appointment_slots y ofrece dos».
            foreach ($p['tools'] as $tool) {
                if (str_contains(KitText::forPerson($p['steps']), $tool)) {
                    $out[] = "{$at}.steps: «{$tool}» se escribe después de «con» («Busca horarios con {$tool}»)";
                }
            }
            foreach (array_intersect($p['tools'], self::toolsOff($kit)) as $tool) {
                $out[] = "{$at}.tools: «{$tool}» queda apagada en este tipo de negocio (AgentTemplates)";
            }
            $group = Verticals::businessType($kit->vertical);
            foreach ($p['same_as'] as $twin) {
                if ((ProcedureTemplates::find($twin)['group'] ?? null) !== $group) {
                    $out[] = "{$at}.same_as: «{$twin}» no es una plantilla del estudio para ".($group === 'store' ? 'tiendas' : 'servicios');
                }
            }
        }

        return $out;
    }

    /** @return list<string> las herramientas de lo que su tipo de negocio no usa: el oficio las deja apagadas (`AgentPart`) */
    private static function toolsOff(Kit $kit): array
    {
        $skills = AgentTemplates::settings(AgentTemplates::recommended($kit->vertical, Verticals::businessType($kit->vertical)))['skills'];

        return array_merge(...array_values(array_intersect_key(AgentSettings::SKILLS, array_filter($skills, fn (bool $on): bool => ! $on))), ...[[]]);
    }

    /** @return list<string> */
    private static function faqs(Kit $kit): array
    {
        $out = self::unique('faqs', array_map(KitText::name(...), array_column($kit->faqs, 'question')), 'pregunta');
        $asks = 0;
        foreach ($kit->faqs as $i => $f) {
            $at = "faqs[{$i}]";
            $out = [...$out, ...self::length("{$at}.question", $f['question'], 8, 120)];
            if ($f['answer'] === null) {
                $asks++;
                $out = [...$out, ...self::length("{$at}.hint", (string) $f['hint'], 10, 160)];
            } else {
                $out = [...$out, ...self::length("{$at}.answer", $f['answer'], 20, 420)];
                if ($f['hint'] !== null) {
                    $out[] = "{$at}.hint: va solo en las que responde el dueño (answer: null)";
                }
            }
        }
        if ($asks > 2) {
            $out[] = "faqs: {$asks} sin respuesta y van hasta 2 (el dueño ya completa los datos)";
        }

        return $out;
    }

    /** @return list<string> */
    private static function pipeline(Kit $kit): array
    {
        if ($kit->pipeline === null) {
            return [];
        }
        $stages = $kit->pipeline['stages'];
        $keys = array_column($stages, 'key');
        $out = [...self::length('pipeline.name', $kit->pipeline['name'], 3, 60), ...self::unique('pipeline.stages', $keys, 'clave'), ...self::unique('pipeline.stages', array_column($stages, 'label'), 'nombre')];
        if (count($stages) < 4 || count($stages) > 8 || ($keys[0] ?? '') !== 'new' || array_slice($keys, -2) !== ['won', 'lost']) {
            $out[] = 'pipeline.stages: de 4 a 8 etapas; la primera es «new» y las dos últimas «won» y «lost»';
        }
        foreach ($stages as $i => $s) {
            $kind = in_array($s['key'], ['won', 'lost'], true) ? $s['key'] : 'open';
            if ($s['kind'] !== $kind || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $s['key']) !== 1) {
                $out[] = "pipeline.stages[{$i}]: la clave «{$s['key']}» con el tipo «{$s['kind']}» no sirve";
            }
            $out = [...$out, ...self::length("pipeline.stages[{$i}].label", $s['label'], 3, 30)];
        }
        if ($stages === VerticalCatalog::stages($kit->vertical)) {
            $out[] = 'pipeline: es igual al de su tipo de negocio; déjalo en null';
        }
        if (! ApplyVerticalDefaults::isPreset($stages)) {
            $out[] = 'pipeline: no está entre los de fábrica (VerticalCatalog::presets) y se tomaría por uno del negocio';
        }

        return $out;
    }

    /** @return list<string> */
    private static function organizing(Kit $kit): array
    {
        $out = [...self::unique('labels', array_map(KitText::name(...), array_column($kit->labels, 'name')), 'etiqueta'), ...self::unique('fields', array_map(KitText::name(...), array_column($kit->fields, 'label')), 'nombre')];
        foreach ($kit->labels as $i => $l) {
            $out = [...$out, ...self::length("labels[{$i}].name", $l['name'], 3, ChatOrganizing::LABEL_MAX), ...self::length("labels[{$i}].when", $l['when'], 15, ChatOrganizing::WHEN_MAX)];
        }
        foreach ($kit->fields as $i => $f) {
            $at = "fields[{$i}]";
            $out = [...$out, ...self::length("{$at}.label", $f['label'], 3, ContactField::LABEL_MAX)];
            if (! in_array($f['type'], ContactField::TYPES, true)) {
                $out[] = "{$at}.type: «{$f['type']}» no es un tipo de dato (".implode(', ', ContactField::TYPES).')';
            }
            $options = $f['options'] ?? [];
            if ($f['type'] === 'enum' ? count($options) < 2 || count($options) > ContactField::OPTIONS_MAX || array_filter($options, fn (string $o): bool => mb_strlen($o) > ContactField::OPTION_MAX) !== [] : $options !== []) {
                $out[] = "{$at}.options: de 2 a ".ContactField::OPTIONS_MAX.' opciones cortas, solo en un dato de tipo «enum»';
            }
            if ($f['sensitive'] && $f['ai_fill']) {
                $out[] = "{$at}: un dato sensible (salud, creencias…) no lo llena la IA";
            }
            if (! $f['sensitive'] && ! $f['ai_fill']) {
                $out[] = "{$at}: si no es sensible, que lo llene la IA (ai_fill) o nadie lo va a llenar";
            }
            if ($f['ai_fill']) {
                $out = [...$out, ...self::length("{$at}.ai_hint", (string) $f['ai_hint'], 10, ContactField::HINT_MAX)];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function library(Kit $kit): array
    {
        $out = [...self::unique('flows', $kit->flows, 'clave'), ...self::unique('templates', $kit->templates, 'clave')];
        $audience = $kit->vertical === Verticals::STORE ? 'store' : 'services';
        foreach ($kit->flows as $i => $key) {
            $flow = FlowLibrary::find($key);
            if ($flow === null || $flow['graph'] === null) {
                $out[] = "flows[{$i}]: «{$key}» no se puede crear desde la biblioteca";

                continue;
            }
            $verticals = LibraryCatalog::verticals($key);
            if (! in_array(LibraryCatalog::audience($key), [$audience, 'both'], true) || ($verticals !== null && ! in_array($kit->vertical, $verticals, true))) {
                $out[] = "flows[{$i}]: «{$key}» no es para este tipo de negocio";
            }
            foreach (array_intersect(CreateFlowFromLibrary::EXCLUSIVE[$key] ?? [], $kit->flows) as $sibling) {
                $out[] = "flows[{$i}]: «{$key}» y «{$sibling}» hacen lo mismo; deja una";
            }
        }
        $gallery = array_column(TemplateLibrary::gallery(null, $kit->vertical), 'key');
        foreach (array_diff($kit->templates, $gallery) as $key) {
            $out[] = "templates: «{$key}» no está en la galería para este tipo de negocio";
        }

        return $out;
    }

    /** @return list<string> */
    private static function services(Kit $kit): array
    {
        $out = self::unique('services', array_map(KitText::name(...), array_column($kit->services, 'name')), 'nombre');
        foreach ($kit->services as $i => $s) {
            $at = "services[{$i}]";
            $out = [...$out, ...self::length("{$at}.name", $s['name'], 4, 80), ...self::length("{$at}.description", (string) $s['description'], 10, 200), ...self::length("{$at}.offer_when", (string) $s['offer_when'], 15, 300)];
            if ($s['duration_min'] < 5 || $s['duration_min'] > 600 || $s['duration_min'] % 5 !== 0) {
                $out[] = "{$at}.duration_min: de 5 a 600 minutos, de 5 en 5";
            }
            if (! in_array($s['location'], BookingService::LOCATIONS, true)) {
                $out[] = "{$at}.location: elige uno de ".implode(', ', BookingService::LOCATIONS);
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function quickReplies(Kit $kit): array
    {
        $out = [...self::unique('quick_replies', array_column($kit->quickReplies, 'shortcut'), 'atajo'), ...self::unique('quick_replies', array_map(KitText::name(...), array_column($kit->quickReplies, 'title')), 'título')];
        foreach ($kit->quickReplies as $i => $q) {
            $at = "quick_replies[{$i}]";
            $out = [...$out, ...self::length("{$at}.title", $q['title'], 4, 60), ...self::length("{$at}.body", $q['body'], 20, 400)];
            if (preg_match('/^[a-z0-9_-]{2,32}$/', $q['shortcut']) !== 1) {
                $out[] = "{$at}.shortcut: «{$q['shortcut']}» va en minúsculas, sin tildes ni espacios";
            }
            if (QuickReplyContent::unknown($q['body']) !== []) {
                $out[] = "{$at}.body: usa solo datos del contacto o del negocio ({{ contacto.nombre }})";
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function tests(Kit $kit): array
    {
        $out = self::unique('tests', array_map(KitText::name(...), array_column($kit->tests, 'name')), 'nombre');
        foreach ($kit->tests as $i => $t) {
            $check = Validator::make(['situation' => $t['situation']] + $t, SaveAgentTestCase::rules());
            foreach ($check->errors()->all() as $error) {
                $out[] = "tests[{$i}]: {$error}";
            }
            if ($t['criteria'] === [] && $t['expect'] === []) {
                $out[] = "tests[{$i}]: dile qué debe pasar (criteria o expect)";
            }
            if (isset($t['expect']['procedure']) && ! in_array($t['expect']['procedure'], array_column($kit->procedures, 'key'), true)) {
                $out[] = "tests[{$i}].expect.procedure: «{$t['expect']['procedure']}» no es una situación de este oficio";
            }
        }
        if (array_filter($kit->tests, fn (array $t): bool => $t['expect']['handoff'] ?? false) === []) {
            $out[] = 'tests: al menos una prueba tiene que terminar en una persona (expect.handoff)';
        }

        return $out;
    }

    /**
     * Lo que revisa en todos los textos: que no invente (cifras, marcas, ciudades), que los espacios existan y caigan bien en la
     * frase, que no use palabras nuestras y que trate igual al cliente en todas partes.
     *
     * @return list<string>
     */
    private static function words(Kit $kit): array
    {
        $out = [];
        $keys = array_column($kit->blanks, 'key');
        $names = '/(?<![\p{L}\p{N}])('.implode('|', array_map(fn (string $n): string => preg_quote($n, '/'), self::NAMES)).')(?![\p{L}\p{N}])/u';
        $alsoWords = '/(?<=[\p{L},;:] )('.implode('|', self::NAMES_ALSO_WORDS).')(?![\p{L}\p{N}])/u';
        // El nombre de una herramienta (`create_checkout_link`) no lo lee nadie: no cuenta como palabra del texto.
        $jargon = '/(?<![\p{L}\p{N}_])('.implode('|', self::JARGON).')(?![\p{L}\p{N}_])/iu';
        foreach (self::texts($kit) as $at => $text) {
            if (preg_match('/[\d$€%]/u', $text, $m) === 1) {
                $out[] = "{$at}: trae «{$m[0]}»; los precios, las horas y las cantidades son del negocio (van como espacio) y los números que sí van se escriben con letras";
            }
            if (preg_match($names, KitCatalog::plainText($text), $m) === 1 || preg_match($alsoWords, $text, $m) === 1) {
                $out[] = "{$at}: nombra «{$m[1]}»; las marcas y las ciudades son de cada negocio";
            }
            if (preg_match($jargon, $text, $m) === 1) {
                $out[] = "{$at}: dice «{$m[1]}»; dilo como lo diría el dueño";
            }
            if (KitText::blanksIn($text) !== [] && preg_match(self::FILLS, $at) !== 1) {
                $out[] = "{$at}: aquí no se llenan los espacios; di «la ficha» («el precio desde que está en la ficha»)";
            }
            foreach (array_diff(KitText::blanksIn($text), $keys) as $blank) {
                $out[] = "{$at}: el espacio [{$blank}] no está declarado en blanks";
            }
            if (preg_match('/[\[\]]/u', (string) preg_replace(KitText::BLANK, '', $text)) === 1) {
                $out[] = "{$at}: tiene corchetes que no son un espacio declarado";
            }
            if (preg_match_all(KitText::BLANK, $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [$blank, $offset]) {
                    $before = rtrim(substr($text, 0, $offset), ' ');
                    $after = substr($text, $offset + strlen($blank), 1);
                    if (! ($before === '' || preg_match('/[:.\n]$/', $before) === 1) || ! in_array($after, ['', '.', "\n"], true)) {
                        $out[] = "{$at}: el espacio {$blank} va después de dos puntos o empezando la frase, y la cierra (así cualquier respuesta se lee bien)";
                    }
                }
            }
            if (preg_match('/\s{2,}(?!\n)|\s$|^\s| ,| \./u', str_replace("\n", '', $text)) === 1) {
                $out[] = "{$at}: revisa los espacios de más";
            }
        }
        $usted = ($kit->agent['personality']['address'] ?? 'tu') === 'usted';
        $wrong = $usted
            ? '/(?<![\p{L}])(tú|te|ti|tu|tus|contigo|puedes|quieres|tienes|necesitas|buscas|eres|estás|cuéntame|cuéntanos|escríbenos|envíanos|dime|dinos|avísanos|mándanos)(?![\p{L}])/iu'
            : '/(?<![\p{L}])(usted|ustedes|su|sus|le|les|cuénteme|cuéntenos|escríbanos|envíenos|dígame|díganos|avísenos|mándenos)(?![\p{L}])/iu';
        foreach (self::toCustomer($kit) as $at => $text) {
            if (preg_match($wrong, $text, $m) === 1) {
                $out[] = "{$at}: dice «{$m[1]}» y este agente trata de «".($usted ? 'usted' : 'tú').'»';
            }
        }

        return $out;
    }

    /** @return list<string> lo de un solo país que se coló en el texto común o en el de otro */
    private static function local(Kit $kit, ?string $country): array
    {
        $out = [];
        foreach (array_diff_key(self::LOCAL, [(string) $country => true]) as $owner => $names) {
            $pattern = '/(?<![\p{L}\p{N}])('.implode('|', $names).')(?![\p{L}\p{N}])/u';
            foreach (self::texts($kit) as $at => $text) {
                if (preg_match($pattern, $text, $m) === 1) {
                    $out[] = "{$at}: nombra «{$m[1]}», que no existe en todos los países: va solo en «".strtolower($owner).'»';
                }
            }
        }

        return $out;
    }

    /**
     * Las palabras de un país que no aparecen en ningún texto: sobran o están mal escritas.
     *
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private static function deadWords(string $key, array $raw): array
    {
        $out = [];
        foreach (KitCatalog::COUNTRIES as $country) {
            $code = strtolower($country);
            $words = (array) ($raw[$code]['words'] ?? []);
            foreach ($words as $word => $to) {
                // Si empieza por «¿» no se sabe si la palabra iba con mayúscula: «¿lo puedo apartar…?».
                if (preg_match('/^\p{L}/u', (string) $word) !== 1 || preg_match('/^\p{L}/u', (string) $to) !== 1) {
                    $out[] = "{$key} · {$code}.words: «{$word}» tiene que empezar por una letra, y su cambio también";
                }
                $without = $raw;
                unset($without[$code]['words'][$word]);
                if (self::texts(KitCatalog::fromArray($key, $raw, $country)) === self::texts(KitCatalog::fromArray($key, $without, $country))) {
                    $out[] = "{$key} · {$code}.words: «{$word}» no aparece en ningún texto";
                }
            }
        }

        return $out;
    }

    /** @return array<string, string> lo que lee un cliente (o lo que el agente le dice casi igual) */
    private static function toCustomer(Kit $kit): array
    {
        $out = [];
        foreach ($kit->faqs as $i => $f) {
            $out["faqs[{$i}].answer"] = (string) $f['answer'];
        }
        foreach ($kit->quickReplies as $i => $q) {
            $out["quick_replies[{$i}].body"] = $q['body'];
        }
        foreach ($kit->blanks as $i => $b) {
            $out["blanks[{$i}].chips"] = implode("\n", $b['chips']);
        }

        return $out;
    }

    /** @return array<string, string> todos los textos del oficio, con el lugar donde están */
    private static function texts(Kit $kit): array
    {
        $out = ['name' => $kit->name, 'examples' => $kit->examples, 'summary' => $kit->summary, 'agent.scope' => (string) $kit->agent['scope'], 'pipeline.name' => (string) ($kit->pipeline['name'] ?? '')];
        $rows = ['blanks' => $kit->blanks, 'agent.sections' => $kit->agent['sections'], 'procedures' => $kit->procedures, 'faqs' => $kit->faqs, 'pipeline.stages' => $kit->pipeline['stages'] ?? [],
            'labels' => $kit->labels, 'fields' => $kit->fields, 'services' => $kit->services, 'quick_replies' => $kit->quickReplies, 'tests' => $kit->tests];
        foreach ($rows as $part => $list) {
            foreach ($list as $i => $row) {
                foreach ($row as $field => $value) {
                    if (in_array($field, ['key', 'profile', 'tools', 'same_as', 'kind', 'type', 'shortcut', 'location', 'expect', 'situation'], true)) {
                        continue;
                    }
                    foreach (is_array($value) ? $value : [$value] as $j => $item) {
                        $text = is_array($item) ? (string) ($item['text'] ?? '') : (is_string($item) ? $item : '');
                        if ($text !== '') {
                            // Los pasos salen numerados («1. …»): el número no es una cifra del texto.
                            $out["{$part}[{$i}].{$field}".(is_array($value) ? "[{$j}]" : '')] = $field === 'steps' ? (string) preg_replace('/^\d+\. /m', '', $text) : $text;
                        }
                    }
                }
            }
        }

        return array_filter($out, fn (string $t): bool => $t !== '');
    }

    /** @return list<string> */
    private static function length(string $at, string $text, int $min, int $max): array
    {
        $n = mb_strlen(trim($text));

        return match (true) {
            $n === 0 => ["{$at}: está vacío"],
            $n < $min => ["{$at}: es muy corto ({$n} letras; van desde {$min})"],
            $n > $max => ["{$at}: es muy largo ({$n} letras; van hasta {$max})"],
            default => [],
        };
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function unique(string $at, array $values, string $what): array
    {
        return array_values(array_map(fn (string $v): string => "{$at}: {$what} repetida «{$v}»", array_keys(array_filter(array_count_values($values), fn (int $n): bool => $n > 1))));
    }
}
