<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Http\Public;

use App\Domain\Approvals\Facts\SeenWords;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\ApprovalTimes;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que ve quien aprueba en su enlace (0.94.0, docs/diseno/para-la-agencia.md §3): cada campaña con su mensaje, a cuántas personas, cuándo y
 * cuánto cuesta, o en palabras qué pasó con ella y qué puede hacer. Nunca el nombre interno de la campaña, ni una persona de la lista, ni por
 * qué una que ya aprobó no quedó programada: eso es de quien la pidió.
 *
 * El contenido se ve mientras la campaña espera respuesta, y después, lo que esa persona respondió. De lo demás solo se dice qué pasó.
 *
 * @phpstan-type Row array{id: string, anchor: string, title: string, words: string, state: string, head: string, says: list<string>, newer: string|null, shows: bool, channel: string, by: string, versions: list<array<string, mixed>>, facts: list<array<string, mixed>>, changes: list<array{label: string, before: string|null, after: string|null}>, fingerprint: string, after: string}
 */
final class ApprovalPage
{
    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const CHANGES = 'changes';

    public const OUTDATED = 'outdated';

    public const LATE = 'late';

    public const CLOSED = 'closed';

    /**
     * @param  string|null  $done  con qué vuelve de responder: `si`, `todas`, `algunas` o `cambio`
     * @return array<string, mixed>
     */
    public function of(Workspace $workspace, ApprovalRequest $request, ?string $done = null): array
    {
        $now = CarbonImmutable::now();
        $zone = (string) ($workspace->timezone ?: 'America/Bogota');
        $asks = trim((string) ($request->requested_by !== null ? User::query()->whereKey($request->requested_by)->value('name') : ''));
        $who = $asks !== '' ? Approver::first($asks) : PlatformMail::fromName($workspace);
        $items = $request->items->loadMissing('campaign');
        $live = CurrentApproval::many(array_values($items->map(fn (ApprovalItem $i): string => $i->campaign_id)->all()));
        $previous = ApprovalItem::query()->whereIn('id', $items->pluck('previous_id')->filter()->all())->get()->keyBy('id');
        $rows = array_values($items->map(fn (ApprovalItem $i): array => $this->row($workspace, $request, $i, $live[$i->campaign_id] ?? null, $previous->get((string) $i->previous_id), $who, $zone, $now))->all());
        $open = array_values(array_filter($rows, fn (array $r): bool => $r['state'] === self::OPEN));
        $due = $items->filter(fn (ApprovalItem $i): bool => self::state($i) === self::OPEN)->sortBy('due_at')->first();

        return [
            'rows' => $rows,
            'open' => count($open),
            'next' => $open[0]['anchor'] ?? null,
            'client' => PlatformMail::fromName($workspace),
            'asks' => $asks !== '' ? $asks : null,
            'who' => $who,
            // Quien dijo su nombre al responder la primera no lo vuelve a escribir en las que faltan.
            'person' => (string) ($items->filter(fn (ApprovalItem $i): bool => $i->answered_by === null && $i->answered_name !== null)->sortByDesc('answered_at')->first()->answered_name ?? $request->approver_name),
            'until' => $due?->due_at === null ? null : SeenWords::moment(CarbonImmutable::parse($due->due_at), $zone),
            'dated' => $due !== null && $due->seen['when']['mode'] !== 'now',
            'done' => $this->done($rows, $done),
        ];
    }

    public static function state(ApprovalItem $item): string
    {
        return match (true) {
            $item->status === ApprovalItem::WAITING && $item->campaign?->status !== Campaign::DRAFT => self::CLOSED,
            $item->status === ApprovalItem::WAITING => ApprovalTimes::isOver($item) ? self::LATE : self::OPEN,
            $item->status === ApprovalItem::APPROVED => self::APPROVED,
            $item->status === ApprovalItem::CHANGES => self::CHANGES,
            $item->status === ApprovalItem::OUTDATED => self::OUTDATED,
            $item->status === ApprovalItem::EXPIRED => self::LATE,
            default => self::CLOSED,
        };
    }

    /** ¿Se puede ver su contenido? Mientras espera respuesta, y después lo que esa persona respondió. */
    public static function shows(ApprovalItem $item): bool
    {
        return in_array(self::state($item), [self::OPEN, self::APPROVED, self::CHANGES], true);
    }

    /** @return Row */
    private function row(Workspace $workspace, ApprovalRequest $request, ApprovalItem $item, ?ApprovalItem $live, ?ApprovalItem $previous, string $who, string $zone, CarbonImmutable $now): array
    {
        $seen = $item->seen;
        $state = self::state($item);
        $newer = $state === self::OPEN || $state === self::APPROVED ? null : self::newer($workspace, $request, $item, $live);
        [$head, $says] = $this->says($request, $item, $state, $newer !== null, $who, $zone);

        return [
            'id' => $item->publicId(),
            'anchor' => 'c'.($item->position + 1),
            'title' => SeenWords::name($seen),
            'words' => (string) $seen['title'],
            'state' => $state,
            'head' => $head,
            'says' => array_map(SeenWords::sentence(...), $says),
            'newer' => $newer,
            'shows' => self::shows($item),
            'channel' => SeenWords::channel((string) $seen['channel']),
            'by' => SeenWords::by((string) $seen['channel']),
            'versions' => array_values((array) $seen['versions']),
            'facts' => SeenWords::facts($seen, $state === self::OPEN ? $now : null),
            'changes' => $state === self::OPEN && $previous !== null ? SeenWords::changes($previous->seen, $seen) : [],
            'fingerprint' => $item->fingerprint,
            // Qué va a pasar al tocar «Aprobar».
            'after' => match (true) {
                $request->on_approve === ApprovalRequest::NOTIFY => (string) __('Al aprobarla, le avisamos a :who para que la programe.', ['who' => $who]),
                $seen['when']['mode'] === 'now' => (string) __('Al aprobarla, empieza a salir.'),
                default => (string) __('Al aprobarla, sale sola en esa fecha.'),
            },
        ];
    }

