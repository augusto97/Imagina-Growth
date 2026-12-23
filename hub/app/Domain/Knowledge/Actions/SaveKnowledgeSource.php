<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Knowledge\Jobs\ProcessKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Altas, cambios, re-sincronización y borrado de las fuentes de la biblioteca. Toda fuente nueva o cambiada queda
 * `processing` y se lee en la cola (`ProcessKnowledgeSource`). Los archivos van al disco privado
 * (`knowledge/{espacio}/{fuente}.{ext}`), nunca a uno público. Los topes del plan los revisa el controlador antes
 * (`KnowledgeLimits`); el de palabras, la lectura.
 */
final class SaveKnowledgeSource
{
    /**
     * @param  array{title?: string|null, question?: string|null, body?: string|null, url?: string|null}  $data
     */
    public function create(Workspace $workspace, string $kind, array $data, ?UploadedFile $file, ?string $userId): KnowledgeSource
    {
        $source = new KnowledgeSource(['workspace_id' => $workspace->id, 'kind' => $kind, 'status' => KnowledgeSource::STATUS_PROCESSING, 'created_by' => $userId]);
        $this->fill($source, $data, $file);
        $source->save();
        if ($file !== null) {
            $this->storeFile($source, $file);
        }
        $this->queue($source);

        return $source;
    }

    /**
     * @param  array{title?: string|null, question?: string|null, body?: string|null, url?: string|null}  $data
     */
    public function update(KnowledgeSource $source, array $data, ?UploadedFile $file): KnowledgeSource
    {
        $this->fill($source, $data, $file);
        $source->status = KnowledgeSource::STATUS_PROCESSING;
        $source->error = null;
        $source->save();
        if ($file !== null) {
            $this->storeFile($source, $file);
        }
        $this->queue($source);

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

    /** @param array{title?: string|null, question?: string|null, body?: string|null, url?: string|null} $data */
    private function fill(KnowledgeSource $source, array $data, ?UploadedFile $file): void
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
                    $source->file_name = mb_substr($file->getClientOriginalName(), 0, 200);
                    $source->mime = mb_substr((string) $file->getClientMimeType(), 0, 120);
                    $source->bytes = (int) $file->getSize();
                    $source->content_hash = null;
                }
                $source->title = mb_substr($title !== '' ? $title : ($source->title ?: (string) pathinfo((string) $source->file_name, PATHINFO_FILENAME)), 0, 200);
                break;
        }
        if (in_array($source->kind, ['faq', 'text'], true)) {
            $source->bytes = strlen((string) $source->body) + strlen((string) $source->question);
        }
    }

    private function storeFile(KnowledgeSource $source, UploadedFile $file): void
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $old = $source->file_path;
        $path = $file->storeAs('knowledge/'.$source->workspace_id, $source->id.'-'.substr(sha1((string) microtime(true)), 0, 8).'.'.$ext, IndexKnowledgeSource::DISK);
        if ($path === false) {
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
