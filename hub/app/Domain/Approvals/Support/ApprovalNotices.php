<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Approvals\Facts\SeenWords;
use App\Domain\Approvals\Jobs\TellRequester;
use App\Domain\Approvals\Mail\ApprovalMail;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/**
 * Lo que se avisa de una aprobación (0.94.0, docs/avisos.md, grupo `campaigns`):
 *
 * - a quien aprueba, que se la piden (`asked`) y un recordatorio (`reminder`). A alguien del equipo por «Mis avisos»; a alguien sin cuenta, con
 *   un correo de la plataforma. Por WhatsApp no sale nada del número del negocio: lo manda quien la pidió, desde el suyo;
 * - a quien la pidió, lo que pasó (`answered`, `changes`, `expired`, `outdated`), aunque entre por su agencia (`TellRequester`).
 *
 * El enlace que da acceso viaja en el correo, nunca en la campana: ahí queda guardado.
 */
final class ApprovalNotices
{
    /**
     * Le llega a quien aprueba: el pedido o, el día antes, el recordatorio. Devuelve si salió algo.
     *
     * @param  list<ApprovalItem>|null  $items  de cuáles se habla; null = todas las que esperan
     */
    public static function ask(Workspace $workspace, ApprovalRequest $request, ?array $items = null, bool $again = false): bool
    {
        $items = collect($items ?? $request->items->all())->where('status', ApprovalItem::WAITING)->sortBy('due_at')->values();
        $first = $items->first();
        if ($first === null) {
            return false;
        }
        $from = $request->requested_by !== null ? User::query()->find($request->requested_by) : null;
        $title = self::title($workspace, $items->count(), $from?->name, $again);
        if ($request->channel === ApprovalRequest::APP && $request->approver_id !== null) {
            $body = match (true) {
                $items->count() === 1 => SeenWords::line($first->seen),
                $first->seen['when']['mode'] === 'now' => __('Salen apenas las apruebes.'),
                default => __('La primera sale el :moment.', ['moment' => SeenWords::moment((string) $first->seen['when']['leaves_at'], (string) $first->seen['when']['timezone'])]),
            };
            DeliverTeamNotice::for($workspace, new TeamNotice(kind: $again ? 'campaign.approval_reminder' : 'campaign.approval_asked', group: 'campaigns', title: $title, body: SeenWords::sentence($body),
                path: 'aprobar/'.$request->publicId(), dedupe: 'approval:'.$request->id.':'.($again ? 'again' : 'ask').':'.now()->format('YmdHi'), userIds: [$request->approver_id],
                mailLink: ['url' => ApprovalLink::url($workspace, $request), 'label' => __('Ver y aprobar')], always: true));

            return true;
        }
        if ($request->channel !== ApprovalRequest::EMAIL || $request->approver_contact === null || ! PlatformMail::available()) {
            return false;
        }
        Mail::to($request->approver_contact, (string) $request->approver_name)->send((new ApprovalMail(
            title: $title, person: Approver::first($request->approver_name), asks: (string) ($from->name ?? ''), business: PlatformMail::fromName($workspace), reply: $from?->email,
            campaigns: array_values($items->map(fn (ApprovalItem $i): array => ['title' => (string) $i->seen['title'], 'line' => SeenWords::line($i->seen)])->all()),
            until: SeenWords::moment(CarbonImmutable::parse($first->due_at), (string) ($workspace->timezone ?: 'America/Bogota')), sends: $items->contains(fn (ApprovalItem $i): bool => $i->seen['when']['mode'] !== 'now'),
            again: $again, url: ApprovalLink::url($workspace, $request), brand: app(Branding::class)->for($workspace),
        ))->locale(app()->getLocale()));

        return true;
    }

    /** «Camila te pide aprobar 4 campañas de Café La Montaña» */
    private static function title(Workspace $workspace, int $count, ?string $from, bool $again): string
    {
        $business = PlatformMail::fromName($workspace);
        if ($again) {
            return trans_choice('Falta tu respuesta: una campaña de :business|Falta tu respuesta: :count campañas de :business', $count, ['business' => $business, 'count' => $count]);
        }

        return $from === null ? trans_choice('Te piden aprobar una campaña de :business|Te piden aprobar :count campañas de :business', $count, ['business' => $business, 'count' => $count])
            : trans_choice(':from te pide aprobar una campaña de :business|:from te pide aprobar :count campañas de :business', $count, ['from' => Approver::first($from), 'business' => $business, 'count' => $count]);
    }

    /**
     * El día antes, a quien la pidió: si por WhatsApp, que la recuerde él; si no, que ya se le recordó.
     *
     * @param  non-empty-list<ApprovalItem>  $items
     */
    public static function reminded(Workspace $workspace, ApprovalRequest $request, array $items): void
    {
        $name = Approver::first($request->approver_name);
        self::tell($workspace, $request->requested_by, 'campaign.approval_reminder', trans_choice(':name todavía no aprueba «:campaign»|:name todavía no aprueba :count campañas', count($items), ['name' => $name, 'count' => count($items), 'campaign' => self::name($items[0])]),
            $request->channel === ApprovalRequest::WHATSAPP ? __('Sin su respuesta no sale. Recuérdaselo por WhatsApp: el mensaje está listo en la campaña.') : __('Sin su respuesta no sale. Ya se lo recordamos.'),
            self::path($items), 'reminded:'.$items[0]->id);
    }

