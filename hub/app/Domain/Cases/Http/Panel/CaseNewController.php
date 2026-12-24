<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Queries\CaseDetail;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Queries\CaseNew;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseWriter;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Abrir un caso» desde un chat, un perfil o la lista (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3). De un chat, quien lo lleva; de una persona,
 * quien la puede ver. `client_id` es de la ventana: dos toques, o una red que se cae y se reintenta, son el mismo caso.
 */
final class CaseNewController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxAccess $access, private readonly CaseNew $new) {}

    /** GET cases/new {conversation | contact} */
    public function show(Request $request): JsonResponse
    {
        [$contact, $chat] = $this->who($request);

        return response()->json(['data' => $this->new->for($this->current->get(), $contact, $chat, InboxAccess::userId($request), InboxAccess::seesAll())]);
    }

    /** GET cases/new/dates {conversation | contact, received?}: las fechas y el mensaje si lo dijo otro día */
    public function dates(Request $request): JsonResponse
    {
        [$contact, $chat] = $this->who($request);
        $data = $request->validate(['received' => ['nullable', 'date_format:Y-m-d\TH:i']]);

        return response()->json(['data' => $this->new->dates($this->current->get(), $contact, $chat, $this->received($data['received'] ?? null), InboxAccess::userId($request))]);
    }

    /** POST cases/new/ai {conversation}: lo que propone la IA; null si no pudo */
    public function ai(Request $request, CaseWriter $writer): JsonResponse
    {
        [$contact, $chat] = $this->who($request);

        return response()->json(['data' => $chat !== null ? $writer->intake($this->current->get(), $chat, $contact) : null]);
    }

    /**
     * POST cases {conversation | contact, kind, what, subject?, order?, appointment?, reference?, received?, owner?, team?, parent?, tell?,
     * attachments[]?: att_… del chat, files[]?, client_id}
     */
    public function store(Request $request, CaseDesk $desk, CaseList $cases, CaseDetail $detail): JsonResponse
    {
        [$contact, $chat] = $this->who($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(SupportCase::KINDS)], 'what' => ['nullable', 'string', 'max:'.CaseDesk::MAX_TEXT], 'subject' => ['nullable', 'string', 'max:'.CaseDesk::MAX_SUBJECT],
            'order' => ['nullable', 'string', 'max:40'], 'appointment' => ['nullable', 'string', 'max:40'], 'reference' => ['nullable', 'string', 'max:60'], 'received' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'owner' => ['nullable', 'string', 'max:40'], 'team' => ['nullable', 'string', 'max:40'], 'parent' => ['nullable', 'string', 'max:40'], 'tell' => ['sometimes', 'boolean'],
            'attachments' => ['sometimes', 'array', 'max:20'], 'attachments.*' => ['string', 'max:40'], 'files' => ['sometimes', 'array'], 'files.*' => ['file'], 'client_id' => ['required', 'string', 'max:64'],
        ]);
        [$me, $all] = [InboxAccess::userId($request), InboxAccess::seesAll()];
        $about = CaseStepController::about($contact, $data['order'] ?? null, $data['appointment'] ?? null);
        try {
            $case = $desk->open(new CaseInput(
                kind: $data['kind'], what: (string) ($data['what'] ?? ''), contact: $contact, subject: $data['subject'] ?? null, chat: $chat,
                orderId: $about['order_id'], appointmentId: $about['appointment_id'], reference: $data['reference'] ?? null,
                parentId: isset($data['parent']) ? $cases->find($data['parent'], $me, $all)?->id : null,
                ownerId: CaseStepController::id(User::ID_PREFIX, $data['owner'] ?? null), teamId: CaseStepController::id(InboxTeam::ID_PREFIX, $data['team'] ?? null),
                receivedAt: $this->received($data['received'] ?? null), tell: $request->boolean('tell', true),
                files: [...self::fromChat($chat, array_values($data['attachments'] ?? [])), ...CaseStepController::files($request)],
            ), $chat !== null ? 'chat' : 'team', $me, $data['client_id']);
        } catch (CaseRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }

        return response()->json(['data' => $detail->for($this->current->get(), $case->refresh(), $me, $all)], 201);
    }

    /** GET cases/for?contact=ct_…: los casos de una persona, para su perfil. Los que lleva otra persona, sin abrirlos */
    public function of(Request $request, CaseList $cases): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $contact = ContactAccess::find((string) $request->string('contact'));
        $rows = SupportCase::query()->whereIn('contact_id', ExportContactData::contactIds($contact))->orderByDesc('number')->limit(20)->get()->all();

        return response()->json(['data' => $cases->brief($this->current->get(), array_values($rows), InboxAccess::userId($request), InboxAccess::seesAll())]);
    }

    /**
     * De quién es: del chat que lleva o de la persona que puede ver.
     *
     * @return array{0: Contact, 1: Conversation|null}
     */
    private function who(Request $request): array
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['conversation' => ['required_without:contact', 'nullable', 'string', 'max:40'], 'contact' => ['required_without:conversation', 'nullable', 'string', 'max:40']]);
        if (! isset($data['conversation'])) {
            return [ContactAccess::find((string) $data['contact']), null];
        }
        $chat = $this->access->find($request, $data['conversation']);

        return [Contact::query()->find($chat->contact_id) ?? abort(404), $chat];
    }

    /** Cuándo lo dijo, en la hora del negocio. */
    private function received(?string $local): ?CarbonImmutable
    {
        $at = $local !== null ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $local, CaseDeadline::zone($this->current->get())) : null;

        return $at instanceof CarbonImmutable ? $at->utc() : null;
    }

    /**
     * Las fotos que ya están en ese chat.
     *
     * @param  list<string>  $ids
     * @return list<MessageAttachment>
     */
    private static function fromChat(?Conversation $chat, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $wanted = array_map(fn (string $id): string => PrefixedId::decode(MessageAttachment::ID_PREFIX, $id) ?? '-', $ids);
        $rows = $chat === null ? collect() : MessageAttachment::query()->whereIn('id', $wanted)->whereNotNull('disk_path')
            ->whereIn('message_id', Message::query()->select('id')->where('conversation_id', $chat->id))->get()->keyBy('id');
        $found = array_values(array_filter(array_map(fn (string $id): ?MessageAttachment => $rows->get($id), $wanted)));
        if (count($found) !== count(array_unique($wanted))) {
            throw ValidationException::withMessages(['attachments' => __('Uno de los archivos ya no está en el chat. Quítalo y vuelve a intentarlo.')]);
        }

        return $found;
    }
}
