<?php

declare(strict_types=1);

namespace App\Domain\Cases\Queries;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CasePreview;
use App\Domain\Cases\Support\CaseRoute;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseWriter;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Outcomes\OutcomeFacts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Lo que necesita «Abrir un caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): los tipos con su fecha y **el mensaje que le va a llegar**, sus
 * pedidos y citas, lo último que escribió y sus fotos de esta vez, ya marcadas. No llama a la IA: `ai` dice si vale la pena preguntarle
 * (`CaseWriter`). También dice si ya tiene uno abierto, o uno que se respondió hace poco y se puede volver a abrir: es mejor seguir ese.
 *
 * **Desde cuándo se cuenta el plazo:** si lo último que escribió es de otro día, desde ese; la persona no pierde los días que tardamos en verlo.
 */
final class CaseNew
{
    /** Cuántos pedidos, citas y archivos se ofrecen. */
    private const RECENT = 8;

    private const FILES = 12;

    /** Lo mismo llega partido en varios mensajes: hasta cuántos, y con cuántos minutos entre uno y otro, son de lo que está contando. */
    private const RUN = 6;

    private const RUN_MINUTES = 30;

    /** Lo que se marca solo: una foto o un PDF. Una nota de voz se puede agregar, pero casi siempre ya está contada en «Qué pasó». */
    private const CHOSEN = CaseFiles::TYPES;

    public function __construct(private readonly CaseList $cases, private readonly CaseMessenger $messenger, private readonly CasePreview $preview, private readonly CaseWriter $writer) {}

    /** @return array<string, mixed> */
    public function for(Workspace $ws, Contact $contact, ?Conversation $chat, string $userId, bool $seesAll): array
    {
        $said = $chat !== null ? self::said($chat) : collect();
        $last = $said->first()?->created_at;
        $saidAt = $last !== null && CaseDeadline::local($ws, $last)->lt(CaseDeadline::local($ws, now())->startOfDay()) ? CaseDeadline::local($ws, $last) : null;
        $route = $this->messenger->route($ws, self::draft($ws, $contact, $chat), $userId);
        [$owner, $team] = CaseDesk::receives($ws, $chat, $userId);
        [$orders, $appointments] = self::about($contact);
        $others = SupportCase::query()->where('contact_id', $contact->id)->where(fn ($q) => $q->whereIn('status', SupportCase::OPEN)
            ->orWhere(fn ($x) => $x->where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(CaseDesk::REOPEN_DAYS + 1))))->orderByDesc('number')->limit(self::RECENT)->get();

