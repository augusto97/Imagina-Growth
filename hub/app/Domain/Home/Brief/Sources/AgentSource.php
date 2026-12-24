<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\FindsBriefPoint;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Inbox\Incidents\Brief\IncidentSource;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionRow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que el agente necesita del equipo (0.89.0; antes era la tarjeta «Tu agente necesita»): la acción que dejó de funcionar, **lo que más lo
 * frena** (§6: en cuántos chats se quedó sin respuesta por lo mismo, que se contesta ahí mismo), sus demás preguntas, lo que los clientes
 * preguntaron y no supo, y lo que aprendió y espera un sí. Todo sigue en el estudio del agente.
 *
 * Un asunto sale una vez: la pregunta que ya es un freno no se cuenta entre las demás, y el hallazgo de temas que pasa al equipo le deja el lugar
 * (`InsightsSource`).
 */
final class AgentSource implements BriefSource, FindsBriefPoint
{
    /** La clave de cada asunto que no sabe, seguida de su pregunta (`aqs_…`). */
    public const FRICTION = 'agent_friction:';

    private const REVIEW = 'bandeja/agente?seccion=revisar&parte=';

    public function __construct(private readonly HomeConversations $conversations, private readonly AgentFrictions $frictions) {}

    public function group(): string
    {
        return 'agent';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        if (! self::sees($context)) {
            return [];
        }
        $needs = $this->conversations->agentNeeds();
        $points = [];
        // Una acción propia que falla (0.87.0): la IA no puede hacer lo que le piden hasta que alguien revise ese sistema.
        if ($needs['actions'] > 0) {
            $points[] = OwnPoint::make('agent_actions', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'bandeja/agente?seccion=atiende&parte=acciones'], $needs['actions'], dismissible: false);
        }
        $told = [];
        $shown = 0;
        foreach ($this->frictions($workspace, $context) as $row) {
            $point = $this->friction($row, $workspace, $context);
            // La que esa persona quitó le deja el lugar a la que sigue, y tampoco vuelve como pregunta suelta.
            $hidden = isset(MorningBrief::dismissed($workspace, $context)[$point->key]);
            if (! $hidden && $shown === AgentFrictions::ROWS) {
                break;
            }
            $shown += $hidden ? 0 : 1;
            $points[] = $point;
            if ($row->kind === FrictionRow::UNKNOWN && $row->question !== null) {
                $told[] = $row->question->id;
            }
        }
        $first = $needs['questions'] > count($told) ? self::otherQuestions($workspace, $told)->orderByDesc('asks')->orderByDesc('id')->first() : null;
        if ($first !== null) {
            // De las demás, la misma que va primero en «Te pregunta»: la que más hacen los clientes.
            $count = self::asks($workspace) ? $needs['questions'] - count($told) : self::otherQuestions($workspace, $told)->count();
            $points[] = OwnPoint::make('agent_questions', $this->group(), BriefPoint::GAIN, ['kind' => 'answer', 'to' => self::REVIEW.'preguntas', 'payload' => ['question' => $first->publicId()]], $count,
                ['question' => $first->question, 'asks' => Money::number($first->asks)], variant: $first->asks > 1 ? '_asked' : '');
        } elseif ($needs['gaps'] > 0 && $told === []) {
            $points[] = OwnPoint::make('agent_gaps', $this->group(), BriefPoint::GAIN, ['kind' => 'link', 'to' => self::REVIEW.'vacios'], $needs['gaps']);
        }
        if ($needs['proposals'] + $needs['lessons'] > 0) {
            $points[] = OwnPoint::make('agent_review', $this->group(), BriefPoint::IMPROVE, ['kind' => 'link', 'to' => self::REVIEW.($needs['proposals'] > 0 ? 'orden' : 'reglas')], $needs['proposals'] + $needs['lessons']);
        }