    /**
     * Qué pasó con una que ya no espera respuesta: el título y las frases que siguen.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function says(ApprovalRequest $request, ApprovalItem $item, string $state, bool $newer, string $who, string $zone): array
    {
        $new = (string) __(':who ya te mandó otra. Ábrela para responder.', ['who' => $who]);
        $dated = $item->seen['when']['mode'] !== 'now';
        $at = $item->answered_at === null ? '' : SeenWords::moment(CarbonImmutable::parse($item->answered_at), $zone);
        $other = $item->answered_name !== null && $item->answered_name !== $request->approver_name ? $item->answered_name : null;

        return match ($state) {
            self::APPROVED => [$other !== null ? (string) __('La aprobó :name', ['name' => $other]) : (string) __('La aprobaste'), [(string) __('Fue el :at.', ['at' => $at]), $this->next($request, $item, $who)]],
            self::CHANGES => [$other !== null ? (string) __(':name pidió un cambio', ['name' => $other]) : (string) __('Pediste un cambio'),
                ['«'.$item->comment.'»', $newer ? $new : (string) __('Le avisamos a :who. Cuando lo haga, te manda la campaña otra vez.', ['who' => $who])]],
            self::OUTDATED => [$item->answered_at !== null ? (string) __('Cambió después de que la aprobaste') : (string) __('Cambió después de que te la mandaron'),
                [(string) __('Esa versión ya no va a salir.'), $newer ? $new : (string) __(':who te la tiene que mandar otra vez, con lo que cambió.', ['who' => $who])]],
            self::LATE => [$dated ? (string) __('Ya pasó la fecha y no salió') : (string) __('Este enlace ya venció'),
                [$newer ? $new : ($dated ? (string) __('Faltó tu respuesta. Si todavía la quieres, dile a :who que la ponga para otro día.', ['who' => $who]) : (string) __('Dile a :who que te la mande otra vez.', ['who' => $who]))]],
            self::OPEN => ['', []],
            default => $newer ? [(string) __('Hay una versión más nueva'), [$new]] : [(string) __('Ya no hace falta tu respuesta'), [(string) __('Si tienes dudas, escríbele a :who.', ['who' => $who])]],
        };
    }

    /** Lo que sigue después de un «Aprobar». Si algo la frenó, es asunto de quien la pidió. */
    private function next(ApprovalRequest $request, ApprovalItem $item, string $who): string
    {
        $status = $item->campaign?->status;
        $settling = $item->outcome === null && $request->on_approve === ApprovalRequest::SEND;

        return (string) match (true) {
            in_array($status, [Campaign::SENDING, Campaign::PAUSED], true) => __('Ya empezó a salir.'),
            $status === Campaign::SENT => __('Ya salió.'),
            $status === Campaign::AWAITING_META => __('WhatsApp todavía está revisando el mensaje. Sale cuando lo apruebe.'),
            $settling || in_array($status, [Campaign::SCHEDULED, Campaign::PREPARING], true) => $item->seen['when']['mode'] === 'now' ? __('Ya empieza a salir.') : __('Sale el :date.', ['date' => SeenWords::leaves($item->seen)]),
            default => __('Le avisamos a :who para que la programe.', ['who' => $who]),
        };
    }

    /** El enlace del pedido que la reemplazó, si es de la misma persona. De uno que alguien anuló no se lleva a ninguna parte. */
    private static function newer(Workspace $workspace, ApprovalRequest $request, ApprovalItem $item, ?ApprovalItem $live): ?string
    {
        if ($live?->request === null || $live->request_id === $request->id || $live->request->link_hash === null || ! $live->request->samePerson($request)
            || ($item->status === ApprovalItem::CANCELLED && $item->outcome !== ApprovalItem::REPLACED)) {
            return null;
        }

        return ApprovalLink::url($workspace, $live->request);
    }

    /**
     * «Listo»: lo que acaba de responder, si de verdad quedó.
     *
     * @param  list<Row>  $rows
     */
    private function done(array $rows, ?string $done): ?string
    {
        [$state, $say] = match ($done) {
            'si' => [self::APPROVED, (string) __('Listo, quedó aprobada.')],
            'todas' => [self::APPROVED, (string) __('Listo, quedaron aprobadas.')],
            'algunas' => [self::APPROVED, (string) __('Quedaron aprobadas las que seguían igual. Mira abajo la que cambió.')],
            'cambio' => [self::CHANGES, (string) __('Listo, le mandamos tu cambio.')],
            default => [null, ''],
        };
        if ($state === null || ! in_array($state, array_column($rows, 'state'), true)) {
            return null;
        }
        $left = count(array_filter($rows, fn (array $r): bool => $r['state'] === self::OPEN));

        return trim($say.' '.($left > 0 ? trans_choice('Te falta una.|Te faltan :count.', $left, ['count' => $left]) : ''));
    }
}