        return [
            'contact' => ['id' => $contact->publicId(), 'name' => $contact->displayName(), 'phone' => ContactAccess::phone(is_string($contact->phone) ? $contact->phone : null)],
            'conversation_id' => $chat?->publicId(), 'number' => CaseDesk::next(),
            'kinds' => $this->kinds($ws, $contact, $chat, $route, $saidAt), 'said_at' => $saidAt?->format('Y-m-d\TH:i'), 'route' => CaseDetail::route($ws, $route),
            'text' => self::words($said), 'ai' => $chat !== null && $this->writer->reads($ws, $chat),
            'files' => self::files($said), 'limits' => CaseFiles::limits(), 'orders' => $orders, 'appointments' => $appointments,
            'open' => $this->cases->brief($ws, array_values($others->filter(fn (SupportCase $c): bool => $c->isOpen())->all()), $userId, $seesAll),
            'solved' => $this->cases->brief($ws, array_values($others->filter(fn (SupportCase $c): bool => CaseDeadline::reopenUntil($ws, $c)?->isFuture() === true)->all()), $userId, $seesAll),
            'owner' => $owner !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $owner), 'name' => User::query()->whereKey($owner)->value('name')] : null,
            'team' => $team !== null ? ['id' => PrefixedId::encode(InboxTeam::ID_PREFIX, $team), 'name' => InboxTeam::query()->whereKey($team)->value('name')] : null,
        ];
    }

    /**
     * Los tipos con su fecha y su mensaje, si lo dijo ese día.
     *
     * @return array{kinds: list<array{key: string, days: int, due_on: string, message: string}>, route: array<string, mixed>}
     */
    public function dates(Workspace $ws, Contact $contact, ?Conversation $chat, ?CarbonImmutable $received, string $userId): array
    {
        $route = $this->messenger->route($ws, self::draft($ws, $contact, $chat), $userId);

        return ['kinds' => $this->kinds($ws, $contact, $chat, $route, $received), 'route' => CaseDetail::route($ws, $route)];
    }

    /** @return list<array{key: string, days: int, due_on: string, message: string}> */
    private function kinds(Workspace $ws, Contact $contact, ?Conversation $chat, CaseRoute $route, ?CarbonImmutable $received): array
    {
        $case = self::draft($ws, $contact, $chat);
        $case->received_at = ($received ?? CarbonImmutable::now())->utc();
        $event = new SupportCaseEvent(['kind' => 'opened']);
        $byDays = [];
        $out = [];
        foreach (CaseSettings::for($ws)['kinds'] as $key => ['on' => $on, 'days' => $days]) {
            if (! $on) {
                continue;
            }
            if (! isset($byDays[$days])) {
                $case->due_at = CaseDeadline::due($ws, $case->received_at, $days);
                $byDays[$days] = ['due_on' => CaseDeadline::local($ws, $case->due_at)->toDateString(), 'message' => $this->preview->text($ws, $case, $event, $route)];
            }
            $out[] = ['key' => $key, 'days' => $days] + $byDays[$days];
        }

        return $out;
    }

    /** El que se abriría, sin guardar: para saber por dónde le llega y cómo queda el mensaje. */
    private static function draft(Workspace $ws, Contact $contact, ?Conversation $chat): SupportCase
    {
        return (new SupportCase(['workspace_id' => $ws->id, 'number' => CaseDesk::next(), 'contact_id' => $contact->id, 'conversation_id' => $chat?->id, 'known' => true]))
            ->forceFill(['id' => strtolower((string) Str::ulid())]);
    }

    /** @return Collection<int, Message> lo que mandó el cliente esta vez, lo último primero */
    private static function said(Conversation $chat): Collection
    {
        return Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->where('created_at', '>=', OutcomeFacts::since($chat))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(60)->get();
    }

    /**
     * Lo último que escribió, con lo que escribió justo antes; sin los que son solo un saludo, si hay algo más.
     *
     * @param  Collection<int, Message>  $said
     */
    private static function words(Collection $said): ?string
    {
        $run = [];
        $last = null;
        foreach ($said as $message) {
            $text = SharedContent::words((array) $message->payload);
            if ($run !== [] && (count($run) === self::RUN || $last === null || $message->created_at === null || $message->created_at->diffInMinutes($last, true) > self::RUN_MINUTES)) {
                break;
            }
            if ($text !== '') {
                array_unshift($run, $text);
            }
            $last = $message->created_at;
        }
        $run = array_filter($run, fn (string $text): bool => ! SupportCase::greets($text)) ?: $run;

        return $run === [] ? null : mb_substr(implode("\n", $run), 0, CaseDesk::MAX_TEXT);
    }

    /**
     * @param  Collection<int, Message>  $said
     * @return list<array{id: string, kind: string, mime: string|null, name: string|null, size: int|null, at: string|null, chosen: bool}>
     */
    private static function files(Collection $said): array
    {
        $messages = $said->keyBy('id')->all();
        $at = fn (MessageAttachment $a) => ($messages[$a->message_id] ?? null)?->created_at;
        $rows = MessageAttachment::query()->whereIn('message_id', array_keys($messages))->whereNotNull('disk_path')->where('kind', '!=', 'sticker')->get()
            ->filter(fn (MessageAttachment $a): bool => InboxMedia::storable($a->mime))->sortByDesc(fn (MessageAttachment $a): string => $at($a)?->getTimestamp().$a->id)->take(self::FILES)->values();
        $chosen = $rows->filter(fn (MessageAttachment $a): bool => in_array(InboxMedia::bare($a->mime), self::CHOSEN, true))->take(CaseFiles::MAX)->pluck('id')->all();

        return array_values($rows->reverse()->map(fn (MessageAttachment $a): array => [
            'id' => $a->publicId(), 'kind' => $a->kind, 'mime' => $a->mime, 'name' => is_string($name = ((array) (($messages[$a->message_id] ?? null)?->payload['media'] ?? []))['filename'] ?? null) && $name !== '' ? $name : null,
            'size' => $a->getAttribute('size') !== null ? (int) $a->getAttribute('size') : null, 'at' => $at($a)?->toIso8601String(), 'chosen' => in_array($a->id, $chosen, true),
        ])->all());
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} sus pedidos y sus citas, lo más reciente primero */
    public static function about(Contact $contact): array
    {
        $ids = ExportContactData::contactIds($contact);
        $orders = Order::query()->whereIn('contact_id', $ids)->where('status', '<>', 'trash')->latest('created_at')->limit(self::RECENT)->get();
        $appointments = Appointment::query()->whereIn('contact_id', $ids)->latest('starts_at')->limit(self::RECENT)->get();
        $services = $appointments->isEmpty() ? [] : BookingService::query()->whereIn('id', $appointments->pluck('service_id')->unique()->all())->pluck('name', 'id')->all();

        return [
            array_values($orders->map(CaseDetail::order(...))->all()),
            array_values($appointments->map(fn (Appointment $a): array => CaseDetail::appointment($a, (string) ($services[$a->service_id] ?? '')))->all()),
        ];
    }
}
