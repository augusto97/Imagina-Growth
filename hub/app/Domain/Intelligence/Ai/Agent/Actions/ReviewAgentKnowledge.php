<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El agente ordena lo que sabe (0.14.0, función `agent_knowledge_review`; inteligencia.md §6.11). Revisa todo junto (la
 * ficha, las preguntas frecuentes, los textos, las reglas, las instrucciones y los trozos de documentos que tocan los
 * mismos temas: KnowledgeInventory) y propone arreglar lo que:
 *
 * - **choca** (`conflict`): dos partes dicen cosas distintas de lo mismo. No decide cuál vale: le pregunta al dueño y le da
 *   una opción por cada versión, cada una con los cambios que dejan todo igual a esa versión;
 * - **se repite** (`duplicate`): queda una sola, la más completa;
 * - **está en otro lugar** (`move`): un dato guardado como regla, una forma de actuar guardada como pregunta frecuente;
 * - **no se entiende** (`clarify`): una regla o una respuesta que se puede leer de dos formas.
 *
 * Nada cambia hasta que el dueño elige (ApplyAgentProposal). Los textos nuevos solo llevan cifras que ya estaban en lo
 * que tocan (NumberValidator); una propuesta inválida se descarta. Lo mismo sobre lo mismo no se propone dos veces
 * (`fingerprint`), tampoco lo que el dueño descartó. Sin IA, con reglas: las preguntas frecuentes iguales (repetidas o con
 * respuestas distintas) y las reglas parecidas con cifras distintas.
 */
final class ReviewAgentKnowledge
{
    public const FEATURE = 'agent_knowledge_review';

    public const MAX_NEW = 8;

    private const MAX_OPTIONS = 3;

    private const MAX_CHANGES = 8;

    private const KINDS = ['choque' => 'conflict', 'repetido' => 'duplicate', 'mover' => 'move', 'aclarar' => 'clarify'];

    private const IMPACTS = ['alto' => 'high', 'medio' => 'medium', 'bajo' => 'low'];

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @return list<AgentProposal> las propuestas nuevas
     */
    public function handle(Workspace $workspace, bool $notify = true): array
    {
        Cache::forever(self::lastRunKey($workspace->id), now()->getTimestamp());
        Cache::forever(self::fingerprintKey($workspace->id), KnowledgeInventory::fingerprint($workspace));
        self::markStale($workspace);
        $items = KnowledgeInventory::items($workspace);
        if (count(array_filter($items, fn (array $i) => $i['type'] !== 'doc')) < 2) {
            return [];
        }
        $pending = AgentProposal::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->count();
        $room = min(self::MAX_NEW, AgentProposal::MAX_PENDING - $pending);
        if ($room <= 0) {
            return [];
        }
        $drafts = $this->ai->available($workspace->id) ? $this->ask($workspace, $items, $room) : null;
        $origin = 'ai';
        if ($drafts === null) {
            $drafts = self::byRules($items);
            $origin = 'rules';
        }
        $byRef = [];
        foreach ($items as $item) {
            $byRef[$item['ref']] = $item;
        }
        $created = [];
        foreach ($drafts as $draft) {
            if (count($created) >= $room) {
                break;
            }
            $proposal = $this->store($workspace, $draft, $byRef, $origin);
            if ($proposal !== null) {
                $created[] = $proposal;
            }
        }
        if ($created !== [] && $notify) {
            self::notify($workspace, $created);
        }

        return $created;
    }

    /**
     * ¿Le toca ordenar solo? En horario de oficina del negocio, como mucho una vez al día y solo si algo de lo que sabe
     * cambió desde la última vez (si nada cambió, la revisión diría lo mismo).
     */
    public static function due(Workspace $workspace): bool
    {
        $hour = (int) now()->setTimezone($workspace->timezone ?: 'America/Bogota')->format('G');
        if ($hour < 9 || $hour >= 18) {
            return false;
        }
        $last = Cache::get(self::lastRunKey($workspace->id));
        $every = (int) config('igr-ai.learning.organize_every_hours', 24);
        if (is_numeric($last) && (int) $last > now()->subHours($every)->getTimestamp() + 60) {
            return false;
        }

        return Cache::get(self::fingerprintKey($workspace->id)) !== KnowledgeInventory::fingerprint($workspace);
    }

