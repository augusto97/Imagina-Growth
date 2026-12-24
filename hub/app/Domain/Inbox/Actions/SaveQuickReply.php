<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Crea, cambia y borra respuestas rápidas (0.32.0, revisión de módulos C6): el texto con datos del contacto (solo las
 * variables de `QuickReplyContent::ROOTS`, y que se pueda leer), la ubicación del local y el archivo (en el disco privado,
 * `InboxMedia::storeQuickReplyFile`; el de antes se borra al cambiarlo o quitarlo). Una respuesta lleva al menos texto,
 * archivo o ubicación o, desde la 0.88.0, algo que hacer con el chat («Y además», `QuickReplySteps`).
 */
final class SaveQuickReply
{
    public function __construct(private readonly QuickReplyContent $content) {}

    /**
     * Con `$file` (una respuesta nueva que nace con su archivo), el archivo se guarda primero y cuenta para «al menos
     * texto, archivo o ubicación»; si la respuesta no se guarda, se borra. Sin `steps` (una pestaña de antes de la 0.88.0), los pasos
     * que tenía se quedan.
     *
     * @param  array{shortcut: string, title: string, body: string, location: mixed, steps?: mixed}  $data
     *
     * @throws ValidationException
     */
    public function save(Workspace $workspace, ?QuickReply $reply, array $data, string $userId, ?UploadedFile $file = null): QuickReply
    {
        $body = trim($data['body']);
        $unknown = QuickReplyContent::unknown($body);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['body' => __('Estos datos no existen en una respuesta rápida: :vars. Usa los del contacto o los del negocio.', ['vars' => implode(', ', $unknown)])]);
        }
        try {
            $this->content->render($workspace, null, $body);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['body' => $e->getMessage()]);
        }
        $location = null;
        if ($data['location'] !== null) {
            $location = QuickReplyContent::location($data['location'])
                ?? throw ValidationException::withMessages(['location' => __('La ubicación no es válida: revisa la latitud y la longitud.')]);
        }
        $steps = array_key_exists('steps', $data) ? (new QuickReplySteps($workspace))->clean($data['steps']) : $reply?->steps;
        if ($body === '' && $location === null && $file === null && ! is_array($reply?->attachment) && ($steps ?? []) === []) {
            throw ValidationException::withMessages(['body' => __('Escribe el texto, o agrega un archivo, la ubicación o algo en «Y además».')]);
        }
        $stored = $file !== null ? $this->store($workspace, $file) : null;
        $old = $stored !== null ? $reply?->attachment : null;
        $reply ??= new QuickReply(['workspace_id' => $workspace->id, 'created_by' => $userId]);
        try {
            $reply->fill(['shortcut' => $data['shortcut'], 'title' => $data['title'], 'body' => $body, 'location' => $location, 'steps' => $steps]);
            if ($stored !== null) {
                $reply->forceFill(['attachment' => $stored]);
            }
            $reply->save();
        } catch (\Throwable $e) {
            InboxMedia::deleteQuickReplyFile($workspace->id, $stored);

            throw $e;
        }
        InboxMedia::deleteQuickReplyFile($workspace->id, $old);

        return $reply;
    }

    /** Pone (o cambia) el archivo de la respuesta. */
    public function attach(Workspace $workspace, QuickReply $reply, UploadedFile $file): QuickReply
    {
        $stored = $this->store($workspace, $file);
        $old = $reply->attachment;
        $reply->forceFill(['attachment' => $stored])->save();
        InboxMedia::deleteQuickReplyFile($workspace->id, $old);

        return $reply;
    }

    /**
     * @return array{path: string, name: string, kind: string, mime: string, size: int}
     *
     * @throws ValidationException
     */
    private function store(Workspace $workspace, UploadedFile $file): array
    {
        try {
            return InboxMedia::storeQuickReplyFile($workspace->id, $file);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
    }

    /** Quita el archivo (si la respuesta se queda sin nada, no se deja). */
    public function detach(Workspace $workspace, QuickReply $reply): QuickReply
    {
        if (trim($reply->body) === '' && $reply->location === null && ($reply->steps ?? []) === []) {
            throw ValidationException::withMessages(['file' => __('La respuesta se quedaría vacía: escribe un texto antes de quitar el archivo.')]);
        }
        $old = $reply->attachment;
        $reply->forceFill(['attachment' => null])->save();
        InboxMedia::deleteQuickReplyFile($workspace->id, $old);

        return $reply;
    }

    public function delete(Workspace $workspace, QuickReply $reply): void
    {
        $file = $reply->attachment;
        $reply->delete();
        InboxMedia::deleteQuickReplyFile($workspace->id, $file);
    }
}