        return $points;
    }

    /** Un freno que ya no está entre los primeros (llegaron otros con más chats) sigue abriendo desde su aviso. */
    public function find(Workspace $workspace, BriefContext $context, string $key): ?BriefPoint
    {
        if (! self::sees($context) || preg_match('/^agent_(?:friction|friction_again|slots):(\w+)$/', $key, $match) !== 1) {
            return null;
        }
        foreach ($this->frictions($workspace, $context) as $row) {
            if ($row->id === $match[1]) {
                $point = $this->friction($row, $workspace, $context);

                return $point->key === $key ? $point : null;
            }
        }

        return null;
    }

    /**
     * Lo que frena al agente y se puede arreglar desde aquí, una vez por petición. Con «Que me pregunte lo que no sabe» apagado, lo que no sabe se
     * ve en «Cómo va» y no se le pone delante a nadie. La acción que falla ya tiene su punto.
     *
     * @return list<FrictionRow>
     */
    public function frictions(Workspace $workspace, BriefContext $context): array
    {
        $rows = $context->strategies->remember('agent.frictions', fn (): array => $this->frictions->rows($workspace->id));
        $asks = $rows !== [] && self::asks($workspace);

        return array_values(array_filter($rows, fn (FrictionRow $row): bool => $row->kind !== FrictionRow::ACTION && ($asks || $row->question === null)));
    }

    public static function sees(BriefContext $context): bool
    {
        return $context->role->can('manageInbox') && $context->strategies->module('inbox') && $context->strategies->module('ai_agent');
    }

    private function friction(FrictionRow $row, Workspace $workspace, BriefContext $context): BriefPoint
    {
        $question = $row->question;
        if ($row->kind === FrictionRow::SLOTS) {
            $price = (float) (BookingService::findByPublicId($row->id)->price ?? 0);

            return OwnPoint::make('agent_slots', $this->group(), BriefPoint::GAIN, ['kind' => 'link', 'to' => (string) $row->to], $row->count,
                ['name' => (string) $row->name, 'amount' => Money::format($price, (string) ($workspace->currency ?: 'COP'))], key: 'agent_slots:'.$row->id, variant: $price > 0 ? '_price' : '');
        }
        $theme = (string) $question?->theme;
        // Si ahora mismo escriben muchos por eso (0.93.0), ya lo dice ese punto y no se repite.
        $cause = ['cause' => $question !== null ? IncidentSource::causes($workspace, $context, $question->question.'. '.$theme) : []];
        if ($row->kind === FrictionRow::AGAIN) {
            return OwnPoint::make('agent_friction_again', $this->group(), BriefPoint::GAIN, ['kind' => 'link', 'to' => (string) $row->to] + ($cause['cause'] !== [] ? ['payload' => $cause] : []), $row->count,
                ['about' => $theme !== '' ? $theme : (string) __('brief.friction.to_reply', ['question' => $question !== null ? FrictionRow::label($question) : ''])], key: 'agent_friction_again:'.$row->id);
        }
        $replies = $question?->replyGroups() ?? [];

        return OwnPoint::make($row->allPassed ? 'agent_friction_passed' : 'agent_friction', $this->group(), BriefPoint::GAIN,
            ['kind' => 'answer', 'to' => (string) $row->to, 'payload' => ['question' => $row->id] + array_filter($cause)], $row->count,
            ['about' => $theme !== '' ? $theme : (string) __('brief.friction.reply', ['question' => $question !== null ? FrictionRow::label($question) : ''])], key: self::FRICTION.$row->id,
            why: __('brief.friction.why_'.match (true) {
                count($replies) > 1 => 'differ', $question?->proposed_answer !== null => 'ready', default => 'plain',
            }));
    }

    /**
     * Las preguntas que no se dicen ya como freno.
     *
     * @param  list<string>  $told
     * @return Builder<AgentQuestion>
     */
    private static function otherQuestions(Workspace $workspace, array $told): Builder
    {
        return AgentQuestion::query()->where('status', 'pending')->when($told !== [], fn ($q) => $q->whereNotIn('id', $told))
            ->when(! self::asks($workspace), fn ($q) => $q->where('origin', '!=', 'friction'));
    }

    private static function asks(Workspace $workspace): bool
    {
        return AgentSettings::current($workspace->id)->learningRules()['ask'];
    }
}
