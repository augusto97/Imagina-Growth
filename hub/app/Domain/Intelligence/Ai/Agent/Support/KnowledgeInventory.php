<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Throwable;

/**
 * Todo lo que sabe el agente en una lista (0.14.0, inteligencia.md §6.11), para revisarlo junto: la ficha por partes,
 * las preguntas frecuentes, los textos, las reglas activas, las instrucciones y, de los documentos y las páginas, los
 * trozos que tocan los mismos temas que lo demás (los que traen cifras). Cada parte lleva su referencia (`ref`) y la
 * huella de su texto (`version`): una propuesta guarda las huellas y deja de aplicar si algo cambió.
 *
 * Lo que se puede cambiar desde una propuesta (`editable`): la ficha, las preguntas frecuentes, los textos cortos, las
 * reglas y las instrucciones. Los documentos y las páginas no: la propuesta dice qué actualizar.
 */
final class KnowledgeInventory
{
    /** Un texto de la biblioteca más largo que esto no se reescribe desde una propuesta (se podría recortar sin querer). */
    public const EDITABLE_TEXT_CHARS = 1500;

    private const MAX_FAQS = 150;

    private const MAX_TEXTS = 30;

    private const MAX_DOC_CHUNKS = 12;

    private const DOC_CHARS = 700;

    /**
     * @return list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>
     */
    public static function items(Workspace $workspace, bool $withDocs = true): array
    {
        $settings = AgentSettings::current($workspace->id);
        $items = [];
        foreach ($settings->profileTexts() as $key => $text) {
            $items[] = self::item('profile:'.$key, 'profile', PromptBuilder::PROFILE_LABELS[$key] ?? $key, null, $text, true);
        }
        $own = trim((string) ($settings->getAttribute('instructions') ?? ''));
        if ($own !== '') {
            $items[] = self::item('instructions', 'instructions', __('Instrucciones del negocio'), null, $own, true);
        }
        $faqs = KnowledgeSource::query()->where('workspace_id', $workspace->id)->where('kind', 'faq')->orderBy('id')->limit(self::MAX_FAQS)->get();
        foreach ($faqs as $s) {
            $items[] = self::item($s->publicId(), 'faq', (string) ($s->question ?? $s->title), (string) ($s->question ?? $s->title), (string) $s->body, true);
        }
        $texts = KnowledgeSource::query()->where('workspace_id', $workspace->id)->where('kind', 'text')->orderBy('id')->limit(self::MAX_TEXTS)->get();
        foreach ($texts as $s) {
            $body = (string) $s->body;
            $short = mb_strlen($body) <= self::EDITABLE_TEXT_CHARS;
            $items[] = self::item($s->publicId(), 'text', (string) $s->title, null, $short ? $body : mb_substr($body, 0, self::EDITABLE_TEXT_CHARS).' […]', $short, $body);
        }
        $lessons = AgentLesson::query()->where('workspace_id', $workspace->id)->where('status', 'active')->orderBy('id')
            ->limit((int) config('igr-ai.learning.max_active', 40))->get();
        foreach ($lessons as $l) {
            $items[] = self::item($l->publicId(), 'rule', $l->lesson, null, $l->lesson, true);
        }
        if ($withDocs) {
            array_push($items, ...self::relatedDocs($workspace, $items));
        }

        return $items;
    }

    /**
     * Las huellas de ahora de unas referencias (null si ya no existe). Para saber si una propuesta sigue aplicando.
     *
     * @param  list<string>  $refs
     * @return array<string, string|null>
     */
    public static function versions(Workspace $workspace, array $refs): array
    {
        $out = [];
        foreach ($refs as $ref) {
            $out[$ref] = self::find($workspace, $ref)['version'] ?? null;
        }

        return $out;
    }

    /**
     * Una parte por su referencia, como está ahora.
     *
     * @return array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}|null
     */
    public static function find(Workspace $workspace, string $ref): ?array
    {
        $settings = AgentSettings::current($workspace->id);
        if ($ref === 'instructions') {
            $own = trim((string) ($settings->getAttribute('instructions') ?? ''));

            return $own !== '' ? self::item('instructions', 'instructions', __('Instrucciones del negocio'), null, $own, true) : null;
        }
        if (str_starts_with($ref, 'profile:')) {
            $key = substr($ref, 8);
            $text = $settings->profileTexts()[$key] ?? null;

            return $text !== null ? self::item($ref, 'profile', PromptBuilder::PROFILE_LABELS[$key] ?? $key, null, $text, true) : null;
        }
        if (str_starts_with($ref, 'chk_')) {
            $chunk = KnowledgeChunk::query()->where('workspace_id', $workspace->id)->whereKey((int) substr($ref, 4))->first();
            $source = $chunk !== null ? KnowledgeSource::query()->whereKey($chunk->source_id)->first() : null;

            return $chunk !== null && $source !== null ? self::doc($chunk->id, $source, $chunk->heading, $chunk->text) : null;
        }
        if (str_starts_with($ref, KnowledgeSource::ID_PREFIX.'_')) {
            $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref);
            $s = $id !== null ? KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
            if ($s === null || ! in_array($s->kind, ['faq', 'text'], true)) {
                return null;
            }
            if ($s->kind === 'faq') {
                return self::item($ref, 'faq', (string) ($s->question ?? $s->title), (string) ($s->question ?? $s->title), (string) $s->body, true);
            }
            $body = (string) $s->body;
            $short = mb_strlen($body) <= self::EDITABLE_TEXT_CHARS;

            return self::item($ref, 'text', (string) $s->title, null, $short ? $body : mb_substr($body, 0, self::EDITABLE_TEXT_CHARS).' […]', $short, $body);
        }
        if (str_starts_with($ref, AgentLesson::ID_PREFIX.'_')) {
            $id = PrefixedId::decode(AgentLesson::ID_PREFIX, $ref);
            $l = $id !== null ? AgentLesson::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;

            return $l !== null && $l->status === 'active' ? self::item($ref, 'rule', $l->lesson, null, $l->lesson, true) : null;
        }

