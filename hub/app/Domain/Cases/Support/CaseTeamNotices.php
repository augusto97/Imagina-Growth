<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Events\CaseMoved;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Lo que se le avisa al equipo sobre los casos (0.91.0, docs/avisos.md §2), por lo que cada quien eligió en «Mis avisos» → Casos.
 *
 * - **A quien lo tiene** (la persona, o las de su equipo): se lo pasaron, el cliente agregó algo, alguien le dejó una nota, se va a vencer o
 *   toca volver a mirarlo. **Si ya nadie lo tiene**, a quien administra: un plazo no puede correr sin que alguien lo sepa.
 * - **Además, a quien ve todo el negocio:** los que entran, los que se vencen y cuando el cliente dice que no quedó resuelto o lo califica mal.
 * - **Nunca** a quien lo hizo, y una vez cada cosa. Lo que agrega el cliente avisa una vez hasta que alguien lo mira.
 */
final class CaseTeamNotices
{
    /** Los que también le llegan a quien ve todo el negocio, si no los hizo el equipo. */
    private const WATCHED = ['opened', 'reopened', 'rated', 'late'];

    /** Una calificación de estas o menos avisa. */
    private const LOW = 2;

    private const QUOTE = 160;

    public static function tell(Workspace $ws, SupportCase $case, CaseMoved $moved): void
    {
        if (! in_array($moved->kind, ['opened', 'assigned', 'added', 'note', 'reopened', 'rated', 'soon', 'tomorrow', 'late', 'check'], true)) {
            return;
        }
        $event = $moved->eventId !== null ? SupportCaseEvent::query()->find($moved->eventId) : null;
        if ($moved->kind === 'rated' && (int) ($event->data['rating'] ?? 5) > self::LOW) {
            return;
        }
        $holders = self::holders($ws, $case);
        // Lo que hace el equipo le interesa a quien lo tiene. Uno que alguien abre y deja sin nadie sí es de quien administra.
        $to = match (true) {
            $moved->actor === 'team' && ($holders !== [] || $moved->kind !== 'opened') => $holders,
            $holders === [] => self::watchers($ws, true),
            in_array($moved->kind, self::WATCHED, true) => [...$holders, ...self::watchers($ws)],
            default => $holders,
        };
        $to = array_values(array_diff(array_unique($to), [$moved->userId]));
        // Quien se lo queda ya lo sabe, también si su equipo es el que responde.
        if ($to === [] || ($moved->actor === 'team' && $case->owner_id !== null && $case->owner_id === $moved->userId)) {
            return;
        }
        $given = $moved->kind === 'assigned' || ($moved->kind === 'opened' && $moved->actor === 'team' && $holders !== []);
        $kind = $given ? 'assigned' : $moved->kind;
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'case.'.$kind,
            group: 'cases',
            title: self::title($ws, $case, $kind, $moved, $event),
            body: self::body($ws, $case, $kind, $event),
            path: 'casos?caso='.$case->publicId(),
            dedupe: 'case:'.$case->id.':'.$kind.':'.match ($kind) {
                'added' => (string) ($case->news_at?->getTimestamp() ?? 0),
                'soon', 'tomorrow', 'late' => (string) $case->due_at->getTimestamp(),
                default => $moved->eventId ?? now()->toDateString(),
            },
            subjectType: 'case',
            subjectId: $case->id,
            userIds: $to,
            excludeUserId: $moved->userId,
            contactId: $case->contact_id,
            privateBody: true,
        ));
    }

    /** Lo que dice un caso de quién es, para una frase: el nombre de la ficha, el que escribió en el formulario o «un cliente». */
    public static function name(SupportCase $case): string
    {
        $contact = $case->contact_id !== null ? Contact::query()->find($case->contact_id) : null;

        return $contact?->displayName() ?: (trim((string) ($case->sender['name'] ?? '')) ?: (string) __('un cliente'));
    }

    private static function title(Workspace $ws, SupportCase $case, string $kind, CaseMoved $moved, ?SupportCaseEvent $event): string
    {
        $name = self::name($case);
        $with = ['number' => $case->number, 'name' => $name];
        $who = ['name' => Str::ucfirst($name)] + $with;

        return (string) match ($kind) {
            'opened' => __('Caso nuevo :number: :kind de :name', $with + ['kind' => CaseTexts::kind($case->kind)]),
            'assigned' => $case->owner_id !== null ? __('Te asignaron el caso :number de :name', $with)
                : __('Un caso espera en :team: :number de :name', $with + ['team' => (string) InboxTeam::query()->whereKey($case->team_id)->value('name')]),
            'added' => __(':name agregó algo al caso :number', $who),
            'note' => __(':person escribió una nota en el caso :number', $with + ['person' => (string) (User::query()->whereKey($moved->userId)->value('name') ?? __('Alguien del equipo'))]),
            'reopened' => $moved->actor === 'team' ? __('Volvieron a abrir el caso :number de :name', $with) : __(':name dice que el caso :number no quedó resuelto', $who),
            'rated' => __(':name calificó con :rating de 5 la respuesta del caso :number', $who + ['rating' => (int) ($event->data['rating'] ?? 1)]),
            'late' => __('Se venció el caso :number de :name', $with),
            'check' => __('Hoy toca volver a mirar el caso :number de :name', $with),
            default => __('El caso :number de :name se vence :when', $with + ['when' => self::when($ws, $case)]),
        };
    }

    private static function body(Workspace $ws, SupportCase $case, string $kind, ?SupportCaseEvent $event): ?string
    {
        $day = ['day' => CaseTexts::day($ws, $case->due_at)];
        $files = (int) ($event->data['files'] ?? 0);
        $said = self::sentence(Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $event?->body)), self::QUOTE, '…', true));
        $parts = match ($kind) {
            'added', 'note' => [$said !== '' ? $said : ($files > 0 ? trans_choice('{1} Mandó un archivo.|[2,*] Mandó :count archivos.', $files) : '')],
            'reopened' => [$said, __('Hay que responder a más tardar el :day.', $day)],
            'late' => [self::sentence($case->title()), __('Había que responder el :day.', $day)],
            'soon', 'tomorrow' => [self::sentence($case->title()), $case->status === 'waiting' && $case->waiting_on === 'customer' ? __('Está esperando algo del cliente: escríbele o dale más tiempo.') : null],
            'rated' => [self::sentence($case->title())],
            default => [self::sentence($case->title()), __('Hay que responder a más tardar el :day.', $day)],
        };
        $body = trim(implode(' ', array_filter(array_map(fn (mixed $p): string => is_string($p) ? $p : '', $parts))));

        return $body !== '' ? $body : null;
    }

    /** «hoy», «mañana» o «el lunes 18 de enero»: entre un viernes y un lunes, «mañana» no sería verdad. */
    private static function when(Workspace $ws, SupportCase $case): string
    {
        [$today, $last] = [CaseDeadline::local($ws, now()), CaseDeadline::local($ws, $case->due_at)];

        return (string) match (true) {
            $last->isSameDay($today) => __('hoy'),
            $last->isSameDay($today->addDay()) => __('mañana'),
            default => __('el :weekday :day', ['weekday' => $last->settings(['locale' => 'es'])->isoFormat('dddd'), 'day' => CaseTexts::day($ws, $case->due_at)]),
        };
    }

    private static function sentence(string $text): string
    {
        return $text === '' || preg_match('/[.!?…]$/u', $text) === 1 ? $text : $text.'.';
    }

    /**
     * Quien lo tiene hoy: la persona o, si es de un equipo, las que atienden. Vacío si ya no queda nadie.
     *
     * @return list<string>
     */
    private static function holders(Workspace $ws, SupportCase $case): array
    {
        $agents = AssignConversation::agents($ws->id);
        if ($case->owner_id !== null && in_array($case->owner_id, $agents, true)) {
            return [$case->owner_id];
        }
        $team = $case->team_id !== null ? InboxTeam::query()->find($case->team_id) : null;

        return $team !== null ? array_values(array_intersect($team->members(), $agents)) : [];
    }

    /**
     * Quienes administran y eligieron «De todo el negocio».
     *
     * @param  bool  $someone  nadie más se va a enterar: si ninguno lo eligió, todos
     * @return list<string>
     */
    private static function watchers(Workspace $ws, bool $someone = false): array
    {
        $managers = AssignConversation::managers($ws->id);
        $saved = NoticePreference::query()->whereIn('user_id', $managers)->get()->keyBy('user_id');
        $all = array_values(array_filter($managers, fn (string $id): bool => NoticePreferences::for($id, WorkspaceRole::Admin, $saved->get($id) ?? new NoticePreference)['cases']['scope'] === 'all'));

        return $all === [] && $someone ? $managers : $all;
    }
}
