<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Http\KnowledgeController;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **La** forma de aplicar cambios en lo que sabe el agente (sacada de ApplyAgentProposal en la 0.38.0; la usan «Por
 * revisar» y «Entrenar»): en una transacción, primero lo que se borra, después lo que se cambia y al final lo que se
 * crea (la forma de cada cambio está en KnowledgeChanges).
 *
 * Todo pasa por las acciones de siempre (SaveKnowledgeSource, SaveAgentLesson y la ficha con su tope de palabras), así
 * la biblioteca se vuelve a indexar y las reglas se unen como siempre. La ficha y las instrucciones se publican directo
 * y también quedan en el borrador del estudio (AgentConfig::carryToDraft, 0.17.0). Un tope que se pasa (fuentes de la
 * biblioteca o palabras de la ficha) es una ValidationException en `$field` y no cambia nada.
 */
final class ApplyKnowledgeChanges
{
    public function __construct(
        private readonly SaveKnowledgeSource $sources,
        private readonly SaveAgentLesson $lessons,
        private readonly KnowledgeLimits $limits,
    ) {}

    /**
     * @param  list<array<string, string>>  $changes
     * @param  string  $lessonSource  de dónde salen las reglas nuevas (`review`, `training`; AgentLesson::SOURCES)
     * @param  array{turn?: string|null, conversation?: string|null, example?: array<string, string>|null}  $lessonContext  la respuesta corregida (para las reglas nuevas)
     * @return list<string> lo que se creó (`kns_…`, `agl_…`, `profile:<clave>`)
     */
    public function handle(Workspace $workspace, array $changes, string $userId, string $lessonSource = 'review', array $lessonContext = [], string $field = 'proposal'): array
    {
        $order = ['delete' => 0, 'edit' => 1, 'create' => 2];
        usort($changes, fn (array $a, array $b) => ($order[$a['op']] ?? 3) <=> ($order[$b['op']] ?? 3));

        return DB::transaction(function () use ($workspace, $changes, $userId, $lessonSource, $lessonContext, $field) {
            $created = [];
            $settings = AgentSettings::current($workspace->id);
            $profileBefore = $settings->profileTexts();
            $sectionsBefore = $settings->instructionSections();
            $profile = $settings->profile ?? [];
            foreach (AgentSettings::PROFILE_KEYS as $k) {
                $profile[$k] = trim((string) ($profile[$k] ?? ''));
            }
            $sections = $settings->instructionSections();
            $sectionsChanged = false;
            $settingsChanged = false;
            $deletedSources = count(array_filter($changes, fn (array $c) => $c['op'] === 'delete' && str_starts_with((string) ($c['ref'] ?? ''), KnowledgeSource::ID_PREFIX.'_')));
            $newSources = count(array_filter($changes, fn (array $c) => $c['op'] === 'create' && ($c['target'] ?? '') === 'faq'));
            if ($newSources > $deletedSources && ! $this->limits->canAddSources($workspace, $newSources - $deletedSources)) {
                throw ValidationException::withMessages([$field => KnowledgeController::sourcesLimitMessage($this->limits->maxSources($workspace))]);
            }
            foreach ($changes as $c) {
                $ref = (string) ($c['ref'] ?? '');
                $text = trim((string) ($c['text'] ?? ''));
                switch (true) {
                    case $ref === 'instructions' || str_starts_with($ref, 'instructions:'):
                        // Una sección de las instrucciones (0.17.0); `instructions` es la de antes (la sección «general»).
                        $key = KnowledgeInventory::sectionFor($settings, $ref)['key'] ?? null;
                        foreach ($sections as $i => $section) {
                            if ($section['key'] === $key) {
                                if ($c['op'] === 'delete') {
                                    unset($sections[$i]);
                                } else {
                                    $sections[$i]['body'] = mb_substr($text, 0, AgentSettings::SECTION_MAX);
                                }
                                $sectionsChanged = $settingsChanged = true;
                            }
                        }
                        break;
                    case str_starts_with($ref, 'profile:'):
                        $profile[substr($ref, 8)] = $c['op'] === 'delete' ? '' : $text;
                        $settingsChanged = true;
                        break;
                    case $c['op'] === 'create' && ($c['target'] ?? '') === 'profile':
                        $key = (string) ($c['key'] ?? 'other');
                        $profile[$key] = trim($profile[$key] !== '' ? $profile[$key]."\n".$text : $text);
                        $settingsChanged = true;
                        $created[] = 'profile:'.$key;
                        break;
                    case str_starts_with($ref, KnowledgeSource::ID_PREFIX.'_'):
                        $this->source($workspace, $ref, $c);
                        break;
                    case str_starts_with($ref, AgentLesson::ID_PREFIX.'_'):
                        $id = PrefixedId::decode(AgentLesson::ID_PREFIX, $ref);
                        $lesson = $id !== null ? AgentLesson::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
                        if ($lesson !== null) {
                            $this->lessons->update($lesson, $c['op'] === 'edit' ? $text : null, $c['op'] === 'delete' ? 'dismissed' : null, $userId);
                        }
                        break;
                    case $c['op'] === 'create' && ($c['target'] ?? '') === 'faq':
                        $created[] = $this->sources->create($workspace, 'faq', ['question' => mb_substr((string) ($c['question'] ?? ''), 0, 500), 'body' => $text], null, $userId)->publicId();
                        break;
                    case $c['op'] === 'create' && ($c['target'] ?? '') === 'rule':
                        $created[] = $this->lessons->create($workspace->id, $text, 'active', $lessonSource, null, $lessonContext['turn'] ?? null,
                            $lessonContext['conversation'] ?? null, $lessonContext['example'] ?? null, $userId)->publicId();
                        break;
                }
            }
            if ($settingsChanged) {
                $words = KnowledgeText::wordCount(implode("\n", $profile));
                if ($words > KnowledgeLimits::profileWords()) {
                    throw ValidationException::withMessages([$field => __('La ficha quedaría con :n palabras y el máximo es :max.',
                        ['n' => number_format($words, 0, ',', '.'), 'max' => number_format(KnowledgeLimits::profileWords(), 0, ',', '.')])]);
                }
                $settings->fill(['workspace_id' => $workspace->id, 'profile' => $profile, 'updated_by' => $userId]);
                if ($sectionsChanged) {
                    $sections = AgentSettings::normalizeSections(array_values($sections));
                    $settings->fill(['instruction_sections' => $sections, 'instructions' => $sections !== [] ? $settings->instructionsText($sections) : null]);
                }
                AgentConfig::carryToDraft($settings, $profileBefore, $sectionsBefore);
                $settings->save();
            }

            return $created;
        });
    }

    /** @param array<string, string> $c */
    private function source(Workspace $workspace, string $ref, array $c): void
    {
        $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref);
        $source = $id !== null ? KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
        if ($source === null) {
            return;
        }
        if ($c['op'] === 'delete') {
            $this->sources->delete($source);

            return;
        }
        $data = $source->kind === 'faq'
            ? ['question' => trim((string) ($c['question'] ?? '')) ?: $source->question, 'body' => (string) ($c['text'] ?? '')]
            : ['title' => $source->title, 'body' => (string) ($c['text'] ?? '')];
        $this->sources->update($source, $data, null);
    }
}
