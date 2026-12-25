<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\AgentQuestionSignals;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El agente le pregunta al dueño lo que no sabe o le genera dudas (0.13.0, función `agent_questions`, económica;
 * inteligencia.md §6.10). De vez en cuando revisa sus conversaciones (AgentQuestionSignals): lo que los clientes preguntaron
 * y no encontró, los chats que tuvo que pasar, lo que alguien marcó como error y lo que respondió con duda. Con eso arma
 * hasta 3 preguntas concretas para el dueño, agrupando lo que es lo mismo, con una respuesta sugerida cuando el equipo ya
 * respondió algo parecido. Nada se aprende sin que el dueño responda o apruebe (AnswerAgentQuestion).
 *
 * - Como mucho `MAX_PENDING` preguntas esperando: si el dueño no responde, el agente no insiste con más. Las que dejó la
 *   configuración (`setup`: la primera vez o un oficio, 0.89.0) no cuentan: no son lo que él preguntó.
 * - Sin nombres, correos ni teléfonos; las cifras de la pregunta deben estar en lo que vio, y las de la respuesta
 *   sugerida, en lo que escribió el equipo (si no, va sin sugerencia).
 * - Sin IA (apagada o sin saldo), pregunta igual con reglas: las preguntas sin respuesta que más se repiten y las partes
 *   importantes de la ficha que están vacías.
 * - Al haber preguntas nuevas, avisa a quien administra la bandeja (aviso `agent.questions`, según «Mis avisos»).
 */
final class GenerateAgentQuestions
{
    public const FEATURE = 'agent_questions';

    public const MAX_PENDING = 8;

    public const MAX_NEW = 3;

    /** Cuántos días hacia atrás mira la primera vez (o si se perdió la marca de la última revisión). */
    private const LOOKBACK_DAYS = 14;

    /** Las partes de la ficha que el agente pide si están vacías, en orden (envíos y cambios, solo si vende productos). */
    public const PROFILE_ASKS = ['about', 'offer', 'hours', 'payment_methods', 'contact', 'shipping', 'returns'];

    public const STORE_ONLY = ['shipping', 'returns'];

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @return list<AgentQuestion> las preguntas nuevas
     */
    public function handle(Workspace $workspace): array
    {
        $settings = AgentSettings::current($workspace->id);
        if (! $settings->enabled || ! $settings->learningRules()['ask']) {
            return [];
        }
        $pending = AgentQuestion::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->where('origin', '!=', 'setup')->count();
        $room = min(self::MAX_NEW, self::MAX_PENDING - $pending);
        $lastKey = self::lastRunKey($workspace->id);
        $since = now()->subDays(self::LOOKBACK_DAYS);
        $last = Cache::get($lastKey);
        if (is_numeric($last) && (int) $last > $since->getTimestamp()) {
            $since = now()->setTimestamp((int) $last);
        }
        Cache::forever($lastKey, now()->getTimestamp());
        if ($room <= 0) {
            return [];
        }

        $signals = AgentQuestionSignals::collect($workspace->id, $since);
        $emptyProfile = $this->emptyProfile($workspace, $settings);
        if ($signals === [] && $emptyProfile === []) {
            return [];
        }
        $drafts = $this->ai->available($workspace->id) ? $this->ask($workspace, $settings, $signals, $emptyProfile, $room) : null;
        $origin = 'ai';
        if ($drafts === null) {
            $drafts = self::byRules($signals, $emptyProfile, $room);
            $origin = 'rules';
        }

        $created = [];
        foreach ($drafts as $draft) {
            if (count($created) >= $room) {
                break;
            }
            $question = $this->store($workspace->id, $draft, $origin);
            if ($question !== null) {
                $created[] = $question;
            }
        }
        if ($created !== []) {
            self::notify($workspace, $created);
        }

        return $created;
    }

    /** ¿Ya le toca revisar? Una vez al día, en horario de oficina del negocio, si hay algo nuevo o la ficha está incompleta. */
    public static function due(Workspace $workspace): bool
    {
        $hour = (int) now()->setTimezone($workspace->timezone ?: 'America/Bogota')->format('G');
        if ($hour < 9 || $hour >= 18) {
            return false;
        }
        $last = Cache::get(self::lastRunKey($workspace->id));
        $every = (int) config('igr-ai.learning.questions_every_hours', 24);

        return ! is_numeric($last) || (int) $last <= now()->subHours($every)->getTimestamp() - 60;
    }