        return null;
    }

    /**
     * La huella de todo lo que sabe, barata (sin buscar en los documentos): cambia cuando cambia cualquier parte. Así la
     * revisión automática solo corre si hay algo nuevo que mirar.
     */
    public static function fingerprint(Workspace $workspace): string
    {
        $settings = AgentSettings::current($workspace->id);
        $parts = [json_encode($settings->profileTexts()), (string) ($settings->getAttribute('instructions') ?? '')];
        $sources = KnowledgeSource::query()->where('workspace_id', $workspace->id)->orderBy('id')
            ->get(['id', 'kind', 'question', 'body', 'content_hash']);
        foreach ($sources as $s) {
            $parts[] = $s->id.':'.($s->kind === 'faq' || $s->kind === 'text' ? sha1((string) $s->question."\n".(string) $s->body) : (string) $s->content_hash);
        }
        $lessons = AgentLesson::query()->where('workspace_id', $workspace->id)->where('status', 'active')->orderBy('id')->get(['id', 'lesson_hash']);
        foreach ($lessons as $l) {
            $parts[] = $l->id.':'.$l->lesson_hash;
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * Los trozos de documentos y páginas que hablan de lo mismo que las partes con cifras (precios, plazos, horarios):
     * ahí es donde suelen aparecer los choques.
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     * @return list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>
     */
    private static function relatedDocs(Workspace $workspace, array $items): array
    {
        $hasDocs = KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('kind', ['file', 'web'])->where('status', KnowledgeSource::STATUS_READY)->exists();
        if (! $hasDocs) {
            return [];
        }
        try {
            $retriever = app(KnowledgeRetriever::class);
        } catch (Throwable) {
            return [];
        }
        $chunkIds = [];
        foreach ($items as $item) {
            if (count($chunkIds) >= self::MAX_DOC_CHUNKS) {
                break;
            }
            if (preg_match('/\d/u', $item['text']) !== 1) {
                continue;
            }
            try {
                $hits = $retriever->search($workspace->id, mb_substr(($item['question'] ?? '').' '.$item['text'], 0, 300), 4);
            } catch (Throwable $e) {
                report($e);

                return [];
            }
            foreach ($hits as $hit) {
                if (in_array($hit->sourceKind, ['file', 'web'], true) && ! in_array($hit->chunkId, $chunkIds, true)) {
                    $chunkIds[] = $hit->chunkId;
                    break;
                }
            }
        }
        if ($chunkIds === []) {
            return [];
        }
        $chunks = KnowledgeChunk::query()->where('workspace_id', $workspace->id)->whereIn('id', $chunkIds)->get()->keyBy('id');
        $sources = KnowledgeSource::query()->whereIn('id', $chunks->pluck('source_id')->unique()->all())->get()->keyBy('id');
        $out = [];
        foreach ($chunkIds as $id) {
            $chunk = $chunks->get($id);
            $source = $chunk !== null ? $sources->get($chunk->source_id) : null;
            if ($chunk !== null && $source !== null) {
                $out[] = self::doc($chunk->id, $source, $chunk->heading, $chunk->text);
            }
        }

        return $out;
    }

    /** @return array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool} */
    private static function doc(int $chunkId, KnowledgeSource $source, ?string $heading, string $text): array
    {
        $label = trim((string) $source->title).($heading !== null && trim($heading) !== '' ? ' › '.trim($heading) : '');

        return self::item('chk_'.$chunkId, 'doc', $label, null, mb_substr($text, 0, self::DOC_CHARS), false, $text);
    }

    /** @return array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool} */
    private static function item(string $ref, string $type, string $label, ?string $question, string $text, bool $editable, ?string $full = null): array
    {
        return [
            'ref' => $ref, 'type' => $type, 'label' => mb_substr(trim($label), 0, 200), 'question' => $question, 'text' => $text,
            'version' => sha1($type."\n".($question ?? '')."\n".($full ?? $text)), 'editable' => $editable,
        ];
    }
}
