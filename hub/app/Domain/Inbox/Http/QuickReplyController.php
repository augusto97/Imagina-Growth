<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\RunQuickReplySteps;
use App\Domain\Inbox\Actions\SaveQuickReply;
use App\Domain\Inbox\Actions\UseQuickReply;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Respuestas rápidas de la bandeja: todos las usan; las administra `manageInbox`. Desde la 0.32.0 (C6) llevan datos del
 * contacto, un archivo (`POST|DELETE …/file`, en el disco privado) y la ubicación del local, y se usan en un chat con
 * `POST inbox/conversations/{id}/quick-replies/{qr}/use` (`UseQuickReply`, con la puerta del chat). Desde la 0.88.0, `steps`: lo que
 * se hace con el chat después («Y además», `QuickReplySteps`), y `does`: lo mismo en palabras, con lo que ya no se puede.
 */
final class QuickReplyController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly SaveQuickReply $save,
    ) {}

    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        $steps = new QuickReplySteps($this->workspace());

        return response()->json([
            'data' => QuickReply::query()->orderBy('shortcut')->get()->map(fn (QuickReply $r) => $this->present($r, $steps))->all(),
            'meta' => ['variables' => QuickReplyContent::VARIABLES, 'max_bytes' => InboxMedia::MAX_BYTES],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $this->validated($request);
        // Una respuesta nueva puede nacer con su archivo (multipart): así una que solo lleva el PDF se guarda de una vez.
        $request->validate(['file' => ['nullable', 'file', 'max:'.(int) (InboxMedia::MAX_BYTES / 1024)]], ['file.max' => __('El archivo pesa más de 16 MB.')]);
        $file = $request->file('file');
        $reply = $this->save->save($this->workspace(), null, $data, (string) $request->user()?->getAuthIdentifier(), $file instanceof UploadedFile ? $file : null);

        return response()->json($this->present($reply), 201);
    }

    public function update(Request $request, string $reply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = $this->find($reply);

        return response()->json($this->present($this->save->save($this->workspace(), $model, $this->validated($request, $model->id), (string) $request->user()?->getAuthIdentifier())));
    }

    public function destroy(string $reply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $this->save->delete($this->workspace(), $this->find($reply));

        return response()->json(['ok' => true]);
    }

    /** POST inbox/quick-replies/{qr}/file {file}: el archivo que sale con la respuesta. */
    public function attach(Request $request, string $reply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = $this->find($reply);
        $request->validate(['file' => ['required', 'file', 'max:'.(int) (InboxMedia::MAX_BYTES / 1024)]], ['file.max' => __('El archivo pesa más de 16 MB.')]);
        $file = $request->file('file');
        abort_if(! $file instanceof UploadedFile, 422);

        return response()->json($this->present($this->save->attach($this->workspace(), $model, $file)));
    }

    /** DELETE inbox/quick-replies/{qr}/file */
    public function detach(string $reply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');

        return response()->json($this->present($this->save->detach($this->workspace(), $this->find($reply))));
    }

    /** GET inbox/quick-replies/{qr}/file: ver el archivo (quien usa la bandeja). */
    public function file(string $reply): StreamedResponse
    {
        Gate::authorize('ws.useInbox');
        $model = $this->find($reply);
        $path = is_array($model->attachment) ? ($model->attachment['path'] ?? null) : null;
        abort_if(! is_string($path) || ! Storage::disk(InboxMedia::DISK)->exists($path), 404);

        return Storage::disk(InboxMedia::DISK)->response($path, (string) ($model->attachment['name'] ?? 'archivo'), [
            'Content-Type' => (string) ($model->attachment['mime'] ?? 'application/octet-stream'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ], 'inline');
    }

    /** POST inbox/conversations/{id}/quick-replies/{qr}/use: lo que llega al editor de ese chat. */
    public function use(Request $request, string $conversation, string $reply, InboxAccess $access, UseQuickReply $use): JsonResponse
    {
        $chat = $access->find($request, $conversation);
        try {
            $data = $use->handle($this->workspace(), $chat, $this->find($reply));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['body' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * POST inbox/conversations/{id}/quick-replies/{qr}/run {client_id}: la que no lleva mensaje se usa así, de una vez (0.88.0). Devuelve
     * `{steps: {done, missing, undo, gone}}`, lo mismo que un envío con pasos.
     */
    public function run(Request $request, string $conversation, string $reply, InboxAccess $access, RunQuickReplySteps $run): JsonResponse
    {
        $chat = $access->find($request, $conversation);
        $data = $request->validate(['client_id' => ['required', 'uuid']]);
        $model = $this->find($reply);
        if ($model->hasMessage()) {
            return response()->json(['message' => __('Esa respuesta ahora lleva un mensaje: vuelve a elegirla.')], 422);
        }
        try {
            $steps = $run->once($this->workspace(), $chat, $model->steps ?? [], $data['client_id'], InboxAccess::userId($request));
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('Todavía estamos en eso. Espera unos segundos y mira la lista.')], 409);
        }

        return response()->json(['steps' => $steps + ['gone' => ! $access->sees($request, $chat)]]);
    }

    /** @return array{shortcut: string, title: string, body: string, location: mixed, steps?: mixed} */
    private function validated(Request $request, ?string $ignore = null): array
    {
        if (is_string($request->input('steps'))) {
            // Con el archivo va en un formulario: los pasos llegan escritos en JSON.
            $request->merge(['steps' => json_decode((string) $request->input('steps'), true)]);
        }
        $data = $request->validate([
            'shortcut' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/',
                Rule::unique('quick_replies', 'shortcut')->where('workspace_id', $this->current->id())->ignore($ignore)],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['present', 'nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.name' => ['nullable', 'string', 'max:200'],
            'location.address' => ['nullable', 'string', 'max:200'],
            'steps' => ['sometimes', 'nullable', 'array', 'max:'.count(QuickReplySteps::TYPES)], // lo que lleva cada uno lo mira `QuickReplySteps`
        ], ['shortcut.regex' => __('El atajo solo lleva minúsculas, números, guiones o guion bajo.'), 'shortcut.unique' => __('Ya hay una respuesta con ese atajo.')]);

        return ['shortcut' => (string) $data['shortcut'], 'title' => (string) $data['title'], 'body' => (string) ($data['body'] ?? ''), 'location' => $data['location'] ?? null]
            + ($request->has('steps') ? ['steps' => $data['steps'] ?? null] : []);
    }

    private function find(string $publicId): QuickReply
    {
        $id = PrefixedId::decode(QuickReply::ID_PREFIX, $publicId);
        $reply = $id !== null ? QuickReply::query()->find($id) : null;
        abort_if($reply === null, 404);

        return $reply;
    }

    private function workspace(): Workspace
    {
        return $this->current->get();
    }

    /** @return array<string, mixed> */
    private function present(QuickReply $r, ?QuickReplySteps $steps = null): array
    {
        $file = is_array($r->attachment) ? $r->attachment : null;

        return [
            'id' => $r->publicId(), 'shortcut' => $r->shortcut, 'title' => $r->title, 'body' => $r->body,
            'attachment' => $file !== null ? ['name' => (string) ($file['name'] ?? 'archivo'), 'kind' => (string) ($file['kind'] ?? 'document'), 'size' => (int) ($file['size'] ?? 0)] : null,
            'location' => QuickReplyContent::location($r->location),
            'steps' => QuickReplySteps::present($r->steps), 'does' => ($steps ?? new QuickReplySteps($this->workspace()))->describe($r->steps),
        ];
    }
}