    /**
     * Respondió que sí: qué pasó con cada una.
     *
     * @param  non-empty-list<ApprovalItem>  $items
     */
    public static function answered(Workspace $workspace, array $items): void
    {
        $first = $items[0];
        $name = Approver::first($first->answered_name);
        $held = array_values(array_filter($items, fn (ApprovalItem $i): bool => $i->outcome === ApprovalItem::HELD));
        $title = trans_choice(':name aprobó «:campaign»|:name aprobó :count campañas', count($items), ['name' => $name, 'count' => count($items), 'campaign' => self::name($first)]);
        $body = match (true) {
            count($held) === 1 && count($items) === 1 => __('No quedó programada: :why Arréglalo y prográmala; no hace falta pedirla otra vez.', ['why' => self::sentence((string) $held[0]->outcome_note)]),
            $held !== [] => trans_choice('«:campaign» no quedó programada: :why|:count no quedaron programadas. La primera, «:campaign»: :why', count($held), ['count' => count($held), 'campaign' => self::name($held[0]), 'why' => self::sentence((string) $held[0]->outcome_note)]),
            $first->outcome === ApprovalItem::NOTIFIED => trans_choice('Ya la puedes programar.|Ya las puedes programar.', count($items)),
            $first->outcome === ApprovalItem::WAITING_META => __('Sale sola cuando Meta apruebe el mensaje.'),
            count($items) > 1 => __('Salen solas en su fecha.'),
            $first->seen['when']['mode'] === 'now' => __('Ya empezó a salir.'),
            default => __('Sale sola: :date.', ['date' => mb_strtolower(mb_substr($date = SeenWords::date($first->seen), 0, 1)).mb_substr($date, 1)]),
        };
        self::tell($workspace, $first->request?->requested_by, 'campaign.approval_approved', $title, $body, self::path($held !== [] ? $held : $items), 'approved:'.implode(',', array_column($items, 'id')), $first);
    }

    public static function changes(Workspace $workspace, ApprovalItem $item): void
    {
        self::tell($workspace, $item->request?->requested_by, 'campaign.approval_changes', __(':name pidió un cambio en «:campaign»', ['name' => Approver::first($item->answered_name), 'campaign' => self::name($item)]),
            (string) $item->comment, self::path([$item]), 'changes:'.$item->id, $item);
    }

    /**
     * Llegó la hora y nadie respondió.
     *
     * @param  non-empty-list<ApprovalItem>  $items
     */
    public static function expired(Workspace $workspace, ApprovalRequest $request, array $items): void
    {
        $name = Approver::first($request->approver_name);
        $dated = $items[0]->seen['when']['mode'] !== 'now';
        $title = $dated ? trans_choice('No salió «:campaign»: :name no alcanzó a aprobarla|No salieron :count campañas: :name no alcanzó a aprobarlas', count($items), ['campaign' => self::name($items[0]), 'count' => count($items), 'name' => $name])
            : trans_choice('Se venció el enlace de «:campaign»: :name no respondió|Se venció el enlace de :count campañas: :name no respondió', count($items), ['campaign' => self::name($items[0]), 'count' => count($items), 'name' => $name]);
        self::tell($workspace, $request->requested_by, 'campaign.approval_expired', $title, $dated ? __('Pídela para otra fecha.') : __('Pídela otra vez.'), self::path($items, 'schedule'), 'expired:'.implode(',', array_column($items, 'id')), $items[0]);
    }

    /**
     * Lo que se iba a mandar ya no es lo que se aprobó.
     *
     * @param  bool  $stopped  estaba programada y no salió
     */
    public static function outdated(Workspace $workspace, Campaign $campaign, ApprovalItem $item, bool $stopped = false, ?string $exceptUserId = null): void
    {
        $to = $item->request?->requested_by;
        if ($to !== null && $to === $exceptUserId && ! $stopped) {
            return;
        }
        $people = $item->changed['grew']['people'] ?? null;
        $title = $stopped ? __('«:campaign» no salió y volvió a borrador', ['campaign' => $campaign->name]) : __('«:campaign» necesita aprobación otra vez', ['campaign' => $campaign->name]);
        $body = is_array($people) ? __(':name aprobó unas :before personas y ahora son unas :now. Pídele la aprobación otra vez.', ['name' => Approver::first($item->answered_name), 'before' => Money::number((int) $people[0]), 'now' => Money::number((int) $people[1])])
            : ApprovalGate::reason($workspace, $item);
        self::tell($workspace, $to, 'campaign.approval_outdated', $title, $body, self::path([$item]), 'outdated:'.$item->id.':'.now()->format('YmdHi'), $item);
    }

    private static function tell(Workspace $workspace, ?string $userId, string $kind, string $title, string $body, string $path, string $dedupe, ?ApprovalItem $item = null): void
    {
        TellRequester::dispatch($workspace->id, $userId, (new TeamNotice(kind: $kind, group: 'campaigns', title: mb_substr($title, 0, 190), body: mb_substr(SeenWords::sentence($body), 0, 300), path: $path, dedupe: 'approval:'.$dedupe,
            subjectType: $item !== null ? 'campaign' : null, subjectId: $item?->campaign_id, always: true))->toArray())->afterCommit();
    }

    /**
     * A dónde lleva: a esa campaña o, si son varias, a la lista.
     *
     * @param  non-empty-list<ApprovalItem>  $items
     */
    private static function path(array $items, string $step = 'review'): string
    {
        $campaign = count($items) === 1 ? $items[0]->campaign : null;

        return match (true) {
            $campaign === null => 'campanas',
            $campaign->isEditable() && $campaign->status === Campaign::DRAFT => 'campanas/'.$campaign->publicId().'/editar?paso='.$step,
            default => 'campanas/'.$campaign->publicId(),
        };
    }

    /** Quien la pidió la conoce por su nombre interno. */
    private static function name(ApprovalItem $item): string
    {
        return (string) ($item->campaign->name ?? $item->seen['title']);
    }

    private static function sentence(string $text): string
    {
        $text = trim($text);

        return $text === '' || preg_match('/[.!?…]$/u', $text) === 1 ? $text : $text.'.';
    }
}
