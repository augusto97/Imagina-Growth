<?php

declare(strict_types=1);

namespace App\Domain\Cases\Queries;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Http\Public\CasePage;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseRoute;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Un caso completo, para atenderlo a un lado (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): lo de la lista y, además, qué pasó, sus archivos, sus
 * pasos, su historia y **por dónde le va a llegar** al cliente lo que se le escriba. Quien llama ya comprobó que esa persona lo puede ver.
 *
 * `version` es el último paso de la historia: lo que manda después quien lo cambia (`CaseDesk::since`), para no pisar a nadie.
 */
final class CaseDetail
{
    public function __construct(private readonly CaseList $list, private readonly CaseMessenger $messenger, private readonly InboxQuery $inbox) {}

    /** @return array<string, mixed> */
    public function for(Workspace $ws, SupportCase $case, string $userId, bool $seesAll): array
    {
        $events = $case->events()->get();
        $files = $case->files()->get();
        $names = $this->names($case, $events, $files);
        $contact = $case->contact_id !== null ? Contact::query()->find($case->contact_id) : null;
        $history = $this->history($events, $files, $names, $userId);
        $sender = $case->sender;

        return $this->list->present($ws, [$case])[0] + [
            // `theirs`: lo escribió la persona y no se cambia. `reads`: lo lee en la página de su caso.
            'subject' => $case->subject, 'what' => $case->what, 'theirs' => $case->created_via === 'form', 'reads' => CasePage::theirs($case, $events->firstWhere('kind', 'opened')), 'by' => $names[$case->created_by ?? ''] ?? null,
            // Lo que alguien escribió en la página pública: nadie comprobó que sea esa persona.
            'known' => $case->known,
            'sender' => $sender === null ? null : ['name' => $sender['name'] ?? null, 'email' => ContactAccess::email($sender['email'] ?? null), 'phone' => ContactAccess::phone($sender['phone'] ?? null)],
            'email' => $contact !== null && is_string($contact->email) ? ContactAccess::email($contact->email) : null,
            'days' => $case->days, 'first_due_on' => $case->first_due_at !== null ? CaseDeadline::local($ws, $case->first_due_at)->toDateString() : null,
            'checklist' => array_map(fn (array $step): array => ['by' => $names[$step['by'] ?? ''] ?? null] + $step, $case->steps ?? []),
            'answer' => $case->answer, 'cancel_reason' => $case->cancel_reason, 'cancelled_at' => $case->cancelled_at?->toIso8601String(),
            'reopen_until' => ($until = CaseDeadline::reopenUntil($ws, $case)) !== null && $until->isFuture() ? CaseDeadline::local($ws, $until)->toDateString() : null,
            'about' => $this->about($ws, $case),
            'reference' => $case->reference,
            'parent' => $case->parent_id !== null ? $this->link(SupportCase::query()->find($case->parent_id), $userId, $seesAll) : null,
            'next' => SupportCase::query()->where('parent_id', $case->id)->orderBy('number')->limit(5)->get()->map(fn (SupportCase $c): ?array => $this->link($c, $userId, $seesAll))->filter()->values()->all(),
            'conversation_id' => $this->chat($case, $userId, $seesAll),
            'history' => $history, 'version' => $history !== [] ? $history[array_key_last($history)]['id'] : null, 'news_at' => $case->news_at?->toIso8601String(),
            'route' => $contact !== null && $case->status !== 'cancelled' ? self::route($ws, $this->messenger->route($ws, $case, $userId)) : null,
            'link' => $contact !== null ? CaseLink::url($ws, $case) : null,
            'policy' => AgentSettings::current($ws->id)->profileTexts()['returns'] ?? null, 'limits' => CaseFiles::limits(),
        ];
    }

    /**
     * Por dónde se le escribe, para decirlo antes de mandarlo.
     *
     * @return array{via: string, channel: string|null, account: string|null, away: bool, missing: list<string>, to: string|null}
     */
    public static function route(Workspace $ws, CaseRoute $route): array
    {
        $channel = $route->account?->channel;

        return [
            'via' => $route->via, 'channel' => $channel?->value, 'account' => $route->account !== null && $channel !== Channel::Email ? (string) $route->account->display_name : null,
            // Estaba en la página del negocio y ya se fue: lo ve cuando vuelva.
            'away' => $route->chat !== null && $channel === Channel::Web && ! WebChatPresence::visitor($ws->id, $route->chat->id)['online'],
            'missing' => $route->missing, 'to' => ContactAccess::email($route->to),
        ];
    }

    /**
     * De qué pedido o de qué cita habla.
     *
     * @return array<string, mixed>|null
     */
    private function about(Workspace $ws, SupportCase $case): ?array
    {
        if ($case->order_id !== null && ($order = Order::query()->find($case->order_id)) !== null) {
            return self::order($order);
        }
        $appointment = $case->appointment_id !== null ? Appointment::query()->find($case->appointment_id) : null;

        return $appointment !== null ? self::appointment($appointment, (string) BookingService::query()->whereKey($appointment->service_id)->value('name')) : null;
    }