    public static function lastRunKey(string $workspaceId): string
    {
        return 'igr-agent:questions:last:'.$workspaceId;
    }

    /**
     * Las partes importantes de la ficha que están vacías (sin envíos ni cambios si no vende productos) y que no se han preguntado.
     *
     * @return list<string>
     */
    private function emptyProfile(Workspace $workspace, AgentSettings $settings): array
    {
        $filled = $settings->profileTexts();
        // Con el horario de Tu negocio guardado (0.34.0, A11), el agente ya lo sabe: no se pregunta.
        if (BusinessHours::of($workspace) !== null) {
            $filled['hours'] = 'business_hours';
        }
        $asked = AgentQuestion::query()->where('workspace_id', $workspace->id)->where('target', 'like', 'profile:%')->pluck('target')
            ->map(fn ($t) => substr((string) $t, 8))->all();
        $store = DB::table('sites')->where('workspace_id', $workspace->id)->whereIn('status', ['connected', 'degraded'])->tap(SiteCapabilities::onlyShops(...))->exists();

        return array_values(array_filter(self::PROFILE_ASKS, fn (string $key) => ! isset($filled[$key]) && ! in_array($key, $asked, true)
            && ($store || ! in_array($key, self::STORE_ONLY, true))));
    }

    /**
     * Le pide a la IA las preguntas. Null si no pudo (se pregunta con reglas).
     *
     * @param  list<array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string}>  $signals
     * @param  list<string>  $emptyProfile
     * @return list<array<string, mixed>>|null
     */
    private function ask(Workspace $workspace, AgentSettings $settings, array $signals, array $emptyProfile, int $room): ?array
    {
        $limit = (int) config('igr-ai.learning.daily_calls', 60);
        $key = 'igr-agent:learning:'.$workspace->id.':'.now()->format('Ymd');
        Cache::add($key, 0, 90000);
        if ((int) Cache::increment($key) > $limit) {
            return null;
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $this->prompt($workspace, $settings, $signals, $emptyProfile, $room), self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['preguntas'] ?? null)) {
            return null;
        }
        $byId = [];
        foreach ($signals as $s) {
            $byId[$s['id']] = $s;
        }
        $drafts = [];
        foreach ($json['preguntas'] as $p) {
            if (! is_array($p)) {
                continue;
            }
            $used = array_values(array_filter(array_map(fn ($id) => $byId[(string) $id] ?? null, (array) ($p['senales'] ?? []))));
            $field = (string) ($p['campo_ficha'] ?? '');
            $saveAs = (string) ($p['guardar_en'] ?? '');
            $target = match (true) {
                $saveAs === 'ficha' && in_array($field, AgentSettings::PROFILE_KEYS, true) => 'profile:'.$field,
                $saveAs === 'leccion' => 'lesson',
                default => 'faq',
            };
            $drafts[] = [
                'question' => (string) ($p['pregunta'] ?? ''),
                'why' => (string) ($p['por_que'] ?? ''),
                'situation' => (string) ($p['situacion'] ?? ''),
                'proposed' => (string) ($p['respuesta_sugerida'] ?? ''),
                'kind' => match ((string) ($p['tipo'] ?? '')) {
                    'confirmar' => 'confirm',
                    'forma' => 'behavior',
                    'ficha' => 'profile',
                    default => 'unknown',
                },
                'target' => $target,
                'signals' => $used,
                'facts' => array_merge([implode("\n", $settings->profileTexts())], array_map(fn (array $s) => $s['customer'].' '.$s['ai'].' '.$s['team'], $used)),
            ];
        }

