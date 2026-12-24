<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Http\ChatLeadController;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Validation\ValidationException;

/**
 * «Y además» de una respuesta rápida (0.88.0, docs/diseno/equipo-en-orden.md §2.3): lo que se hace con el chat después de enviarla. Aquí se
 * revisa lo que se guarda, se dice en palabras («etiqueta Demorado», «pasa a Logística») y se reconoce lo que ya no se puede («Laura ya no
 * está en el equipo»). Los corre `Actions\RunQuickReplySteps`.
 *
 * Uno de cada tipo, en el orden de `TYPES`: `labels` (`add`, `remove`), `stage` (`pipeline`, `stage`: una abierta de un embudo), `assign`
 * (`user` o `team`), `snooze` (`preset` de `LaterTimes`) o `close` (`outcome`: cómo termina el chat, de `Outcomes\CloseOutcomes`; sin él, se
 * cierra sin decirlo). Se guardan con los ids públicos y el nombre que tenían la etapa, el embudo, el equipo y el resultado, para poder
 * decir cuál falta cuando ya no existan.
 *
 * Es de un espacio de trabajo y de un momento: lee los nombres una vez, así ni la lista de respuestas ni cincuenta chats a la vez consultan
 * por cada uno. Se crea donde se usa (`new QuickReplySteps($workspace)`) y no se guarda: un nombre de hace un rato ya no sirve.
 */
final class QuickReplySteps
{
    /** El orden en que corren: primero lo que se anota, después quién lo tiene y al final lo que lo saca de la lista. */
    public const TYPES = ['labels', 'stage', 'assign', 'snooze', 'close'];

    /** Estos también sirven en un chat cerrado, y no se lo quitan a nadie. */
    public const NOTES = ['labels', 'stage'];

    private const MAX_LABELS = 5;

    /** @var array<string, string>|null quienes atienden la bandeja, por su id público */
    private ?array $agents = null;

    /** @var array<string, string>|null los equipos */
    private ?array $teams = null;

    /** @var array<string, LeadPipeline>|null los embudos */
    private ?array $funnels = null;

    public function __construct(public readonly Workspace $workspace) {}

    /**
     * Lo que manda el panel, revisado, en orden y listo para guardar; null si no queda ninguno.
     *
     * @return list<array<string, mixed>>|null
     *
     * @throws ValidationException con lo que hay que cambiar
     */
    public function clean(mixed $steps): ?array
    {
        $by = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            $type = is_array($step) ? ($step['type'] ?? null) : null;
            if (! in_array($type, self::TYPES, true) || isset($by[$type])) {
                throw self::invalid(__('Hay algo en «Y además» que no reconocemos. Quítalo y vuelve a ponerlo.'));
            }
            $clean = match ($type) {
                'labels' => self::labels($step),
                'stage' => $this->stage($step),
                'assign' => $this->assignee($step),
                'snooze' => in_array($step['preset'] ?? null, LaterTimes::PRESETS, true) ? ['preset' => $step['preset']] : throw self::invalid(__('Elige hasta cuándo se pospone el chat.')),
                default => $this->ending($step),
            };
            if ($clean !== null) {
                $by[$type] = ['type' => $type] + $clean;
            }
        }
        if (isset($by['snooze'], $by['close'])) {
            throw self::invalid(__('Elige una de las dos: posponer el chat o cerrarlo.'));
        }