    /** @return array<string, mixed> */
    public static function order(Order $order): array
    {
        return ['type' => 'order', 'id' => $order->publicId(), 'number' => (string) $order->getAttribute('number'), 'status' => $order->status, 'total' => (string) $order->total,
            'currency' => (string) $order->getAttribute('currency'), 'at' => $order->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public static function appointment(Appointment $appointment, string $service): array
    {
        return ['type' => 'appointment', 'id' => $appointment->publicId(), 'service' => $service, 'status' => $appointment->status, 'at' => $appointment->starts_at->toIso8601String()];
    }

    /**
     * Otro caso de la misma persona: su número y, si quien pregunta lo puede ver, cómo abrirlo.
     *
     * @return array{id: string|null, number: int}|null
     */
    private function link(?SupportCase $case, string $userId, bool $seesAll): ?array
    {
        return $case === null ? null : ['id' => $this->list->visible($userId, $seesAll)->whereKey($case->id)->exists() ? $case->publicId() : null, 'number' => $case->number];
    }

    /** El chat que puede abrir quien pregunta: el del caso o, si no lo ve, el último de esa persona. */
    private function chat(SupportCase $case, string $userId, bool $seesAll): ?string
    {
        $chat = $this->inbox->visible(Conversation::query()->where(fn ($q) => $q->where('id', $case->conversation_id ?? '')->orWhere('contact_id', $case->contact_id ?? '')), $userId, $seesAll)
            ->orderByRaw('id = ? DESC', [$case->conversation_id ?? ''])->orderByDesc('last_message_at')->first();

        return $chat?->publicId();
    }

    /**
     * @param  Collection<int, SupportCaseEvent>  $events
     * @param  Collection<int, SupportCaseFile>  $files
     * @param  array<string, string>  $names
     * @return list<array<string, mixed>>
     */
    private function history(Collection $events, Collection $files, array $names, string $userId): array
    {
        $sent = $events->pluck('message_id')->filter()->unique()->values()->all();
        $messages = $sent === [] ? collect() : Message::query()->whereIn('id', $sent)->get()->keyBy('id');
        $by = $files->groupBy('event_id');

        return array_values($events->map(function (SupportCaseEvent $e) use ($by, $names, $messages, $userId): array {
            $data = $e->data ?? [];

            return [
                'id' => $e->publicId(), 'kind' => $e->kind, 'actor' => $e->actor, 'by' => $names[$e->user_id ?? ''] ?? null, 'mine' => $e->user_id === $userId, 'visible' => $e->visible,
                'at' => $e->created_at?->toIso8601String(), 'body' => $e->body,
                'files' => ($by->get($e->id) ?? collect())->map(fn (SupportCaseFile $f): array => ['id' => $f->publicId(), 'name' => $f->name, 'mime' => $f->mime, 'size' => $f->size, 'image' => $f->isImage(), 'theirs' => $f->actor === 'customer'])->values()->all(),
                'sent' => self::sent($e, $messages->get($e->message_id ?? '')),
            ] + match ($e->kind) {
                'assigned' => ['from' => ['owner' => $names[$data['from_owner'] ?? ''] ?? null, 'team' => $names[$data['from_team'] ?? ''] ?? null], 'to' => ['owner' => $names[$data['owner'] ?? ''] ?? null, 'team' => $names[$data['team'] ?? ''] ?? null]],
                'edited' => ['fields' => array_values((array) ($data['fields'] ?? [])), 'kinds' => isset($data['from'], $data['to']) ? [(string) $data['from'], (string) $data['to']] : null],
                'waiting' => ['on' => $data['on'] ?? null, 'check_on' => $data['check_on'] ?? null],
                'extended' => ['from' => $data['from'] ?? null, 'until' => $data['until'] ?? null],
                'step' => ['done' => (bool) ($data['done'] ?? true)],
                'resolved' => ['on_time' => $data['on_time'] ?? null, 'took' => $data['days'] ?? null],
                'rated' => ['rating' => $data['rating'] ?? null],
                default => [],
            };
        })->all());
    }

    /**
     * Por dónde le salió al cliente y si le llegó; null si no había nada que mandarle.
     *
     * @return array{via: string, state: 'waiting'|'page'|'sent'|'delivered'|'read'|'failed', problem: string|null}|null
     */
    private static function sent(SupportCaseEvent $event, ?Message $message): ?array
    {
        if ($event->sent_by === null) {
            return null;
        }
        $failed = $message !== null && in_array($message->status, Undelivered::STATUSES, true);

        return ['via' => $event->sent_by, 'state' => match (true) {
            $event->sent_by === SupportCaseEvent::PENDING => 'waiting',
            $event->sent_by === 'page' => 'page',
            $failed => 'failed',
            $message !== null && in_array($message->status, ['delivered', 'read'], true) => $message->status,
            default => 'sent',
        }, 'problem' => $failed ? DeliveryProblem::of($message)['text'] : null];
    }

    /**
     * Los nombres de las personas y los equipos que salen en la historia, en una consulta cada uno.
     *
     * @param  Collection<int, SupportCaseEvent>  $events
     * @param  Collection<int, SupportCaseFile>  $files
     * @return array<string, string>
     */
    private function names(SupportCase $case, Collection $events, Collection $files): array
    {
        $changes = $events->where('kind', 'assigned')->map(fn (SupportCaseEvent $e): array => $e->data ?? []);
        $users = $events->pluck('user_id')->merge($files->pluck('user_id'))->merge($changes->pluck('owner'))->merge($changes->pluck('from_owner'))->merge(array_column($case->steps ?? [], 'by'))->push($case->created_by);
        $teams = $changes->pluck('team')->merge($changes->pluck('from_team'))->filter()->unique();

        return User::query()->whereIn('id', $users->filter()->unique()->values()->all())->pluck('name', 'id')->all()
            + ($teams->isEmpty() ? [] : InboxTeam::query()->whereIn('id', $teams->values()->all())->pluck('name', 'id')->all());
    }
}
