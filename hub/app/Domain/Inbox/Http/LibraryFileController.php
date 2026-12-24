<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * El «@» del editor (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): los archivos de la biblioteca que el negocio marcó para
 * mandar. Al elegir uno queda adjunto en ese chat (sale por `SendInboxMessage`, como cualquier otro); en un canal que no recibe
 * archivos llega el texto con su enlace.
 */
final class LibraryFileController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly DriverRegistry $drivers) {}

    /** GET inbox/library-files */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => array_map(fn (SendableFile $f): array => [
            'id' => $f->id, 'label' => $f->label, 'name' => $f->name, 'kind' => $f->kind, 'size' => $f->size, 'when' => $f->when,
        ], SendableFiles::all($this->current->id()))]);
    }

    /**
     * POST inbox/conversations/{id}/library-files/{kns}/use: lo que llega al editor de ese chat, el adjunto listo o el texto con el
     * enlace. Con `link`, siempre el enlace (pasadas 24 h, en Messenger e Instagram el editor solo deja escribir).
     */
    public function use(Request $request, string $conversation, string $source, InboxAccess $access): JsonResponse
    {
        $chat = $access->open($request, $conversation);
        $file = SendableFiles::find($chat->workspace_id, $source);
        $account = ChannelAccount::query()->find($chat->channel_account_id);
        $sends = $file !== null && $account !== null && ! $request->boolean('link') && $this->drivers->capabilitiesOf($account)->sends($file->kind);
        $upload = $sends ? InboxMedia::stageLibraryFile($chat->id, $file) : null;
        if ($file === null || ($sends && $upload === null)) {
            $message = __('Ese archivo ya no está para mandar. Elige otro o márcalo en la biblioteca del agente.');

            return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
        }

        return response()->json(['data' => ['text' => $upload === null ? SendableFiles::text($file) : '', 'upload' => $upload]]);
    }
}