        return $by === [] ? null : array_values(array_filter(array_map(fn (string $type): ?array => $by[$type] ?? null, self::TYPES)));
    }

    /**
     * Como los edita el panel: sin los nombres que se guardan para cuando algo falte.
     *
     * @param  list<array<string, mixed>>|null  $steps
     * @return list<array<string, mixed>>
     */
    public static function present(?array $steps): array
    {
        return array_map(fn (array $step): array => array_diff_key($step, ['name' => 0, 'funnel' => 0]), $steps ?? []);
    }

    /**
     * Cada paso en palabras y, si ya no se puede, por qué.
     *
     * @param  list<array<string, mixed>>|null  $steps
     * @return list<array{type: string, text: string, problem: string|null}>
     */
    public function describe(?array $steps): array
    {
        return array_map(fn (array $step): array => ['type' => (string) $step['type'], 'text' => $this->text($step), 'problem' => $this->problem($step)], $steps ?? []);
    }

    /** @param  array<string, mixed>  $step */
    public function text(array $step): string
    {
        return (string) match ($step['type']) {
            'labels' => implode(', ', array_filter([
                ($step['add'] ?? []) !== [] ? (string) trans_choice('{1} etiqueta :names|[2,*] etiquetas :names', count($step['add']), ['names' => self::enumerate($step['add'])]) : '',
                ($step['remove'] ?? []) !== [] ? (string) __('quita :names', ['names' => self::enumerate($step['remove'])]) : '',
            ])),
            // Con un solo embudo basta la etapa.
            'stage' => count($this->funnels()) > 1 ? __('etapa :stage de :funnel', ['stage' => $this->stageName($step), 'funnel' => $this->funnelName($step)]) : __('etapa :stage', ['stage' => $this->stageName($step)]),
            'assign' => __('pasa a :name', ['name' => $this->assigneeName($step)]),
            'snooze' => match ($step['preset']) {
                'in_1h' => __('se pospone 1 hora'),
                'this_afternoon' => __('se pospone hasta esta tarde'),
                'monday_9' => __('se pospone hasta el lunes'),
                default => __('se pospone hasta mañana'),
            },
            default => isset($step['outcome']) ? __('se cierra como :name', ['name' => $this->outcomeName($step)]) : __('se cierra'),
        };
    }

    /**
     * Por qué este paso ya no se puede en ningún chat, o null si se puede. Lo que depende de cada chat (no está en el embudo, no le caben más
     * etiquetas) lo dice `RunQuickReplySteps` al correrlo.
     *
     * @param  array<string, mixed>  $step
     */
    public function problem(array $step): ?string
    {
        if ($step['type'] === 'assign') {
            $name = $this->assigneeName($step);
            if (isset($step['team'])) {
                return isset($this->teams()[$step['team']]) ? null : (string) __('El equipo :name ya no existe', ['name' => $name]);
            }

            return isset($this->agents()[$step['user']]) ? null : (string) __(':name ya no está en el equipo', ['name' => $name]);
        }
        if ($step['type'] === 'stage') {
            if (! ChatLeadController::offered(app(Entitlements::class), $this->workspace)) {
                return (string) __('El embudo de ventas no está incluido en el plan');
            }
            $stage = ($this->funnels()[$step['pipeline']] ?? null)?->stage((string) $step['stage']);

            return $stage !== null && $stage['kind'] === 'open' ? null : (string) __('La etapa :stage ya no existe', ['stage' => $this->stageName($step)]);
        }
        if ($step['type'] === 'close') {
            if (isset($step['outcome'])) {
                return CloseOutcomes::offered($this->workspace, (string) $step['outcome']) !== null ? null : (string) __('El resultado :name ya no está en la lista', ['name' => $this->outcomeName($step)]);
            }

            // Se guardó antes de que el negocio volviera obligatorio decirlo.
            return $this->mustSayOutcome() ? (string) __('Falta decir cómo termina el chat al cerrarlo') : null;
        }

        return null;
    }

    /**
     * El equipo al que pasa el chat, si es uno de los pasos y todavía existe.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    public static function team(array $steps): ?InboxTeam
    {
        foreach ($steps as $step) {
            if ($step['type'] === 'assign' && isset($step['team'])) {
                return InboxTeam::findByPublicId((string) $step['team']);
            }
        }

        return null;
    }

    /**
     * ¿Solo se anota algo (etiquetas o etapa)? Entonces también sirve en un chat cerrado.
     *
     * @param  list<array<string, mixed>>  $steps
     */
    public static function onlyNotes(array $steps): bool
    {
        return array_diff(array_column($steps, 'type'), self::NOTES) === [];
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @return array{add: list<string>, remove: list<string>}|null null si no quedó ninguna
     */
    private static function labels(array $step): ?array
    {
        $clean = fn (string $key): array => array_values(array_unique(array_filter(
            array_map(fn ($v): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, 32) : '', is_array($step[$key] ?? null) ? $step[$key] : []), fn (string $v): bool => $v !== '')));
        $add = $clean('add');
        $remove = array_values(array_diff($clean('remove'), $add));
        if (count($add) > self::MAX_LABELS || count($remove) > self::MAX_LABELS) {
            throw self::invalid(__('Elige hasta :max etiquetas para poner y :max para quitar.', ['max' => self::MAX_LABELS]));
        }

        return $add === [] && $remove === [] ? null : ['add' => $add, 'remove' => $remove];
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @return array{pipeline: string, stage: string, name: string, funnel: string}
     */
    private function stage(array $step): array
    {
        if (! ChatLeadController::offered(app(Entitlements::class), $this->workspace)) {
            throw self::invalid(__('El embudo de ventas no está incluido en tu plan: quita ese paso.'));
        }
        $funnel = $this->funnels()[is_string($step['pipeline'] ?? null) ? $step['pipeline'] : ''] ?? null;
        $stage = $funnel?->stage(is_string($step['stage'] ?? null) ? $step['stage'] : '');
        if ($funnel === null || $stage === null) {
            throw self::invalid(__('Esa etapa ya no existe: elige otra.'));
        }
        if ($stage['kind'] !== 'open') {
            throw self::invalid(__('Elige una etapa abierta: las de ganado y perdido se marcan en el chat, porque piden el valor o el motivo.'));
        }

        return ['pipeline' => $funnel->publicId(), 'stage' => $stage['key'], 'name' => $stage['label'], 'funnel' => $funnel->name];
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @return array{user: string}|array{team: string, name: string}
     */
    private function assignee(array $step): array
    {
        if (isset($step['team'])) {
            $team = is_string($step['team']) ? ($this->teams()[$step['team']] ?? null) : null;

            return $team !== null ? ['team' => (string) $step['team'], 'name' => $team] : throw self::invalid(__('Ese equipo ya no existe: elige otro.'));
        }
        $user = is_string($step['user'] ?? null) ? $step['user'] : '';

        return isset($this->agents()[$user]) ? ['user' => $user] : throw self::invalid(__('Esa persona no atiende la bandeja: elige a otra.'));
    }

    /**
     * Cómo termina el chat que se cierra: uno de los que ofrece el negocio, o sin decirlo si no lo pide.
     *
     * @param  array<array-key, mixed>  $step
     * @return array{outcome?: string, name?: string}
     */
    private function ending(array $step): array
    {
        $key = is_string($step['outcome'] ?? null) ? $step['outcome'] : '';
        if ($key === '') {
            return $this->mustSayOutcome() ? throw self::invalid(__('Elige cómo termina el chat: tu negocio lo pide al cerrar.')) : [];
        }

        return CloseOutcomes::offered($this->workspace, $key) !== null ? ['outcome' => $key, 'name' => $this->outcomeName(['outcome' => $key])]
            : throw self::invalid(__('Ese resultado ya no está en tu lista: elige otro.'));
    }

    private function mustSayOutcome(): bool
    {
        return CloseOutcomes::of($this->workspace)['mode'] === 'required';
    }

    /** @param  array<string, mixed>  $step */
    private function outcomeName(array $step): string
    {
        return CloseOutcomes::map($this->workspace)[$step['outcome']]['name'] ?? (string) ($step['name'] ?? '');
    }

    /** @param  array<string, mixed>  $step */
    private function assigneeName(array $step): string
    {
        if (isset($step['team'])) {
            return $this->teams()[$step['team']] ?? (string) ($step['name'] ?? '');
        }
        $name = $this->agents()[$step['user']] ?? null;
        if ($name === null) {
            // Quien salió del equipo sigue teniendo nombre, si no borró su cuenta.
            $id = PrefixedId::decode(User::ID_PREFIX, (string) $step['user']);
            $name = $id !== null ? User::query()->whereKey($id)->value('name') : null;
        }

        return is_string($name) && $name !== '' ? $name : (string) __('Esa persona');
    }

    /** @param  array<string, mixed>  $step */
    private function stageName(array $step): string
    {
        return ($this->funnels()[$step['pipeline']] ?? null)?->stage((string) $step['stage'])['label'] ?? (string) ($step['name'] ?? $step['stage']);
    }

    /** @param  array<string, mixed>  $step */
    public function funnelName(array $step): string
    {
        return ($this->funnels()[$step['pipeline']] ?? null)->name ?? (string) ($step['funnel'] ?? '');
    }

    /** @return array<string, string> */
    private function agents(): array
    {
        return $this->agents ??= User::query()->whereIn('id', AssignConversation::agents($this->workspace->id))->get(['id', 'name'])->mapWithKeys(fn (User $u): array => [$u->publicId() => (string) $u->name])->all();
    }

    /** @return array<string, string> */
    private function teams(): array
    {
        return $this->teams ??= InboxTeam::query()->limit(InboxTeam::MAX_PER_WORKSPACE)->get(['id', 'name'])->mapWithKeys(fn (InboxTeam $t): array => [$t->publicId() => $t->name])->all();
    }

    /** @return array<string, LeadPipeline> */
    private function funnels(): array
    {
        return $this->funnels ??= LeadPipeline::query()->get()->mapWithKeys(fn (LeadPipeline $p): array => [$p->publicId() => $p])->all();
    }

    /** @param  array<int, string>  $names */
    private static function enumerate(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : (string) __(':names y :last', ['names' => implode(', ', $names), 'last' => (string) $last]);
    }

    private static function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['steps' => $message]);
    }
}
