<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Suggestions\Rules\CouponFirst;
use App\Domain\Flows\Suggestions\Rules\IdleLast;
use App\Domain\Flows\Suggestions\Rules\LateStart;
use App\Domain\Flows\Suggestions\Rules\MissingChannel;
use App\Domain\Flows\Suggestions\Rules\NoOpens;
use App\Domain\Flows\Suggestions\Rules\SingleTry;
use App\Domain\Flows\Suggestions\Rules\SuggestionRule;
use App\Domain\Flows\Suggestions\Rules\UnseenReplies;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La mejora de la semana de un negocio (0.89.0, docs/diseno/se-mantiene-solo.md §4): mira las automatizaciones que se pueden mejorar con lo que
 * pasó en el último mes, se queda con el cambio que le llega a más gente y lo deja propuesto. Antes lo prueba en seco: si el recorrido como
 * quedaría no se puede publicar tal cual, no se propone.
 *
 * No propone nada sobre una con cambios sin publicar, recién publicada, parada, o con otra mejora puesta que todavía se está midiendo.
 */
final class ProposeSuggestion
{
    /** @var list<class-string<SuggestionRule>> */
    public const RULES = [MissingChannel::class, LateStart::class, SingleTry::class, UnseenReplies::class, CouponFirst::class, NoOpens::class, IdleLast::class];

    /** Una versión recién publicada todavía no dice nada. */
    private const SETTLED_DAYS = 14;

    /** Lo que se queda a la vista una propuesta sin respuesta, y lo que tarda en volver si salió otra. */
    public const OPEN_DAYS = 28;

    /** Aplicada, la misma no se propone otra vez antes de esto. */
    private const AGAIN_DAYS = 90;

    public function __construct(private readonly GraphValidator $validator, private readonly SubjectWriter $subjects) {}

