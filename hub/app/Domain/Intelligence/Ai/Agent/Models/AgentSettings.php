<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMail;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Support\Cache\RequestMemo;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración del agente de ventas (una fila por espacio de trabajo,
 * modelo-de-datos.md §14). Sin fila, el agente está apagado.
 *
 * La **ficha del negocio** (`profile`, 0.5.0) va siempre en las instrucciones del agente, en caché: qué hace el
 * negocio, lo que ofrece con sus precios «desde», cobertura, horarios, contacto, pagos, cambios y preguntas
 * frecuentes cortas. Reemplaza a las políticas de antes (`policies`, que se copiaron a la ficha y quedan solo para
 * volver atrás); sin ficha guardada se leen las políticas. Tope: `igr-ai.knowledge.profile_words` palabras.
 *
 * @property string $workspace_id
 * @property bool $enabled
 * @property string $default_mode off | assist | auto
 * @property string|null $scope
 * @property string|null $tone
 * @property string|null $persona_name nombre con el que se presenta (0.6.0); vacío: «del equipo de …»
 * @property array<string, string>|null $policies shipping, returns, payment_methods, hours, other (antes de la ficha)
 * @property array<string, string>|null $profile la ficha: PROFILE_KEYS
 * @property array<string, mixed>|null $handoff_rules keywords e intents (opcionales: siempre pasan a una persona), on_sale, on_booking y notify_sale
 *                                                    (0.8.0: pasar el chat al equipo cuando el cliente decide comprar o agenda), hours (de antes; ahora `attention`)
 * @property array<string, mixed>|null $attention cuándo y a quién atiende (0.8.0): when, wait_minutes, instant_out_of_hours, who,
 *                                                resume_hours (`attentionRules()` con los valores por defecto)
 * @property array<string, mixed>|null $discount_rules enabled, coupon_code, min_subtotal, description
 * @property array<string, mixed>|null $personality cómo habla (0.10.0): style, address, emojis, length, greeting (`personalityRules()`)
 * @property string|null $avatar el emoji con el que aparece en la bandeja y el estudio (0.10.0)
 * @property string|null $instructions instrucciones propias del negocio (0.10.0); desde la 0.17.0, el texto unido de las secciones (para volver atrás)
 * @property list<array<string, mixed>>|null $instruction_sections las instrucciones por secciones (0.17.0): key, title, body y conditions (`instructionSections()`)
 * @property array<string, bool>|null $skills qué puede hacer (0.10.0, SKILLS); null: todo
 * @property array<string, mixed>|null $follow_up seguimiento cuando el cliente deja de responder (0.10.0; completo desde la 0.73.0, `FollowUpRules`): enabled, steps, team, best_hour, ask_permission, other_channels, paid_templates (antes, after_hours y max)
 * @property array<string, mixed>|null $learning cómo aprende (0.12.0): mode (auto | review | off), memory y ask (0.13.0: te hace preguntas) (`learningRules()`)
 * @property array<string, mixed>|null $quality calidad medible (0.18.0): score_chats y test_before_publish (`qualityRules()`)
 * @property array<string, mixed>|null $review revisor en temas delicados (0.22.0, `reviewRules()`): entra en el borrador que se publica
 * @property list<array<string, mixed>>|null $routing a quién va cada chat (0.23.0, `AgentRouting::normalize`): entra en el borrador que se publica
 * @property array<string, mixed>|null $organize lo que ordena en el chat (0.24.0, `organizeRules()`): etiquetas, campos, notas, cerrar y la etapa del lead (0.46.0); entra en el borrador
 * @property array<string, mixed>|null $mail cómo atiende los correos (0.96.0, `mailRules()`): apagado de fábrica; entra en el borrador
 * @property array<string, mixed>|null $charges lo que puede cobrar (0.80.0, `chargeRules()`): una lista del negocio, apagada de fábrica; entra en el borrador
 * @property array<string, mixed>|null $permissions qué hace falta para dar un cupón, mandar un cobro, cancelar una cita o moverla (0.90.0, `OwnThings`); null: como siempre. Al instante, fuera del borrador
 * @property array<string, mixed>|null $draft el borrador sin publicar (0.17.0, `AgentConfig`): {settings: {campo: valor}, updated_by, updated_at}; la fila es lo publicado
 * @property array<string, array<string, mixed>>|null $public_profile qué políticas de la ficha se muestran en la página de ayuda (0.91.0, `HelpPage\Support\HelpItems`)
 * @property int $max_steps
 * @property string|null $updated_by
 */