    public static function lastRunKey(string $workspaceId): string
    {
        return 'igr-agent:organize:last:'.$workspaceId;
    }

    /** La huella de lo que sabía en la última revisión (para no revisar lo mismo dos veces). */
    public static function fingerprintKey(string $workspaceId): string
    {
        return 'igr-agent:organize:fingerprint:'.$workspaceId;
    }

    /** Mientras se revisa a pedido del dueño (la pantalla muestra «Revisando…» y se actualiza sola). */
    public static function runningKey(string $workspaceId): string
    {
        return 'igr-agent:organize:running:'.$workspaceId;
    }

    /** Las propuestas pendientes sobre algo que cambió desde que se hicieron ya no aplican. Devuelve cuántas cambió. */
    public static function markStale(Workspace $workspace): int
    {
        $n = 0;
        $pending = AgentProposal::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->get();
        foreach ($pending as $proposal) {
            if (! self::stillValid($workspace, $proposal)) {
                $proposal->forceFill(['status' => 'stale'])->save();
                $n++;
            }
        }

        return $n;
    }

    public static function stillValid(Workspace $workspace, AgentProposal $proposal): bool
    {
        $now = KnowledgeInventory::versions($workspace, array_keys((array) $proposal->versions));
        foreach ((array) $proposal->versions as $ref => $version) {
            if (($now[$ref] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }

    /**
     * Le pide a la IA las propuestas. Null si no pudo (se ordena con reglas).
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     * @return list<array<string, mixed>>|null
     */
    private function ask(Workspace $workspace, array $items, int $room): ?array
    {
        $limit = (int) config('igr-ai.learning.daily_calls', 60);
        $key = 'igr-agent:learning:'.$workspace->id.':'.now()->format('Ymd');
        Cache::add($key, 0, 90000);
        if ((int) Cache::increment($key) > $limit) {
            return null;
        }
        $aliases = [];
        foreach ($items as $i => $item) {
            $aliases['r'.($i + 1)] = $item['ref'];
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), self::prompt($workspace, $items, $room), self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['propuestas'] ?? null)) {
            return null;
        }
        $alias = fn ($a): ?string => $aliases[strtolower(trim((string) $a, " []\t"))] ?? null;
        $drafts = [];
        foreach ($json['propuestas'] as $p) {
            if (! is_array($p) || ! isset(self::KINDS[(string) ($p['tipo'] ?? '')])) {
                continue;
            }
            $refs = array_values(array_unique(array_filter(array_map($alias, (array) ($p['items'] ?? [])))));
            $options = [];
            foreach ((array) ($p['opciones'] ?? []) as $o) {
                if (! is_array($o)) {
                    continue;
                }
                $changes = [];
                foreach ((array) ($o['cambios'] ?? []) as $c) {
                    if (! is_array($c)) {
                        continue;
                    }
                    $op = match ((string) ($c['accion'] ?? '')) {
                        'editar' => 'edit', 'borrar' => 'delete', 'crear' => 'create', default => null,
                    };
                    if ($op === null) {
                        continue;
                    }
                    $target = match ((string) ($c['destino'] ?? '')) {
                        'faq' => 'faq', 'regla' => 'rule', 'ficha' => 'profile', default => null,
                    };
                    $changes[] = array_filter([
                        'op' => $op, 'ref' => $op === 'create' ? null : $alias($c['item'] ?? ''), 'target' => $op === 'create' ? $target : null,
                        'key' => $op === 'create' && $target === 'profile' ? (string) ($c['campo_ficha'] ?? '') : null,
                        'question' => trim((string) ($c['pregunta'] ?? '')) ?: null, 'text' => trim((string) ($c['texto'] ?? '')) ?: null,
                    ], fn ($v) => $v !== null && $v !== '');
                }
                $options[] = ['label' => (string) ($o['etiqueta'] ?? ''), 'note' => (string) ($o['nota'] ?? ''), 'changes' => $changes];
            }
            $drafts[] = [
                'kind' => self::KINDS[(string) $p['tipo']], 'impact' => self::IMPACTS[(string) ($p['impacto'] ?? '')] ?? 'medium',
                'title' => (string) ($p['titulo'] ?? ''), 'summary' => (string) ($p['por_que'] ?? ''), 'question' => (string) ($p['pregunta'] ?? ''),
                'refs' => $refs, 'options' => $options,
            ];
        }

        return $drafts;
    }

    /**
     * Sin IA: preguntas frecuentes con la misma pregunta (iguales: queda una; distintas: el dueño elige) y reglas parecidas
     * con cifras distintas.
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     * @return list<array<string, mixed>>
     */
    private static function byRules(array $items): array
    {
        $drafts = [];
        $groups = [];
        foreach (array_filter($items, fn (array $i) => $i['type'] === 'faq') as $faq) {
            $terms = KnowledgeText::terms((string) $faq['question']);
            sort($terms);
            if ($terms !== []) {
                $groups[implode(' ', $terms)][] = $faq;
            }
        }
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $group = array_slice($group, 0, self::MAX_OPTIONS);
            $answers = array_unique(array_map(fn (array $f) => KnowledgeText::normalize($f['text']), $group));
            $question = (string) $group[0]['question'];
            if (count($answers) === 1) {
                $drafts[] = [
                    'kind' => 'duplicate', 'impact' => 'medium', 'question' => '', 'refs' => array_column($group, 'ref'),
                    'title' => __('Tengo la misma pregunta frecuente :n veces: «:q»', ['n' => count($group), 'q' => mb_substr($question, 0, 80)]),
                    'summary' => __('Dicen lo mismo. Con una sola me confundo menos y busco más rápido.'),
                    'options' => [['label' => __('Dejar una sola'), 'note' => '', 'changes' => array_map(fn (array $f) => ['op' => 'delete', 'ref' => $f['ref']], array_slice($group, 1))]],
                ];

                continue;
            }
            $drafts[] = [
                'kind' => 'conflict', 'impact' => 'high', 'refs' => array_column($group, 'ref'),
                'title' => __('Tengo respuestas distintas para «:q»', ['q' => mb_substr($question, 0, 80)]),
                'summary' => __('Según cuál encuentre, le digo una cosa u otra al cliente.'),
                'question' => __('¿Cuál es la respuesta correcta?'),
                'options' => array_map(fn (array $keep) => [
                    'label' => __('Quedarme con: «:a»', ['a' => mb_strimwidth($keep['text'], 0, 90, '…')]), 'note' => '',
                    'changes' => array_values(array_map(fn (array $f) => ['op' => 'delete', 'ref' => $f['ref']], array_filter($group, fn (array $f) => $f['ref'] !== $keep['ref']))),
                ], $group),
            ];
        }
        $rules = array_values(array_filter($items, fn (array $i) => $i['type'] === 'rule'));
        $used = [];
        foreach ($rules as $a => $x) {
            foreach (array_slice($rules, $a + 1) as $y) {
                if (isset($used[$x['ref']]) || isset($used[$y['ref']]) || ! AgentLessons::similar($x['text'], $y['text']) || self::digits($x['text']) === self::digits($y['text'])) {
                    continue;
                }
                $used[$x['ref']] = $used[$y['ref']] = true;
                $drafts[] = [
                    'kind' => 'conflict', 'impact' => 'high', 'refs' => [$x['ref'], $y['ref']],
                    'title' => __('Tengo dos reglas parecidas con cifras distintas'),
                    'summary' => __('Hablan de lo mismo pero no dicen lo mismo: no sé cuál seguir.'),
                    'question' => __('¿Cuál regla vale?'),
                    'options' => [
                        ['label' => __('Quedarme con: «:a»', ['a' => mb_strimwidth($x['text'], 0, 90, '…')]), 'note' => '', 'changes' => [['op' => 'delete', 'ref' => $y['ref']]]],
                        ['label' => __('Quedarme con: «:a»', ['a' => mb_strimwidth($y['text'], 0, 90, '…')]), 'note' => '', 'changes' => [['op' => 'delete', 'ref' => $x['ref']]]],
                    ],
                ];
            }
        }

        return $drafts;
    }

