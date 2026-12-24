<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Deshacer» de lo que aplica `ApplyKnowledgeChanges` (0.87.0, inteligencia.md §6.25): lo que sabe el agente vuelve a como estaba.
 *
 * **Todo o nada:** si alguien cambió después algo de lo que tocaron esos cambios, no se toca nada y se dice qué parte fue. Para eso se
 * guarda, además de cómo estaba, la huella de cómo quedó (`KnowledgeInventory::versions`).
 *
 * De una regla no guarda su ejemplo (lo que escribió un cliente): editarla o quitarla no lo borra.
 *
 * @phpstan-type Section array{key: string, title: string, body: string, conditions: array{hours: string, channels: list<string>, customer: string, source: string}}
 * @phpstan-type Undo array{profile: array<string, string>, sections: list<array{at: int, section: Section}>, sources: array<string, array<string, mixed>>, lessons: array<string, array<string, mixed>>, created: list<string>, versions: array<string, string|null>}
 */
final class UndoKnowledgeChanges
{
    /** Lo que cambia de una regla al editarla, quitarla o volver a enseñarla. */
    private const LESSON = ['lesson', 'lesson_hash', 'kind', 'status', 'times', 'reviewed_by', 'reviewed_at'];

    public function __construct(private readonly SaveKnowledgeSource $sources) {}

    /**
     * Se llama justo antes de aplicar unos cambios. Lo que devuelve se llama justo después, con lo que se creó, y da lo que hay que
     * guardar para poder deshacerlos.
     *
     * @param  list<array<string, string>>  $changes
     * @return Closure(list<string>): Undo
     */
    public static function watch(Workspace $workspace, array $changes): Closure
    {
        $settings = AgentSettings::current($workspace->id);
        $texts = $settings->profileTexts();
        $sections = $settings->instructionSections();
        $undo = ['profile' => [], 'sections' => [], 'sources' => [], 'lessons' => [], 'created' => [], 'versions' => []];
        $touched = [];
        foreach ($changes as $c) {
            $ref = (string) ($c['ref'] ?? '');
            if ($ref === '' && ($c['target'] ?? '') === 'profile') {
                $ref = 'profile:'.($c['key'] ?? 'other');
            }
            if (str_starts_with($ref, 'profile:')) {
                $undo['profile'][substr($ref, 8)] = $texts[substr($ref, 8)] ?? '';
            } elseif ($ref === 'instructions' || str_starts_with($ref, 'instructions:')) {
                $key = KnowledgeInventory::sectionFor($settings, $ref)['key'] ?? '';
                foreach ($sections as $at => $section) {
                    if ($section['key'] === $key) {
                        $undo['sections'][] = ['at' => $at, 'section' => $section];
                    }
                }
                $ref = 'instructions:'.$key;
            } elseif (($source = self::source($workspace, $ref)) !== null) {
                $undo['sources'][$ref] = $source->getRawOriginal();
            } elseif (($lesson = self::lesson($workspace, $ref)) !== null) {
                $undo['lessons'][$ref] = self::ofLesson($lesson);
            }
            if ($ref !== '') {
                $touched[] = $ref;
            }
        }
        // Enseñar una regla que ya estaba la une a la de antes en lugar de crear otra: aquí se sabe cuál era.
        $before = [];
        if (array_filter($changes, fn (array $c): bool => $c['op'] === 'create' && ($c['target'] ?? '') === 'rule') !== []) {
            foreach (AgentLesson::query()->where('workspace_id', $workspace->id)->get(['id', ...self::LESSON]) as $lesson) {
                $before[$lesson->publicId()] = self::ofLesson($lesson);
            }
        }

        return function (array $created) use ($workspace, $undo, $touched, $before): array {
            foreach ($created as $ref) {
                if (isset($before[$ref])) {
                    $undo['lessons'][$ref] ??= $before[$ref];
                } elseif (! str_starts_with($ref, 'profile:')) {
                    $undo['created'][] = $ref;
                }
            }
            $undo['versions'] = KnowledgeInventory::versions($workspace, array_values(array_unique([...$touched, ...$created])));

            return $undo;
        };
    }

