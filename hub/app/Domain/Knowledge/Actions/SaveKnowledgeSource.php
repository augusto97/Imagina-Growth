<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\HelpPage\Support\FromChat;
use App\Domain\Knowledge\Jobs\ProcessKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgePhoto;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Altas, cambios, re-sincronización y borrado de las fuentes de la biblioteca. Toda fuente nueva o cambiada queda
 * `processing` y se lee en la cola (`ProcessKnowledgeSource`). Los archivos van al disco privado
 * (`knowledge/{espacio}/{fuente}.{ext}`), nunca a uno público. Los topes del plan los revisa el controlador antes
 * (`KnowledgeLimits`); el de palabras, la lectura.
 *
 * Un PDF o una foto se puede marcar para que el agente lo mande (0.87.0, `SendableFiles`): la marca, el «Cuándo» y el nombre se
 * guardan sin volver a leer el archivo, y quién lo dejó salir queda en el registro de actividad.
 *
 * `from_chat` (0.91.0): esto salió de un chat con un cliente. Alguien lo lee antes de que esté en la página de ayuda (`HelpPage\Support\FromChat`).
 *
 * @phpstan-type SourceInput array{title?: string|null, question?: string|null, body?: string|null, url?: string|null, sendable?: mixed, send_when?: string|null, send_name?: string|null, from_chat?: bool}
 */