        return $drafts;
    }

    /**
     * Sin IA: las preguntas sin respuesta que más se repiten y, si no hay, una parte vacía de la ficha.
     *
     * @param  list<array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string}>  $signals
     * @param  list<string>  $emptyProfile
     * @return list<array<string, mixed>>
     */
    private static function byRules(array $signals, array $emptyProfile, int $room): array
    {
        $drafts = [];
        foreach (array_filter($signals, fn (array $s) => $s['kind'] === 'gap') as $s) {
            $drafts[] = [
                'question' => __('Un cliente preguntó «:q». ¿Qué le respondo?', ['q' => mb_substr($s['customer'], 0, 200)]),
                'why' => $s['times'] > 1 ? __('Me lo han preguntado :n veces y no encontré la respuesta en lo que sé.', ['n' => $s['times']])
                    : __('No encontré la respuesta en lo que sé.'),
                'situation' => $s['customer'], 'proposed' => '', 'kind' => 'unknown', 'target' => 'faq', 'signals' => [$s], 'facts' => [$s['customer']],
            ];
        }
        if (count($drafts) < $room && $emptyProfile !== []) {
            $key = $emptyProfile[0];
            $drafts[] = [
                'question' => self::profileQuestion($key), 'why' => __('Esa parte de mi ficha está vacía y los clientes suelen preguntarlo.'),
                'situation' => '', 'proposed' => '', 'kind' => 'profile', 'target' => 'profile:'.$key, 'signals' => [], 'facts' => [],
            ];
        }

        return array_slice($drafts, 0, $room);
    }

    public static function profileQuestion(string $key): string
    {
        return match ($key) {
            'about' => __('¿Cómo describirías tu negocio en pocas palabras: qué hacen y para quién?'),
            'offer' => __('¿Qué productos o servicios ofreces y cuáles son los principales?'),
            'hours' => __('¿Cuál es tu horario de atención?'),
            'payment_methods' => __('¿Qué medios de pago aceptas?'),
            'contact' => __('¿Dónde están ubicados y cómo pueden contactarlos los clientes?'),
            'shipping' => __('¿Cómo funcionan los envíos: a dónde envían, cuánto tardan y cuánto cuestan?'),
            'returns' => __('¿Cuál es tu política de cambios y devoluciones?'),
            default => __('¿Qué más debería saber de tu negocio?'),
        };
    }

    /**
     * Guarda una pregunta si es válida y nueva.
     *
     * @param  array<string, mixed>  $draft
     */
    private function store(string $workspaceId, array $draft, string $origin): ?AgentQuestion
    {
        $text = self::clean((string) $draft['question']);
        $facts = array_map('strval', (array) $draft['facts']);
        if ($text === '' || mb_strlen($text) > AgentQuestion::MAX_CHARS || PiiScrubber::scrub($text) !== $text
            || ($origin === 'ai' && ! $this->numbers->exact($text, $facts)->ok())) {
            return null;
        }
        /** @var list<array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string}> $signals */
        $signals = (array) $draft['signals'];
        $team = implode("\n", array_filter(array_map(fn (array $s) => $s['team'], $signals)));
        $proposed = self::clean((string) $draft['proposed']);
        // La respuesta sugerida sale de lo que respondió el equipo: sin datos de personas y con sus cifras, o no va.
        if ($proposed !== '' && ($team === '' || PiiScrubber::scrub($proposed) !== $proposed || mb_strlen($proposed) > 1000
            || ! $this->numbers->exact($proposed, [$team])->ok())) {
            $proposed = '';
        }
        $hash = AgentLessons::hash($text);
        $existing = AgentQuestion::query()->where('workspace_id', $workspaceId)->where(fn ($q) => $q->where('question_hash', $hash)
            ->orWhere(fn ($p) => $p->where('status', 'pending')->where('updated_at', '>=', now()->subDays(60))))->get();
        if ($existing->contains(fn (AgentQuestion $q) => $q->question_hash === $hash || AgentLessons::similar($q->question, $text))) {
            return null;
        }
        $situation = self::clean((string) $draft['situation']);
        $context = array_filter([
            'why' => self::clean((string) $draft['why']),
            'situation' => PiiScrubber::scrub($situation) === $situation ? mb_substr($situation, 0, 300) : '',
            'examples' => array_values(array_unique(array_filter(array_map(fn (array $s) => mb_substr($s['customer'], 0, 300), array_slice($signals, 0, 3))))),
            'team' => mb_substr($team, 0, 600),
        ], fn ($v) => $v !== '' && $v !== []);
        $target = (string) $draft['target'];
        try {
            return AgentQuestion::query()->create([
                'workspace_id' => $workspaceId, 'question' => $text, 'context' => $context !== [] ? $context : null,
                'kind' => in_array($draft['kind'], AgentQuestion::KINDS, true) ? $draft['kind'] : 'unknown',
                'target' => $target, 'proposed_answer' => $proposed !== '' ? $proposed : null, 'status' => 'pending',
                'refs' => [
                    'gaps' => array_values(array_filter(array_map(fn (array $s) => $s['gap'], $signals))),
                    'turns' => array_values(array_filter(array_map(fn (array $s) => $s['turn'], $signals))),
                ],
                'asks' => max(1, array_sum(array_map(fn (array $s) => $s['times'], $signals))),
                'origin' => $origin, 'question_hash' => $hash,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Avisa a quien administra la bandeja (según sus avisos de chats).
     *
     * @param  list<AgentQuestion>  $created
     */
    private static function notify(Workspace $workspace, array $created): void
    {
        $admins = DB::table('workspace_user')->where('workspace_id', $workspace->id)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->values()->all();
        if ($admins === []) {
            return;
        }
        $count = AgentQuestion::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->count();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.questions', group: 'conversations',
            title: trans_choice('{1} Tu agente con IA tiene una pregunta para ti|[2,*] Tu agente con IA tiene :count preguntas para ti', $count, ['count' => $count]),
            body: $created[0]->question, path: 'bandeja/agente?seccion=revisar&parte=preguntas',
            dedupe: 'agent-questions:'.$workspace->id.':'.now()->format('YmdH'), userIds: array_values($admins),
        ));
    }

    /**
     * Lo que ve la IA: el negocio, lo que ya sabe (para no preguntarlo), lo que ya preguntó y lo que pasó en los chats.
     *
     * @param  list<array{id: string, kind: string, customer: string, ai: string, team: string, times: int, gap: ?string, turn: ?string}>  $signals
     * @param  list<string>  $emptyProfile
     */
    private function prompt(Workspace $workspace, AgentSettings $settings, array $signals, array $emptyProfile, int $room): string
    {
        $profile = [];
        foreach ($settings->profileTexts() as $key => $text) {
            $profile[] = $key.': '.mb_substr(PiiScrubber::scrub($text), 0, 600);
        }
        $faqs = KnowledgeSource::query()->where('workspace_id', $workspace->id)->where('kind', 'faq')->orderByDesc('id')->limit(60)->get()
            ->map(fn (KnowledgeSource $s) => '- '.mb_substr((string) ($s->question ?? $s->title), 0, 160))->all();
        $lessons = AgentLesson::query()->where('workspace_id', $workspace->id)->where('status', 'active')->orderByDesc('updated_at')->limit(30)->get()
            ->map(fn (AgentLesson $l) => '- '.$l->lesson)->all();
        $asked = AgentQuestion::query()->where('workspace_id', $workspace->id)->orderByDesc('id')->limit(40)->get()
            ->map(fn (AgentQuestion $q) => '- '.$q->question.' ('.$q->status.')')->all();
        $lines = [];
        foreach ($signals as $s) {
            $line = '['.$s['id'].'] '.match ($s['kind']) {
                'gap' => 'Pregunta que no supo responder ('.$s['times'].' veces): '.$s['customer'],
                'handoff' => 'Pasó el chat a una persona. Cliente: '.$s['customer'].($s['ai'] !== '' ? ' | Asistente: '.$s['ai'] : ''),
                'wrong' => 'Marcada como error. Cliente: '.$s['customer'].' | Asistente: '.$s['ai'],
                default => 'Respondió. Cliente: '.$s['customer'].' | Asistente: '.$s['ai'],
            };
            if ($s['team'] !== '') {
                $line .= ' | Respondió el equipo: '.$s['team'];
            }
            $lines[] = $line;
        }

        return 'Negocio: '.PiiScrubber::scrub($workspace->name).($workspace->vertical ? ' ('.$workspace->vertical.')' : '')
            ."\nPuedes hacer como mucho {$room} preguntas."
            ."\n\nFicha del negocio (lo que ya sabe):\n".($profile !== [] ? implode("\n", $profile) : '(vacía)')
            ."\n\nPartes de la ficha vacías: ".($emptyProfile !== [] ? implode(', ', $emptyProfile) : '(ninguna)')
            ."\n\nPreguntas frecuentes que ya tiene:\n".($faqs !== [] ? implode("\n", $faqs) : '(ninguna)')
            ."\n\nReglas que ya sigue:\n".($lessons !== [] ? implode("\n", $lessons) : '(ninguna)')
            ."\n\nLo que ya le preguntó al dueño (no lo repitas):\n".($asked !== [] ? implode("\n", $asked) : '(nada)')
            ."\n\nLo que pasó en sus conversaciones recientes:\n".($lines !== [] ? implode("\n", $lines) : '(nada nuevo)');
    }

    public static function system(): string
    {
        return 'Eres el asistente con IA que atiende por chat a los clientes de un negocio de Latinoamérica. Quieres mejorar y por eso le haces '
            .'preguntas a tu jefe, el dueño del negocio, sobre lo que no sabes o te genera dudas, como un empleado nuevo y juicioso. '
            .'Revisa lo que pasó en tus conversaciones y lo que ya sabes, y escribe las preguntas que más te ayudarían a atender mejor, '
            .'de la más útil a la menos útil: lo que los clientes preguntan y no sabes (sobre todo si se repite), lo que respondiste sin estar seguro, '
            .'por qué tuviste que pasar un chat, qué debiste decir donde te equivocaste y las partes vacías de tu ficha. '
            .'Agrupa en una sola pregunta lo que es lo mismo dicho de otra forma. No preguntes lo que ya está en tu ficha, tus preguntas frecuentes, '
            .'tus reglas o lo que ya preguntaste. No preguntes cosas de un solo cliente (su pedido, su cita, sus datos). Si no hay nada útil que preguntar, '
            .'devuelve la lista vacía. '
            .'pregunta: corta, clara y en primera persona, como se la harías a tu jefe por chat («Varios clientes preguntan si hacen envíos a Ecuador. ¿Los hacen?»), '
            .'de hasta 250 caracteres, sin nombres, correos, teléfonos ni datos de clientes. '
            .'por_que: una frase con lo que viste («Me lo preguntaron 4 veces esta semana»). '
            .'tipo: «desconocido» si no lo sabes, «confirmar» si quieres confirmar algo que dijiste o que respondió el equipo, «forma» si es cómo actuar, '
            .'«ficha» si falta en tu ficha. '
            .'guardar_en: «faq» si la respuesta es un dato que responde una pregunta de clientes, «leccion» si es una regla de cómo actuar, '
            .'«ficha» si va en una parte de la ficha (y campo_ficha con su clave: about, offer, shipping, hours, contact, payment_methods, returns, faq u other; '
            .'si no, vacío). '
            .'situacion: la pregunta del cliente tal como la guardarías en tus preguntas frecuentes («¿Hacen envíos a Ecuador?»), o la situación de la regla; '
            .'puede ir vacía. '
            .'respuesta_sugerida: solo si una persona del equipo ya respondió algo sobre esto, la respuesta que propones con lo que dijo, tal cual sus cifras; '
            .'si no, vacía. Nunca inventes precios, plazos ni condiciones. '
            .'senales: los códigos ([s1], [s2]…) de lo que viste que lleva a la pregunta, sin corchetes.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'preguntas' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'pregunta' => ['type' => 'string'],
                            'por_que' => ['type' => 'string'],
                            'tipo' => ['type' => 'string', 'enum' => ['desconocido', 'confirmar', 'forma', 'ficha']],
                            'guardar_en' => ['type' => 'string', 'enum' => ['faq', 'leccion', 'ficha']],
                            'campo_ficha' => ['type' => 'string'],
                            'situacion' => ['type' => 'string'],
                            'respuesta_sugerida' => ['type' => 'string'],
                            'senales' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['pregunta', 'por_que', 'tipo', 'guardar_en', 'campo_ficha', 'situacion', 'respuesta_sugerida', 'senales'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['preguntas'],
            'additionalProperties' => false,
        ];
    }
}