    /**
     * @param  Undo  $undo
     *
     * @throws ValidationException si algo cambió después (`undo`)
     */
    public function handle(Workspace $workspace, array $undo, string $userId): void
    {
        DB::transaction(function () use ($workspace, $undo, $userId): void {
            foreach (KnowledgeInventory::versions($workspace, array_keys($undo['versions'])) as $ref => $now) {
                if ($now !== $undo['versions'][$ref]) {
                    self::changed($workspace, $undo, $ref);
                }
            }
            // Primero lo que se creó: así vuelve a haber lugar para lo de antes.
            foreach ($undo['created'] as $ref) {
                $source = self::source($workspace, $ref);
                $source !== null ? $this->sources->delete($source) : self::lesson($workspace, $ref)?->delete();
            }
            foreach ($undo['lessons'] as $ref => $row) {
                $lesson = self::lesson($workspace, $ref) ?? self::changed($workspace, $undo, $ref);
                if (AgentLesson::query()->where('workspace_id', $workspace->id)->where('lesson_hash', $row['lesson_hash'])->whereKeyNot($lesson->id)->exists()) {
                    self::changed($workspace, $undo, $ref);
                }
                $lesson->setRawAttributes([...$lesson->getAttributes(), ...$row])->save();
            }
            foreach ($undo['sources'] as $ref => $row) {
                $this->bringBack($workspace, $ref, $row);
            }
            $this->settings($workspace, $undo, $userId);
        });
    }

    /** @param array<string, mixed> $row la fila como estaba */
    private function bringBack(Workspace $workspace, string $ref, array $row): void
    {
        $source = self::source($workspace, $ref);
        if ($source !== null) {
            $this->sources->update($source, ['title' => (string) $row['title'], 'question' => (string) ($row['question'] ?? ''), 'body' => (string) ($row['body'] ?? '')], null);

            return;
        }
        // Se borró: vuelve con su mismo identificador, su fecha y su autor, y se lee otra vez.
        $back = (new KnowledgeSource)->setRawAttributes($row);
        $back->timestamps = false;
        $back->save();
        $this->sources->resync($back);
    }

    /** @param Undo $undo */
    private function settings(Workspace $workspace, array $undo, string $userId): void
    {
        if ($undo['profile'] === [] && $undo['sections'] === []) {
            return;
        }
        $settings = AgentSettings::current($workspace->id);
        [$profileBefore, $sectionsBefore] = [$settings->profileTexts(), $settings->instructionSections()];
        $settings->fill(['workspace_id' => $workspace->id, 'profile' => [...($settings->profile ?? []), ...$undo['profile']], 'updated_by' => $userId]);
        if ($undo['sections'] !== []) {
            $sections = $sectionsBefore;
            foreach ($undo['sections'] as ['at' => $at, 'section' => $section]) {
                $i = array_search($section['key'], array_column($sections, 'key'), true);
                $i !== false ? $sections[$i] = [...$sections[$i], 'body' => $section['body']] : array_splice($sections, $at, 0, [$section]);
            }
            $sections = AgentSettings::normalizeSections($sections);
            $settings->fill(['instruction_sections' => $sections, 'instructions' => $sections !== [] ? $settings->instructionsText($sections) : null]);
        }
        // También en el borrador pendiente, para que «Publicar» no vuelva a poner lo que se deshizo.
        AgentConfig::carryToDraft($settings, $profileBefore, $sectionsBefore);
        $settings->save();
    }

    /** @param Undo $undo */
    private static function changed(Workspace $workspace, array $undo, string $ref): never
    {
        $label = KnowledgeInventory::find($workspace, $ref)['label'] ?? $undo['sources'][$ref]['title'] ?? $undo['lessons'][$ref]['lesson'] ?? '';
        throw ValidationException::withMessages(['undo' => $label !== ''
            ? __('No se puede deshacer: alguien cambió después «:part». Cámbialo a mano o corrige la respuesta otra vez.', ['part' => mb_strimwidth((string) $label, 0, 80, '…')])
            : __('No se puede deshacer: alguien cambió después lo que guardó esta corrección. Cámbialo a mano o corrige la respuesta otra vez.')]);
    }

    private static function source(Workspace $workspace, string $ref): ?KnowledgeSource
    {
        $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref);

        return $id !== null ? KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
    }

    private static function lesson(Workspace $workspace, string $ref): ?AgentLesson
    {
        $id = PrefixedId::decode(AgentLesson::ID_PREFIX, $ref);

        return $id !== null ? AgentLesson::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
    }

    /** @return array<string, mixed> */
    private static function ofLesson(AgentLesson $lesson): array
    {
        return array_intersect_key($lesson->getAttributes(), array_flip(self::LESSON));
    }
}