final class SaveKnowledgeSource
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  SourceInput  $data
     *
     * @throws \InvalidArgumentException si la foto no sirve, con el mensaje para la persona
     */
    public function create(Workspace $workspace, string $kind, array $data, ?UploadedFile $file, ?string $userId): KnowledgeSource
    {
        $source = new KnowledgeSource(['workspace_id' => $workspace->id, 'kind' => $kind, 'status' => KnowledgeSource::STATUS_PROCESSING, 'created_by' => $userId]);
        $photo = $this->photo($source, $file);
        $this->fill($source, $data, $file, $photo);
        $source->save();
        if ($file !== null) {
            $this->storeFile($source, $file, $photo);
        }
        if ($source->sendable) {
            $this->shared($source, $userId);
        }
        $this->queue($source);

        return $source;
    }

    /**
     * @param  SourceInput  $data
     *
     * @throws \InvalidArgumentException si la foto no sirve, con el mensaje para la persona
     */
    public function update(KnowledgeSource $source, array $data, ?UploadedFile $file, ?string $userId = null): KnowledgeSource
    {
        $photo = $this->photo($source, $file);
        $this->fill($source, $data, $file, $photo);
        // Marcar un archivo o cambiar cuándo se manda no cambia lo que dice: no se vuelve a leer.
        $read = $source->kind !== 'file' || $file !== null || $source->isDirty(['title', 'body']);
        if ($read) {
            $source->status = KnowledgeSource::STATUS_PROCESSING;
            $source->error = null;
        }
        $marked = $source->isDirty('sendable');
        $source->save();
        if ($file !== null) {
            $this->storeFile($source, $file, $photo);
        }
        if ($marked) {
            $this->shared($source, $userId);
        }
        if ($read) {
            $this->queue($source);
        }

        return $source;
    }

    public function resync(KnowledgeSource $source): KnowledgeSource
    {
        $source->forceFill(['status' => KnowledgeSource::STATUS_PROCESSING, 'error' => null])->save();
        $this->queue($source);

        return $source;
    }

    public function delete(KnowledgeSource $source): void
    {
        $path = $source->file_path;
        DB::transaction(function () use ($source) {
            KnowledgeChunk::query()->where('workspace_id', $source->workspace_id)->where('source_id', $source->id)->delete();
            KnowledgeGap::query()->where('workspace_id', $source->workspace_id)->where('source_id', $source->id)->update(['source_id' => null]);
            $source->delete();
        });
        if ($path !== null) {
            Storage::disk(IndexKnowledgeSource::DISK)->delete($path);
        }
    }

    /**
     * La foto lista para guardar, si el archivo es una.
     *
     * @return array{bytes: string, ext: 'jpg'|'png', mime: string}|null
     */
    private function photo(KnowledgeSource $source, ?UploadedFile $file): ?array
    {
        return $source->kind === 'file' && $file !== null && KnowledgePhoto::is($file->getClientOriginalExtension()) ? KnowledgePhoto::read($file) : null;
    }

    /** Desde ahora le puede llegar a cualquier cliente, o ya no. */
    private function shared(KnowledgeSource $source, ?string $userId): void
    {
        $this->audit->handle($source->sendable ? 'agent.file_shared' : 'agent.file_unshared', $source, ['title' => $source->title], $source->workspace_id, null, $userId);
    }

    /**
     * @param  SourceInput  $data
     * @param  array{bytes: string, ext: 'jpg'|'png', mime: string}|null  $photo
     */
    private function fill(KnowledgeSource $source, array $data, ?UploadedFile $file, ?array $photo): void
    {
        $title = trim((string) ($data['title'] ?? ''));
        switch ($source->kind) {
            case 'faq':
                $question = trim((string) ($data['question'] ?? $source->question));
                $source->question = $question;
                $source->body = trim((string) ($data['body'] ?? $source->body));
                $source->title = mb_substr($title !== '' ? $title : $question, 0, 200);
                break;
            case 'text':
                $source->body = trim((string) ($data['body'] ?? $source->body));
                $source->title = mb_substr($title !== '' ? $title : ($source->title ?: __('Texto sin título')), 0, 200);
                break;
            case 'web':
                $url = trim((string) ($data['url'] ?? $source->url));
                if ($url !== $source->url) {
                    $source->content_hash = null;
                    // Sin título propio todavía (era la dirección de antes): lo pone la página nueva.
                    $source->title = $source->title === $source->url ? '' : $source->title;
                }
                $source->url = $url;
                $source->title = mb_substr($title !== '' ? $title : ($source->title ?: $url), 0, 200);
                break;
            case 'file':
                if ($file !== null) {
                    $name = $file->getClientOriginalName();
                    // Una foto se guarda en JPG o PNG, sea cual sea la que subieron.
                    $source->file_name = $photo !== null ? mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 190).'.'.$photo['ext'] : mb_substr($name, 0, 200);
                    $source->mime = $photo['mime'] ?? mb_substr((string) $file->getClientMimeType(), 0, 120);
                    $source->bytes = $photo !== null ? strlen($photo['bytes']) : (int) $file->getSize();
                    $source->content_hash = null;
                }
                // «Qué trae» (0.87.0) es de las fotos; de un PDF o un Word se lee.
                $source->body = $source->isPhoto() ? trim((string) ($data['body'] ?? $source->body)) : null;
                $source->title = mb_substr($title !== '' ? $title : ($source->title ?: ($source->isPhoto() ? KnowledgePhoto::title((string) $source->body) : '')
                    ?: (string) pathinfo((string) $source->file_name, PATHINFO_FILENAME)), 0, 200);
                $this->fillSending($source, $data);
                break;
        }
        if (in_array($source->kind, ['faq', 'text'], true)) {
            $source->bytes = strlen((string) $source->body) + strlen((string) $source->question);
        }
        if (($data['from_chat'] ?? false) === true) {
            FromChat::mark($source);
        }
    }

    /**
     * La marca, el «Cuándo» y el nombre con que llega (0.87.0): solo cambia lo que vino. Un tipo que no se puede mandar nunca queda
     * marcado (el controlador lo dice antes).
     *
     * @param  SourceInput  $data
     */
    private function fillSending(KnowledgeSource $source, array $data): void
    {
        if (array_key_exists('sendable', $data)) {
            $source->sendable = filter_var($data['sendable'], FILTER_VALIDATE_BOOL);
        }
        if (array_key_exists('send_when', $data)) {
            $source->send_when = trim((string) $data['send_when']) ?: null;
        }
        if (array_key_exists('send_name', $data)) {
            $source->send_name = SendableFiles::clean((string) $data['send_name']) ?: null;
        }
        $source->sendable = $source->sendable && SendableFiles::fits($source);
    }

    /** @param array{bytes: string, ext: 'jpg'|'png', mime: string}|null $photo */
    private function storeFile(KnowledgeSource $source, UploadedFile $file, ?array $photo): void
    {
        $ext = $photo['ext'] ?? strtolower($file->getClientOriginalExtension() ?: 'bin');
        $old = $source->file_path;
        $path = 'knowledge/'.$source->workspace_id.'/'.$source->id.'-'.substr(sha1((string) microtime(true)), 0, 8).'.'.$ext;
        $disk = Storage::disk(IndexKnowledgeSource::DISK);
        if (! ($photo !== null ? $disk->put($path, $photo['bytes']) : $disk->putFileAs(dirname($path), $file, basename($path)))) {
            throw new \RuntimeException('No se pudo guardar el archivo.');
        }
        $source->forceFill(['file_path' => $path])->save();
        if ($old !== null && $old !== $path) {
            Storage::disk(IndexKnowledgeSource::DISK)->delete($old);
        }
    }

    private function queue(KnowledgeSource $source): void
    {
        ProcessKnowledgeSource::dispatch($source->workspace_id, $source->id)->afterCommit();
    }
}