class AgentSettings extends Model
{
    use BelongsToWorkspace;

    public const MODES = ['off', 'assist', 'auto'];

    private const MEMO_BUCKET = 'agent.settings';

    /** Cuándo responde (0.8.0): al instante, si nadie del equipo responde en `wait_minutes`, o solo fuera del horario. */
    public const WHEN = ['always', 'no_reply', 'out_of_hours'];

    /** A quién atiende: todos los chats o solo los contactos nuevos (sin compras ni conversaciones antes). */
    public const WHO = ['everyone', 'new_contacts'];

    /** Horas sin que el equipo escriba para que la IA vuelva a un chat que tomó una persona (null: al cerrarlo). */
    public const RESUME_HOURS = [1, 2, 6, 12, 24, 48];

    public const POLICY_KEYS = ['shipping', 'returns', 'payment_methods', 'hours', 'other'];

    /** Partes de la ficha, en el orden en que las lee el agente. */
    public const PROFILE_KEYS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'faq', 'other'];

    /** Cómo habla (0.10.0): estilo, trato, emojis y largo de los mensajes. */
    public const STYLES = ['warm', 'professional', 'cheerful', 'direct'];

    public const ADDRESS = ['tu', 'usted'];

    public const EMOJIS = ['none', 'few', 'some'];

    public const LENGTHS = ['short', 'normal', 'detailed'];

    /**
     * Habilidades que se pueden apagar (0.10.0) y las herramientas de cada una. Pasar el chat a una persona siempre está.
     *
     * @var array<string, list<string>>
     */
    public const SKILLS = [
        // `prepare_product_charge` (0.95.0): el cobro que revisa el equipo cuando la tienda no está en vivo.
        'products' => ['search_products', 'get_product', 'send_product_photos', 'prepare_product_charge'],
        'cart' => ['create_checkout_link'],
        // Pedidos desde el chat (0.48.0): cancelar o cambiar la dirección, siempre con la confirmación del cliente.
        // Y quedar de avisarle cuando su pedido cambie (0.87.0).
        'orders' => ['get_order_status', 'request_order_change', 'check_later'],
        'loyalty' => ['get_loyalty_balance'],
        'booking' => ['list_booking_services', 'offer_appointment_slots', 'my_appointments', 'reschedule_appointment', 'cancel_appointment', 'pay_appointment_balance', 'my_packages', 'list_packages', 'send_package_link', 'book_appointment'],
        'qualification' => ['get_qualification', 'save_qualification_answer'],
        // Cotizar con el cotizador del negocio (0.33.0, K6).
        'quotes' => ['list_quote_calculators', 'calculate_quote', 'prepare_quote'],
        'knowledge' => ['search_knowledge'],
        // Mandar los archivos de la biblioteca que el negocio marcó (0.87.0): sin ninguno marcado, no cambia nada.
        'files' => ['send_file'],
        // Contar lo que dicen las reseñas publicadas (0.87.0): también apaga la calificación en los productos que encuentra.
        'reviews' => ['read_reviews'],
        // Acciones propias (0.22.0): la regla mira el prefijo `action_` (una herramienta por acción), así la habilidad apaga todas.
        'actions' => [],
    ];

    /** Tope de las instrucciones propias, todas las secciones juntas (0.17.0; antes 2.000 en un solo texto). */
    public const INSTRUCTIONS_MAX = 8000;

    /** Tope de una sección de las instrucciones, de su título y cuántas secciones (0.17.0). */
    public const SECTION_MAX = 3000;

    public const SECTION_TITLE_MAX = 60;

    public const SECTIONS_MAX = 10;

    /** Las secciones que se sugieren al empezar: tono y estilo, cómo vende, límites y casos especiales. */
    public const SUGGESTED_SECTIONS = ['tono', 'ventas', 'limites', 'casos'];

    /** La sección que toman las instrucciones de antes de la 0.17.0 (un solo texto). */
    public const LEGACY_SECTION = 'general';

    /** La clave de una sección: minúsculas, números y guion bajo. */
    public const SECTION_KEY = '/^[a-z0-9_]{1,32}$/';

    /** Cómo aprende del equipo (0.12.0): solo (y te muestra lo que aprendió), pidiendo aprobación o nada. */
    public const LEARNING_MODES = ['auto', 'review', 'off'];

    /** Cuando no sabe algo (0.87.0): le pregunta al equipo y sigue atendiendo, o pasa el chat. */
    public const UNKNOWN_ANSWER = ['ask_team', 'handoff'];

    /** Minutos de horario abierto que espera la respuesta del equipo antes de pasar el chat (0.87.0). */
    public const TEAM_WAIT_MINUTES = [5, 15, 30, 60, 120];

    public const TEAM_WAIT_DEFAULT = 15;

    protected $table = 'ai_agent_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['workspace_id', 'enabled', 'default_mode', 'scope', 'tone', 'persona_name', 'personality', 'avatar', 'instructions', 'instruction_sections', 'skills', 'policies', 'profile',
        'handoff_rules', 'attention', 'follow_up', 'learning', 'discount_rules', 'max_steps', 'draft', 'quality', 'review', 'routing', 'organize', 'charges', 'mail', 'permissions', 'updated_by'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'policies' => 'array',
            'profile' => 'array',
            'handoff_rules' => 'array',
            'attention' => 'array',
            'personality' => 'array',
            'instruction_sections' => 'array',
            'skills' => 'array',
            'follow_up' => 'array',
            'learning' => 'array',
            'quality' => 'array',
            'review' => 'array',
            'routing' => 'array',
            'organize' => 'array',
            'charges' => 'array',
            'mail' => 'array',
            'permissions' => 'array',
            'draft' => 'array',
            'discount_rules' => 'array',
            'public_profile' => 'array',
            'max_steps' => 'integer',
        ];
    }

    /**
     * La configuración del espacio de trabajo activo, o una sin guardar con los valores por defecto. En una petición de
     * lectura se lee una vez (el Inicio la pide desde varias partes) y cada quien recibe su copia: cambiar la que le tocó
     * no cambia la de los demás. Guardarla o borrarla olvida la de la petición.
     */
    public static function current(string $workspaceId): self
    {
        $settings = RequestMemo::current()->remember(self::MEMO_BUCKET, $workspaceId, fn (): self => self::query()->where('workspace_id', $workspaceId)->first() ?? new self([
            'workspace_id' => $workspaceId, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
            'policies' => [], 'profile' => null, 'handoff_rules' => self::defaultHandoff(), 'attention' => self::defaultAttention(), 'discount_rules' => ['enabled' => false],
        ]), 4);

        return RequestMemo::current()->enabled() ? clone $settings : $settings;
    }

    protected static function booted(): void
    {
        $forget = fn () => RequestMemo::current()->forget(self::MEMO_BUCKET);
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Traspaso a una persona (0.8.0): lo decide la IA leyendo la conversación (pide una persona, se molesta, necesita
     * algo que no puede resolver). Las palabras y la intención son opcionales y, si se guardan, siempre pasan el chat.
     * `on_sale` y `on_booking`: pasarlo al equipo cuando el cliente decide comprar o cuando agenda una cita.
     * `notify_sale` (0.14.0): sin `on_sale`, la IA sigue atendiendo y te avisa cuando el cliente concreta algo (decide
     * comprar, deja los datos del pedido, pide que lo contacten) con la herramienta `notify_team`.
     * `unreadable_media` (0.16.0): si no pudo escuchar una nota de voz ni ver una foto o un PDF, `ask` le pide al cliente
     * que lo escriba y `handoff` pasa el chat al equipo.
     * `unknown_answer` (0.87.0): cuando no sabe algo, `ask_team` se lo pregunta al equipo y sigue atendiendo, y `handoff` pasa
     * el chat. `team_wait_minutes`: cuánto espera esa respuesta, en el horario del negocio, antes de pasar el chat.
     *
     * @return array<string, mixed>
     */
    public static function defaultHandoff(): array
    {
        return ['keywords' => [], 'intents' => [], 'on_sale' => false, 'on_booking' => false, 'notify_sale' => true, 'unreadable_media' => 'ask',
            'unknown_answer' => 'ask_team', 'team_wait_minutes' => self::TEAM_WAIT_DEFAULT];
    }

    /** @return array{when: string, wait_minutes: int, instant_out_of_hours: bool, who: string, resume_hours: int|null} */
    public static function defaultAttention(): array
    {
        return ['when' => 'always', 'wait_minutes' => 5, 'instant_out_of_hours' => true, 'who' => 'everyone', 'resume_hours' => 12];
    }

    /**
     * Cuándo y a quién atiende, con los valores por defecto. Sin `attention` guardado (filas de antes de la 0.8.0 que no
     * pasaron por la migración), «solo fuera de horario» sale del horario viejo de `handoff_rules.hours`.
     *
     * @return array{when: string, wait_minutes: int, instant_out_of_hours: bool, who: string, resume_hours: int|null}
     */
    public function attentionRules(): array
    {
        $saved = (array) ($this->attention ?? []);
        $legacy = (($this->handoff_rules ?? [])['hours']['mode'] ?? null) === 'out_of_hours' ? ['when' => 'out_of_hours'] : [];
        $a = array_replace(self::defaultAttention(), $legacy, $saved);
        $resume = $a['resume_hours'] ?? null;

        return [
            'when' => in_array($a['when'], self::WHEN, true) ? (string) $a['when'] : 'always',
            'wait_minutes' => max(1, min(120, (int) $a['wait_minutes'])),
            'instant_out_of_hours' => (bool) $a['instant_out_of_hours'],
            'who' => in_array($a['who'], self::WHO, true) ? (string) $a['who'] : 'everyone',
            'resume_hours' => $resume === null ? null : max(1, min(168, (int) $resume)),
        ];
    }

    /**
     * Cómo habla, con los valores por defecto (cercano, tuteando, como mucho un emoji, mensajes cortos).
     *
     * @return array{style: string, address: string, emojis: string, length: string, greeting: string|null}
     */
    public function personalityRules(): array
    {
        $p = (array) ($this->personality ?? []);
        $pick = fn (string $key, array $allowed, string $default): string => in_array($p[$key] ?? null, $allowed, true) ? (string) $p[$key] : $default;
        $greeting = trim((string) ($p['greeting'] ?? ''));

        return [
            'style' => $pick('style', self::STYLES, 'warm'),
            'address' => $pick('address', self::ADDRESS, 'tu'),
            'emojis' => $pick('emojis', self::EMOJIS, 'few'),
            'length' => $pick('length', self::LENGTHS, 'short'),
            'greeting' => $greeting !== '' ? mb_substr($greeting, 0, 200) : null,
        ];
    }

    /** @return array<string, bool> cada habilidad, prendida o apagada (sin guardar: todas prendidas) */
    public function skillRules(): array
    {
        $saved = (array) ($this->skills ?? []);
        $out = [];
        foreach (array_keys(self::SKILLS) as $skill) {
            $out[$skill] = ! array_key_exists($skill, $saved) || (bool) $saved[$skill];
        }

        return $out;
    }

    /** ¿Puede usar esta herramienta? (las de una habilidad apagada no se ofrecen; pasar a una persona, siempre) */
    public function allowsTool(string $tool): bool
    {
        if (str_starts_with($tool, AgentAction::TOOL_PREFIX)) {
            return $this->skillRules()['actions'];
        }
        foreach (self::SKILLS as $skill => $tools) {
            if (in_array($tool, $tools, true)) {
                return $this->skillRules()[$skill];
            }
        }

        return true;
    }

    /**
     * El seguimiento automático (0.10.0, completo desde la 0.73.0) con los valores por defecto (apagado).
     *
     * @return array{enabled: bool, steps: list<int>, team: bool, best_hour: bool, ask_permission: bool, other_channels: bool, paid_templates: bool}
     */
    public function followUpRules(): array
    {
        $stored = $this->follow_up;

        return FollowUpRules::from(is_array($stored) ? $stored : null);
    }

    /**
     * Calidad medible (0.18.0, inteligencia.md §6.15), con los valores por defecto: calificar los chats (encendido) y
     * correr los casos de prueba antes de cada publicación (apagado). Se guarda al instante, fuera del borrador.
     *
     * @return array{score_chats: bool, test_before_publish: bool}
     */
    public function qualityRules(): array
    {
        $q = (array) ($this->getAttribute('quality') ?? []);

        return ['score_chats' => (bool) ($q['score_chats'] ?? true), 'test_before_publish' => (bool) ($q['test_before_publish'] ?? false)];
    }

    /**
     * El revisor en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §3.3), con los valores por defecto: apagado;
     * los cuatro temas de fábrica encendidos; hasta 10 propios; vence a los 15 minutos y entonces pasa el chat al equipo;
     * mientras tanto le dice al cliente que lo está revisando con el equipo.
     *
     * @return array{enabled: bool, topics: array<string, bool>, custom: list<array{key: string, title: string, description: string}>,
     *               timeout_minutes: int, on_timeout: string, hold_message: bool, hold_text: string|null}
     */
    public function reviewRules(): array
    {
        $r = (array) ($this->getAttribute('review') ?? []);
        $saved = (array) ($r['topics'] ?? []);
        $topics = [];
        foreach (ReviewTopics::BUILT_IN as $key) {
            $topics[$key] = ! array_key_exists($key, $saved) || (bool) $saved[$key];
        }
        $custom = [];
        foreach ((array) ($r['custom'] ?? []) as $c) {
            $key = is_array($c) ? (string) ($c['key'] ?? '') : '';
            $title = is_array($c) ? trim((string) ($c['title'] ?? '')) : '';
            if (preg_match(self::SECTION_KEY, $key) !== 1 || $title === '' || in_array($key, ReviewTopics::BUILT_IN, true) || in_array($key, array_column($custom, 'key'), true)) {
                continue;
            }
            $custom[] = ['key' => $key, 'title' => mb_substr($title, 0, ReviewTopics::TITLE_MAX), 'description' => mb_substr(trim((string) ($c['description'] ?? '')), 0, ReviewTopics::DESCRIPTION_MAX)];
        }
        $timeout = (int) ($r['timeout_minutes'] ?? 15);
        $holdText = trim((string) ($r['hold_text'] ?? ''));

        return [
            'enabled' => (bool) ($r['enabled'] ?? false),
            'topics' => $topics,
            'custom' => array_slice($custom, 0, ReviewTopics::CUSTOM_MAX),
            'timeout_minutes' => in_array($timeout, ReviewTopics::TIMEOUTS, true) ? $timeout : 15,
            'on_timeout' => in_array($r['on_timeout'] ?? null, ReviewTopics::ON_TIMEOUT, true) ? (string) $r['on_timeout'] : 'handoff',
            'hold_message' => (bool) ($r['hold_message'] ?? true),
            // El de fábrica no es un cambio (0.77.0): la pantalla lo muestra escrito y lo devolvía al guardar cualquier cosa.
            'hold_text' => $holdText !== '' && $holdText !== ReviewTopics::defaultHoldText() ? mb_substr($holdText, 0, ReviewTopics::HOLD_TEXT_MAX) : null,
        ];
    }

    /**
     * Cómo aprende (0.12.0, inteligencia.md §6.9), con los valores por defecto: aprende solo de lo que hace el equipo (las
     * lecciones con cifras siempre esperan aprobación) y recuerda lo que dice cada persona.
     *
     * @return array{mode: string, memory: bool, ask: bool, organize: bool}
     */
    public function learningRules(): array
    {
        $l = (array) ($this->learning ?? []);

        return [
            'mode' => in_array($l['mode'] ?? null, self::LEARNING_MODES, true) ? (string) $l['mode'] : 'auto',
            'memory' => (bool) ($l['memory'] ?? true),
            // Te hace preguntas para mejorar (0.13.0): lo que no sabe, lo que duda y lo que falta en la ficha.
            'ask' => (bool) ($l['ask'] ?? true),
            // Ordena lo que sabe (0.14.0): revisa todo junto y propone arreglar lo que choca, se repite o está en otro lugar.
            'organize' => (bool) ($l['organize'] ?? true),
        ];
    }

    /**
     * Lo que ordena en el chat (0.24.0, inteligencia.md §6.19), con los valores por defecto: todo apagado.
     *
     * @return array{labels: array{enabled: bool, list: list<array{name: string, when: string}>}, fields: array{enabled: bool},
     *               notes: array{enabled: bool, when: string|null}, close: array{enabled: bool, when: string|null},
     *               stage: array{enabled: bool}}
     */
    public function organizeRules(): array
    {
        return ChatOrganizing::normalize($this->getAttribute('organize'));
    }

    /**
     * Lo que puede cobrar (0.80.0, inteligencia.md §6.21), con los valores por defecto: apagado y sin lista.
     *
     * @return array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array{key: string, concept: string, amount: string, kind: string, when: string|null}>}
     */
    public function chargeRules(): array
    {
        return AgentCharges::normalize($this->getAttribute('charges'));
    }

    /**
     * Cómo atiende los correos (0.96.0, docs/diseno/correo-que-entra.md §4.3), con los valores por defecto: no contesta.
     *
     * @return array{mode: string, addresses: array<string, string>, tone: string|null, length: string, emojis: string, greeting: string|null, closing: string|null, examples: list<array{id: string, mail: string, reply: string}>}
     */
    public function mailRules(): array
    {
        return AgentMail::normalize($this->getAttribute('mail'));
    }

    /** @return array<string, mixed> las reglas de traspaso con los valores por defecto */
    public function handoffRules(): array
    {
        return array_replace(self::defaultHandoff(), (array) ($this->handoff_rules ?? []));
    }

    /**
     * Cuando no sabe algo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): si le pregunta al equipo y cuánto espera.
     *
     * @return array{asks: bool, wait_minutes: int}
     */
    public function teamQuestionRules(): array
    {
        $rules = $this->handoffRules();
        $wait = (int) $rules['team_wait_minutes'];

        return ['asks' => $rules['unknown_answer'] !== 'handoff', 'wait_minutes' => in_array($wait, self::TEAM_WAIT_MINUTES, true) ? $wait : self::TEAM_WAIT_DEFAULT];
    }

    /**
     * Las instrucciones del negocio por secciones (0.17.0), en su orden. Sin secciones guardadas, las instrucciones de
     * antes son la primera («Instrucciones generales»), así nada cambia para quien ya las tenía.
     *
     * @return list<array{key: string, title: string, body: string, conditions: array{hours: string, channels: list<string>, customer: string, source: string}, shared?: true}>
     */
    public function instructionSections(): array
    {
        $saved = $this->getAttribute('instruction_sections');
        if (is_array($saved)) {
            return self::normalizeSections($saved);
        }
        $legacy = trim((string) ($this->getAttribute('instructions') ?? ''));

        return $legacy === '' ? [] : [[
            'key' => self::LEGACY_SECTION, 'title' => __('Instrucciones generales'), 'body' => mb_substr($legacy, 0, self::INSTRUCTIONS_MAX),
            'conditions' => AgentConditions::ALWAYS,
        ]];
    }

    /**
     * Las secciones limpias: clave válida y única, título y texto recortados, sin secciones vacías ni más de
     * `SECTIONS_MAX`, y el texto de todas junto hasta `INSTRUCTIONS_MAX` (lo que sobra se corta al final). `shared`
     * (0.23.0) va solo si está encendido.
     *
     * @param  array<int|string, mixed>  $sections
     * @return list<array{key: string, title: string, body: string, conditions: array{hours: string, channels: list<string>, customer: string, source: string}, shared?: true}>
     */
    public static function normalizeSections(array $sections): array
    {
        $out = [];
        $seen = [];
        $left = self::INSTRUCTIONS_MAX;
        foreach (array_values($sections) as $i => $section) {
            if (! is_array($section) || count($out) >= self::SECTIONS_MAX || $left <= 0) {
                continue;
            }
            $body = mb_substr(trim((string) ($section['body'] ?? '')), 0, min(self::SECTION_MAX, $left));
            if ($body === '') {
                continue;
            }
            $key = (string) ($section['key'] ?? '');
            if (preg_match(self::SECTION_KEY, $key) !== 1 || isset($seen[$key])) {
                $key = 's'.($i + 1);
                while (isset($seen[$key])) {
                    $key .= '_';
                }
            }
            $seen[$key] = true;
            $title = mb_substr(trim((string) ($section['title'] ?? '')), 0, self::SECTION_TITLE_MAX);
            $item = ['key' => $key, 'title' => $title !== '' ? $title : __('Instrucciones'), 'body' => $body,
                'conditions' => AgentConditions::normalize($section['conditions'] ?? null)];
            // «También para los demás agentes» (0.23.0): solo se guarda encendido, así las secciones de antes no cambian.
            if (filter_var($section['shared'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $item['shared'] = true;
            }
            $out[] = $item;
            $left -= mb_strlen($body);
        }

        return $out;
    }

    /**
     * Todas las secciones en un texto, cada una con su título y su condición: lo que queda en `instructions` para volver
     * atrás y lo que cuenta como hecho del negocio para `ReplyGuard`.
     *
     * @param  list<array{key: string, title: string, body: string, conditions: array<string, mixed>}>|null  $sections
     */
    public function instructionsText(?array $sections = null): string
    {
        $parts = [];
        foreach ($sections ?? $this->instructionSections() as $s) {
            $when = AgentConditions::describe($s['conditions']);
            $parts[] = '## '.$s['title'].($when !== '' ? " ({$when})" : '')."\n".$s['body'];
        }

        return implode("\n\n", $parts);
    }

    /** Cuántos caracteres llevan las secciones (el medidor de la SPA cuenta igual: solo el texto). */
    public function instructionsLength(): int
    {
        return array_sum(array_map(fn (array $s) => mb_strlen($s['body']), $this->instructionSections()));
    }

    /** @return array<string, string> la ficha con texto, en orden (sin las partes vacías); sin ficha, las políticas de antes */
    public function profileTexts(): array
    {
        $profile = $this->profile ?? $this->policies ?? [];
        $out = [];
        foreach (self::PROFILE_KEYS as $key) {
            $text = trim((string) ($profile[$key] ?? ''));
            if ($text !== '') {
                $out[$key] = $text;
            }
        }

        return $out;
    }

    /** Palabras de la ficha (el medidor «ocupa ~N de 3.000 palabras»). */
    public function profileWords(): int
    {
        return KnowledgeText::wordCount(implode("\n", $this->profileTexts()));
    }

    /** @return array<string, string> las partes de la ficha que antes eran políticas (envíos, cambios, pagos, horarios y otras) */
    public function policyTexts(): array
    {
        return array_intersect_key($this->profileTexts(), array_flip(self::POLICY_KEYS));
    }
}
