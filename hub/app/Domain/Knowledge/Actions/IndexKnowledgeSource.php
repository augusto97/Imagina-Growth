<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Actions;

use App\Domain\Knowledge\Data\ExtractedText;
use App\Domain\Knowledge\Extractors\DocxExtractor;
use App\Domain\Knowledge\Extractors\HtmlExtractor;
use App\Domain\Knowledge\Extractors\PdfExtractor;
use App\Domain\Knowledge\Extractors\TextExtractor;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeChunker;
use App\Domain\Knowledge\Support\KnowledgeFailure;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Knowledge\Support\PageChanges;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Lee una fuente y la deja buscable: extrae el texto según su tipo, lo parte en trozos (`KnowledgeChunker`), revisa el
 * tope de palabras del plan y **reemplaza** sus trozos en una transacción (re-sincronizar o editar nunca duplica).
 * Si no se puede leer, la fuente queda `failed` con el motivo; los trozos de la última lectura buena se conservan
 * (una página caída un rato no le borra lo que sabía al agente). Corre en `ProcessKnowledgeSource`.
 *
 * Con `$again` (0.78.0) la relee sola el programador, sin nadie mirando: si la página viene casi vacía (en mantenimiento)
 * se queda con lo de antes. Devuelve los precios y las políticas que cambiaron.
 */
final class IndexKnowledgeSource
{
    public const DISK = 'local';

    public function __construct(
        private readonly KnowledgeChunker $chunker,
        private readonly KnowledgeLimits $limits,
        private readonly WebFetcher $fetcher,
    ) {}

    /** Una relectura con menos de esta parte de las palabras de antes no reemplaza nada. */
    private const SHRUNK = 0.3;

    /** @return list<array{before: string|null, after: string|null}> lo que cambió, solo con `$again` */
    public function handle(KnowledgeSource $source, bool $again = false): array
    {
        $changes = [];
        $workspace = Workspace::query()->findOrFail($source->workspace_id);
        try {
            $doc = $this->extract($source);
            if ($doc->isEmpty()) {
                throw new KnowledgeFailure('empty');
            }
            if ($source->kind === 'web' && ($source->title === '' || $source->title === $source->url) && $doc->title !== null) {
                $source->title = mb_substr($doc->title, 0, 200);
            }
            $chunks = $this->chunker->chunk($doc, $source->kind === 'faq' ? (string) $source->question : $source->title);
            if ($chunks === []) {
                throw new KnowledgeFailure('empty');
            }
            $words = array_sum(array_column($chunks, 'words'));
            if (! $this->limits->fitsWords($workspace, $words, $source->id)) {
                throw new KnowledgeFailure('word_limit');
            }
            if ($again && $words < $source->words * self::SHRUNK) {
                throw new KnowledgeFailure('shrunk');
            }
            $hash = sha1((string) json_encode($chunks));
            if ($again && $hash !== $source->content_hash) {
                $old = $source->chunks()->orderBy('position')->get(['heading', 'text']);
                $changes = PageChanges::between(array_values($old->map(fn (KnowledgeChunk $c): string => $c->heading."\n".$c->text)->all()),
                    array_map(fn (array $c): string => $c['heading']."\n".$c['text'], $chunks));
            }
            DB::transaction(function () use ($source, $chunks, $words, $hash) {
                if ($hash !== $source->content_hash || ! $source->chunks()->exists()) {
                    KnowledgeChunk::query()->where('workspace_id', $source->workspace_id)->where('source_id', $source->id)->delete();
                    $now = now();
                    $rows = [];
                    foreach ($chunks as $i => $chunk) {
                        $rows[] = [
                            'workspace_id' => $source->workspace_id, 'source_id' => $source->id, 'position' => $i,
                            'heading' => $chunk['heading'] !== '' ? $chunk['heading'] : null, 'text' => $chunk['text'],
                            'search_text' => KnowledgeText::normalize($chunk['heading'].' '.$chunk['text']),
                            'tokens' => (int) ceil($chunk['words'] * 1.6), 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                    foreach (array_chunk($rows, 200) as $batch) {
                        KnowledgeChunk::query()->insert($batch);
                    }
                }
                $source->forceFill([
                    'status' => KnowledgeSource::STATUS_READY, 'error' => null, 'chunks_count' => count($chunks), 'words' => $words,
                    'content_hash' => $hash, 'synced_at' => now(),
                ])->save();
            });
        } catch (KnowledgeFailure $e) {
            $source->forceFill(['status' => KnowledgeSource::STATUS_FAILED, 'error' => $e->reason])->save();

            return [];
        }

        return $changes;
    }

    private function extract(KnowledgeSource $source): ExtractedText
    {
        return match ($source->kind) {
            'faq' => new ExtractedText(null, [['heading' => false, 'text' => trim((string) $source->body)]]),
            'text' => (new TextExtractor)->extract((string) $source->body),
            'file' => $this->file($source),
            'web' => $this->web($source),
            default => throw new KnowledgeFailure('unsupported_type'),
        };
    }

    private function file(KnowledgeSource $source): ExtractedText
    {
        $disk = Storage::disk(self::DISK);
        if ($source->file_path === null || ! $disk->exists($source->file_path)) {
            throw new KnowledgeFailure('file_missing');
        }
        $path = $disk->path($source->file_path);

        return match (strtolower(pathinfo((string) $source->file_name, PATHINFO_EXTENSION))) {
            'pdf' => (new PdfExtractor)->extract($path),
            'docx' => (new DocxExtractor)->extract($path),
            'txt', 'md', 'markdown' => (new TextExtractor)->extract((string) $disk->get($source->file_path)),
            default => throw new KnowledgeFailure('unsupported_type'),
        };
    }

    private function web(KnowledgeSource $source): ExtractedText
    {
        $page = $this->fetcher->get((string) $source->url);
        if ($page['type'] !== '' && ! str_contains($page['type'], 'html')) {
            throw new KnowledgeFailure('not_html');
        }

        return (new HtmlExtractor)->extract($page['body']);
    }
}
