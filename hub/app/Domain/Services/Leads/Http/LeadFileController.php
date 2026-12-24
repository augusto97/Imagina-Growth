<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Close\LeadFiles;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadFile;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Los archivos de una venta (0.92.0, `Close\LeadFiles`). Quien puede abrir el lead los ve, sube y borra; del chat se guarda lo que cada quien puede ver. */
final class LeadFileController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET leads/{lead}/files */
    public function index(Request $request, string $lead): JsonResponse
    {
        $l = $this->lead($request, $lead);
        $files = LeadFile::query()->where('lead_id', $l->id)->orderByDesc('created_at')->orderByDesc('id')->limit(LeadFiles::MAX)->get();
        $people = User::query()->whereIn('id', $files->pluck('added_by')->filter()->unique()->values()->all())->pluck('name', 'id');

        return response()->json(['files' => $files->map(fn (LeadFile $f) => [
            'id' => $f->publicId(), 'name' => $f->name, 'mime' => $f->mime, 'size' => $f->size, 'image' => LeadFiles::viewable($f), 'from' => $f->message_id !== null ? 'chat' : 'upload',
            'conversation' => $f->conversation_id !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $f->conversation_id) : null,
            'added_by' => $people->get((string) $f->added_by), 'at' => $f->created_at?->toIso8601String(),
        ])->values()->all(), 'limits' => LeadFiles::limits()]);
    }

    /** POST leads/{lead}/files {files: []} */
    public function store(Request $request, string $lead): JsonResponse
    {
        $l = $this->lead($request, $lead);
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:'.LeadFiles::AT_ONCE], 'files.*' => ['required', 'file']], [
            'files.max' => (string) __('Sube hasta :max archivos a la vez.', ['max' => LeadFiles::AT_ONCE]),
        ]);
        /** @var list<UploadedFile> $files */
        $files = array_values((array) $request->file('files'));
        $kept = LeadFiles::upload($l, $files, $this->userId($request));

        return response()->json(['saved' => count($kept['saved']), 'already' => $kept['already']], 201);
    }

    /** POST leads/files/from-chat {attachment}: «Guardar en el negocio» desde el chat, en la venta abierta de esa persona. */
    public function fromChat(Request $request, InboxQuery $inbox): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.useInbox');
        $file = MessageAttachment::findByPublicId((string) $request->validate(['attachment' => ['required', 'string', 'max:40']])['attachment']) ?? abort(404);
        $message = Message::query()->find($file->message_id);
        $seen = $message?->conversation_id !== null && $inbox->visible(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))->whereKey($message->conversation_id)->exists();
        abort_if($message === null || ! $seen, 404);
        $lead = $message->contact_id !== null ? UpdateLeadBrief::openLead($message->contact_id) : null;
        if ($lead === null || ! LeadController::canOpen($lead, $this->userId($request))) {
            abort(422, __('Esta persona no tiene una venta abierta donde guardarlo. Agrégala al embudo primero.'));
        }
        $kept = LeadFiles::fromChat($lead, $file, $message, $this->userId($request), $this->current->get()->timezone);

        return response()->json(['lead' => $lead->publicId(), 'already' => $kept['already'] > 0], $kept['saved'] === [] ? 200 : 201);
    }

    /** GET leads/files/{file}[?view=1] */
    public function show(Request $request, string $file): Response
    {
        return LeadFiles::response($this->file($request, $file), $request->boolean('view'));
    }

    /** DELETE leads/files/{file} */
    public function destroy(Request $request, string $file): JsonResponse
    {
        $f = $this->file($request, $file);
        $lead = Lead::query()->find($f->lead_id);
        LeadFiles::remove($f);
        $lead !== null && LeadActivity::log($lead, 'file_removed', $this->userId($request));

        return response()->json(['ok' => true]);
    }

    private function file(Request $request, string $publicId): LeadFile
    {
        Gate::authorize('ws.useLeads');
        $file = LeadFile::findByPublicId($publicId) ?? abort(404);
        $lead = Lead::query()->find($file->lead_id);
        abort_if($lead === null || ! LeadController::canOpen($lead, $this->userId($request)), 404);

        return $file;
    }

    private function lead(Request $request, string $publicId): Lead
    {
        Gate::authorize('ws.useLeads');
        $lead = Lead::findByPublicId($publicId) ?? abort(404);
        abort_unless(LeadController::canOpen($lead, $this->userId($request)), 404);

        return $lead;
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