    /** Las cifras de un texto, ordenadas (para saber si dos textos parecidos dicen números distintos). */
    public static function digits(string $text): string
    {
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $m);
        $n = array_map(fn ($v) => str_replace(['.', ','], '', (string) $v), $m[0]);
        sort($n);

        return implode(' ', $n);
    }

    /**
     * Guarda una propuesta si es válida y nueva: lo que toca existe, los cambios son posibles, las cifras de los textos
     * nuevos ya estaban en lo que toca y no se había propuesto lo mismo sobre lo mismo.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $byRef
     */
    private function store(Workspace $workspace, array $draft, array $byRef, string $origin): ?AgentProposal
    {
        $kind = (string) $draft['kind'];
        $refs = array_values(array_filter(array_map('strval', (array) $draft['refs']), fn (string $r) => isset($byRef[$r])));
        if ($refs === [] || (in_array($kind, ['conflict', 'duplicate'], true) && count($refs) < 2)) {
            return null;
        }
        $facts = array_map(fn (string $r) => trim(($byRef[$r]['question'] ?? '').' '.$byRef[$r]['text']), $refs);
        $ok = fn (string $text): bool => $text === '' || $origin === 'rules' || $this->numbers->validate($text, $facts)->ok();
        $title = self::clean((string) $draft['title'], 160);
        $summary = self::clean((string) $draft['summary'], 400);
        $question = $kind === 'conflict' ? self::clean((string) $draft['question'], 240) : '';
        if ($title === '' || ! $ok($title) || ! $ok($summary) || ! $ok($question)) {
            return null;
        }
        $options = [];
        foreach (array_slice((array) $draft['options'], 0, self::MAX_OPTIONS) as $o) {
            $label = self::clean((string) ($o['label'] ?? ''), 160);
            $note = self::clean((string) ($o['note'] ?? ''), 300);
            if ($label === '' || ! $ok($label) || ! $ok($note)) {
                continue;
            }
            $changes = [];
            foreach (array_slice((array) ($o['changes'] ?? []), 0, self::MAX_CHANGES) as $c) {
                $change = self::validChange((array) $c, $refs, $byRef);
                if ($change !== null && $ok(trim(($change['question'] ?? '').' '.($change['text'] ?? '')))) {
                    $changes[] = $change;
                }
            }
            if ($changes === [] && $note === '') {
                continue;
            }
            $options[] = array_filter(['label' => $label, 'note' => $note, 'changes' => $changes], fn ($v) => $v !== '');
        }
        $needs = $kind === 'conflict' ? 2 : 1;
        if (count($options) < $needs || ($kind === 'duplicate' && ! self::anyDelete($options))) {
            return null;
        }
        $versions = [];
        foreach ($refs as $r) {
            $versions[$r] = $byRef[$r]['version'];
        }
        $fingerprint = AgentProposal::fingerprintOf($kind, $versions);
        if (AgentProposal::query()->where('workspace_id', $workspace->id)->where('fingerprint', $fingerprint)->exists()) {
            return null;
        }
        try {
            return AgentProposal::query()->create([
                'workspace_id' => $workspace->id, 'kind' => $kind, 'impact' => in_array($draft['impact'], AgentProposal::IMPACTS, true) ? $draft['impact'] : 'medium',
                'title' => $title, 'summary' => $summary !== '' ? $summary : null, 'question' => $question !== '' ? $question : null,
                'options' => $options, 'refs' => $refs, 'versions' => $versions, 'status' => 'pending', 'origin' => $origin, 'fingerprint' => $fingerprint,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Un cambio posible o null: editar o borrar algo de la propuesta que se puede cambiar, o crear una pregunta frecuente,
     * una regla o una parte de la ficha, dentro de los topes.
     *
     * @param  array<string, mixed>  $c
     * @param  list<string>  $refs
     * @param  array<string, array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $byRef
     * @return array<string, string>|null
     */
    private static function validChange(array $c, array $refs, array $byRef): ?array
    {
        $op = (string) ($c['op'] ?? '');
        $text = trim((string) ($c['text'] ?? ''));
        $question = trim((string) ($c['question'] ?? ''));
        if ($op === 'create') {
            $target = (string) ($c['target'] ?? '');

            return match (true) {
                $target === 'faq' && $question !== '' && $text !== '' && mb_strlen($question) <= 500 && mb_strlen($text) <= 5000 => ['op' => 'create', 'target' => 'faq', 'question' => $question, 'text' => $text],
                $target === 'rule' && $text !== '' && mb_strlen($text) <= AgentLesson::MAX_CHARS => ['op' => 'create', 'target' => 'rule', 'text' => $text],
                $target === 'profile' && $text !== '' && in_array((string) ($c['key'] ?? ''), AgentSettings::PROFILE_KEYS, true)
                    && KnowledgeText::wordCount($text) <= KnowledgeLimits::profileWords() => ['op' => 'create', 'target' => 'profile', 'key' => (string) $c['key'], 'text' => $text],
                default => null,
            };
        }
        $ref = (string) ($c['ref'] ?? '');
        $item = $byRef[$ref] ?? null;
        if ($item === null || ! in_array($ref, $refs, true) || ! $item['editable']) {
            return null;
        }
        if ($op === 'delete') {
            return ['op' => 'delete', 'ref' => $ref];
        }
        if ($op !== 'edit' || $text === '') {
            return null;
        }
        $fits = match ($item['type']) {
            'rule' => mb_strlen($text) <= AgentLesson::MAX_CHARS,
            'faq' => mb_strlen($text) <= 5000 && mb_strlen($question) <= 500,
            'profile' => KnowledgeText::wordCount($text) <= KnowledgeLimits::profileWords(),
            'instructions' => mb_strlen($text) <= AgentSettings::SECTION_MAX,
            'text' => mb_strlen($text) <= KnowledgeInventory::EDITABLE_TEXT_CHARS * 2,
            default => false,
        };
        // Editar para dejar lo mismo no es un cambio.
        $same = KnowledgeText::normalize($text) === KnowledgeText::normalize($item['text'])
            && ($question === '' || KnowledgeText::normalize($question) === KnowledgeText::normalize((string) $item['question']));
        if (! $fits || $same) {
            return null;
        }

        return array_filter(['op' => 'edit', 'ref' => $ref, 'question' => $item['type'] === 'faq' && $question !== '' ? $question : null, 'text' => $text], fn ($v) => $v !== null);
    }

    /** @param list<array{label: string, note?: string, changes?: list<array<string, string>>}> $options */
    private static function anyDelete(array $options): bool
    {
        foreach ($options as $o) {
            foreach ($o['changes'] ?? [] as $c) {
                if ($c['op'] === 'delete') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function clean(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $max);
    }

    /**
     * Avisa a quien administra la bandeja (según sus avisos de chats).
     *
     * @param  list<AgentProposal>  $created
     */
    private static function notify(Workspace $workspace, array $created): void
    {
        $admins = DB::table('workspace_user')->where('workspace_id', $workspace->id)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->values()->all();
        if ($admins === []) {
            return;
        }
        $count = AgentProposal::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->count();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.knowledge', group: 'conversations',
            title: trans_choice('{1} Tu agente con IA ordenó lo que sabe: 1 cambio para revisar|[2,*] Tu agente con IA ordenó lo que sabe: :count cambios para revisar', $count, ['count' => $count]),
            body: $created[0]->title, path: 'bandeja/agente?seccion=revisar&parte=orden',
            dedupe: 'agent-knowledge:'.$workspace->id.':'.now()->format('YmdH'), userIds: array_values($admins),
        ));
    }

    /**
     * Lo que ve la IA: todo lo que sabe con un código por parte, las partes vacías de la ficha y lo que ya propuso.
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     */
    private static function prompt(Workspace $workspace, array $items, int $room): string
    {
        $lines = [];
        foreach ($items as $i => $item) {
            $code = '[r'.($i + 1).']';
            $can = $item['editable'] ? '' : ' (no se puede cambiar desde aquí)';
            $lines[] = match ($item['type']) {
                'profile' => $code.' Ficha · '.$item['label']."\n".$item['text'],
                'faq' => $code.' Pregunta frecuente: '.$item['question']."\nRespuesta: ".$item['text'],
                'text' => $code.' Texto de la biblioteca «'.$item['label'].'»'.$can."\n".$item['text'],
                'rule' => $code.' Regla: '.$item['text'],
                'instructions' => $code.' '.$item['label']."\n".$item['text'],
                'procedure' => $code.' '.$item['label'].$can."\nCuándo aplica: ".$item['question']."\n".$item['text'],
                default => $code.' Trozo del documento o página «'.$item['label'].'»'.$can."\n".$item['text'],
            };
        }
        $filled = array_map(fn (array $i) => substr($i['ref'], 8), array_filter($items, fn (array $i) => $i['type'] === 'profile'));
        $empty = array_values(array_diff(AgentSettings::PROFILE_KEYS, $filled));
        $seen = AgentProposal::query()->where('workspace_id', $workspace->id)->whereIn('status', ['pending', 'dismissed'])->orderByDesc('id')->limit(30)->get()
            ->map(fn (AgentProposal $p) => '- '.$p->title.' ('.($p->status === 'pending' ? 'esperando al dueño' : 'el dueño la descartó').')')->all();

        return 'Negocio: '.$workspace->name.($workspace->vertical ? ' ('.$workspace->vertical.')' : '')
            ."\nPuedes hacer como mucho {$room} propuestas."
            ."\n\nTodo lo que sabes:\n\n".implode("\n\n", $lines)
            ."\n\nPartes vacías de la ficha (puedes crear en ellas): ".($empty !== [] ? implode(', ', $empty) : '(ninguna)')
            ."\n\nLo que ya propusiste (no lo repitas):\n".($seen !== [] ? implode("\n", $seen) : '(nada)');
    }

    public static function system(): string
    {
        return 'Eres el asistente con IA que atiende por chat a los clientes de un negocio de Latinoamérica. Antes de seguir atendiendo, '
            .'ordenas lo que sabes, como un empleado juicioso que revisa sus apuntes: todo lo que tu jefe te enseñó está abajo, con un código por parte. '
            .'Revisa todo junto y propón cambios solo cuando valgan la pena, de lo más importante a lo menos importante: '
            .'1) choque: dos o más partes dicen cosas distintas de lo mismo (un precio, un plazo, un horario, una condición, si se hace o no). '
            .'No decidas cuál es la correcta: en pregunta escribe lo que el dueño tiene que decidir y da una opción por cada versión (como mucho 3), '
            .'cada una con los cambios que dejan todas las partes de acuerdo con esa versión. '
            .'2) repetido: lo mismo en dos o más partes. Propón una opción que deje una sola (la más completa; si a otra le falta algo, súmaselo sin inventar) '
            .'y borre las demás. Una pregunta frecuente que solo repite lo que ya dice la ficha también es repetida. '
            .'3) mover: algo está en el lugar equivocado. Un dato del negocio (precio, horario, cobertura, condición) guardado como regla va como pregunta '
            .'frecuente o en la ficha; una forma de actuar guardada como pregunta frecuente va como regla; información general que todos los clientes necesitan '
            .'va en la ficha. Créalo en su lugar y borra el de antes. '
            .'4) aclarar: una regla o una respuesta que se puede entender de dos formas o que es tan general que confunde. Propón el texto claro. '
            .'No propongas cambios de estilo ni de redacción si el sentido ya es claro, ni cosas que solo cambian el orden. No toques lo que está bien. '
            .'Nunca inventes datos: los textos nuevos solo llevan lo que ya está escrito en las partes que tocas, con las mismas cifras. '
            .'Los documentos, las páginas y los procedimientos no se pueden cambiar desde aquí: si el problema está en uno, cambia lo demás o deja una nota con qué actualizar. '
            .'Si no hay nada que arreglar, devuelve la lista vacía. '
            .'titulo: una línea para el dueño, en primera persona («Tengo dos precios distintos para el envío a Medellín»), hasta 140 caracteres. '
            .'por_que: una o dos frases con lo que pasa si no se arregla. '
            .'pregunta: solo en choque, lo que el dueño decide («¿Cuánto vale el envío a Medellín?»); vacía en los demás. '
            .'impacto: alto si cambia lo que le dice a los clientes (precios, plazos, condiciones), medio si lo confunde o lo hace lento, bajo si es orden. '
            .'items: los códigos de las partes que tocas (r1, r2…). '
            .'opciones: en choque, una por versión con su etiqueta en pocas palabras («Vale $12.000»); en los demás, una sola con lo que hace («Dejar una sola», '
            .'«Pasarla a preguntas frecuentes», «Usar el texto claro»). '
            .'cambios: accion «editar» (item y el texto nuevo completo de esa parte; en una pregunta frecuente, texto es la respuesta y pregunta la pregunta nueva '
            .'o vacía para dejarla), «borrar» (item) o «crear» (destino faq con pregunta y texto, regla con texto de hasta 280 caracteres, o ficha con campo_ficha '
            .'y texto, que se agrega a esa parte). Deja vacío lo que no aplica. '
            .'nota: qué actualizar fuera de aquí (un documento, una página o un procedimiento), o vacía.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'properties' => [
                'propuestas' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'tipo' => ['type' => 'string', 'enum' => array_keys(self::KINDS)],
                            'impacto' => ['type' => 'string', 'enum' => array_keys(self::IMPACTS)],
                            'titulo' => $string,
                            'por_que' => $string,
                            'pregunta' => $string,
                            'items' => ['type' => 'array', 'items' => $string],
                            'opciones' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'etiqueta' => $string,
                                        'nota' => $string,
                                        'cambios' => [
                                            'type' => 'array',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'accion' => ['type' => 'string', 'enum' => ['editar', 'borrar', 'crear']],
                                                    'item' => $string,
                                                    'destino' => ['type' => 'string', 'enum' => ['faq', 'regla', 'ficha', '']],
                                                    'campo_ficha' => ['type' => 'string', 'enum' => [...AgentSettings::PROFILE_KEYS, '']],
                                                    'pregunta' => $string,
                                                    'texto' => $string,
                                                ],
                                                'required' => ['accion', 'item', 'destino', 'campo_ficha', 'pregunta', 'texto'],
                                                'additionalProperties' => false,
                                            ],
                                        ],
                                    ],
                                    'required' => ['etiqueta', 'nota', 'cambios'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['tipo', 'impacto', 'titulo', 'por_que', 'pregunta', 'items', 'opciones'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['propuestas'],
            'additionalProperties' => false,
        ];
    }
}