    /**
     * La de esta semana, o null si ya hubo una o no hay nada que valga la pena.
     *
     * @throws Throwable si no encontró ninguna y alguna regla falló
     */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): ?FlowSuggestion
    {
        $now ??= CarbonImmutable::now();
        $week = self::week($workspace, $now);
        if (FlowSuggestion::query()->where('week', $week)->exists()) {
            return null;
        }
        $failed = null;
        foreach ($this->ranked($workspace, $now, $failed) as $proposal) {
            $proposal = $this->ready($workspace, $proposal);
            if ($proposal !== null) {
                return $this->save($workspace, $proposal, $week);
            }
        }

        return $failed === null ? null : throw $failed; // no es que no haya nada: no se pudo mirar todo
    }

    /** El lunes de esa semana en la zona del negocio. */
    public static function week(Workspace $workspace, CarbonImmutable $now): string
    {
        return $now->setTimezone((string) ($workspace->timezone ?: 'America/Bogota'))->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }

    /**
     * De la que le llega a más gente a la que menos. Una regla que falla no quita las demás.
     *
     * @return list<Proposal>
     */
    private function ranked(Workspace $workspace, CarbonImmutable $now, ?Throwable &$failed): array
    {
        $flows = $this->candidates($now);
        $versions = FlowVersion::query()->whereKey($flows->pluck('current_version_id')->all())->where('published_at', '<=', $now->subDays(self::SETTLED_DAYS))->get()->keyBy('flow_id');
        $connected = FlowChannels::connected();
        $whatsapp = $connected->has('whatsapp') && LibraryAdapter::whatsappSendsMarketing($workspace->id);
        $figures = new FlowFigures($workspace, $versions->map(fn (FlowVersion $v): string => $v->id)->all(), $now);
        $closed = self::closed($now);
        $proposals = [];
        foreach ($flows as $flow) {
            $version = $versions->get($flow->id);
            if ($version === null) {
                continue;
            }
            $case = new FlowCase($workspace, $flow, $version, $figures, $whatsapp, $connected->has('email'));
            foreach (self::RULES as $class) {
                KeepGoing::run('flows.suggest', function () use ($class, $case, $closed, &$proposals, &$failed): void {
                    $rule = new $class;
                    try {
                        $proposal = isset($closed[$case->flow->id.':'.$rule->key()]) ? null : $rule->propose($case);
                    } catch (Throwable $e) {
                        throw $failed ??= $e;
                    }
                    if ($proposal !== null) {
                        $proposals[] = $proposal;
                    }
                }, ['workspace' => $workspace->id, 'flow' => $flow->id, 'rule' => $class]);
            }
        }
        usort($proposals, fn (Proposal $a, Proposal $b): int => $b->score() <=> $a->score());

        return $proposals;
    }

    /** @return Collection<int, Flow> */
    private function candidates(CarbonImmutable $now): Collection
    {
        $busy = FlowSuggestion::query()->whereIn('status', [FlowSuggestion::DRAFTED, FlowSuggestion::WAITING])
            ->orWhere(fn ($q) => $q->where('status', FlowSuggestion::APPLIED)->whereNull('result_at'))->pluck('flow_id');

        return Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')
            ->whereNotIn('id', $busy->merge(FlowHealthCheck::query()->where('state', FlowHealth::STOPPED)->pluck('flow_id'))->unique()->all())
            ->whereNotIn('id', FlowVersion::query()->whereNull('published_at')->distinct()->pluck('flow_id')->all())->orderBy('id')->get();
    }

    /**
     * Lo que no se vuelve a proponer todavía, o nunca si dijeron que no.
     *
     * @return array<string, true> `automatización:regla`
     */
    private static function closed(CarbonImmutable $now): array
    {
        $out = [];
        foreach (FlowSuggestion::query()->get(['id', 'flow_id', 'rule', 'status', 'applied_at', 'created_at']) as $past) {
            $again = match ($past->status) {
                FlowSuggestion::DISMISSED, FlowSuggestion::REVERTED => null,
                FlowSuggestion::APPLIED => $past->applied_at?->toImmutable()->addDays(self::AGAIN_DAYS),
                default => $past->created_at?->toImmutable()->addDays(self::OPEN_DAYS),
            };
            if ($again === null || $again->gt($now)) {
                $out[$past->flow_id.':'.$past->rule] = true;
            }
        }

        return $out;
    }

    /** Con el asunto escrito, si hace falta, y probada. */
    private function ready(Workspace $workspace, Proposal $proposal): ?Proposal
    {
        if ($proposal->rule === 'no_opens') {
            $original = Template::findByPublicId($proposal->templates[0]['of'] ?? null);
            $subject = $original === null ? null : $this->subjects->write($workspace, $original);
            if ($subject === null) {
                return null;
            }
            $proposal = $proposal->with([['subject' => $subject] + $proposal->templates[0]]);
        }
        $errors = $this->errors($workspace, $proposal);
        if ($errors !== []) {
            Log::warning('flows.suggestion_invalid', ['workspace' => $workspace->id, 'flow' => $proposal->case->flow->id, 'rule' => $proposal->rule, 'errors' => $errors]);

            return null;
        }

        return $proposal;
    }

    /** @return array<string, list<string>> lo que diría «Publicar» del recorrido como quedaría, con los mensajes creados y todo deshecho al final */
    private function errors(Workspace $workspace, Proposal $proposal): array
    {
        DB::beginTransaction();
        try {
            $graph = NewMessages::pretend($workspace, $proposal->change());

            return $this->validator->validate(Graph::fromArray($graph), $workspace->id, (array) $proposal->case->flow->trigger);
        } finally {
            DB::rollBack();
        }
    }

    private function save(Workspace $workspace, Proposal $proposal, string $week): ?FlowSuggestion
    {
        try {
            return DB::transaction(function () use ($workspace, $proposal, $week): FlowSuggestion {
                FlowSuggestion::query()->where('status', FlowSuggestion::OPEN)->update(['status' => FlowSuggestion::EXPIRED, 'updated_at' => now()]);

                return FlowSuggestion::query()->create([
                    'workspace_id' => $workspace->id, 'flow_id' => $proposal->case->flow->id, 'rule' => $proposal->rule, 'week' => $week, 'status' => FlowSuggestion::OPEN,
                    'base_version_id' => $proposal->case->version->id, 'score' => $proposal->score(),
                    'change' => $proposal->change(),
                    'facts' => $proposal->facts + ['whatsapp' => $proposal->whatsapp],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return null; // otra revisión del mismo negocio llegó primero
        }
    }
}
