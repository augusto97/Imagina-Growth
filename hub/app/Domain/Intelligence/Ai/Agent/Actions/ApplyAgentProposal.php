<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Http\KnowledgeController;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El dueño elige una opción de lo que el agente propuso para ordenar lo que sabe (0.14.0, inteligencia.md §6.11) y se
 * aplica junta, en una transacción: primero lo que se borra, después lo que se cambia y al final lo que se crea. Si algo
 * de lo que toca cambió desde que se propuso, no se aplica (`stale`): el dueño vuelve a revisar.
 *
 * Lo que se cambia pasa por las mismas acciones de siempre (SaveKnowledgeSource, SaveAgentLesson y la ficha con su tope
 * de palabras), así la biblioteca se vuelve a indexar y las reglas se unen como siempre. Lo que cambia la revisión no
 * dispara otra revisión: la huella de lo revisado se pone al día.
 */
final class ApplyAgentProposal
{
    public function __construct(
        private readonly SaveKnowledgeSource $sources,
        private readonly SaveAgentLesson $lessons,
        private readonly KnowledgeLimits $limits,
        private readonly RecordAuditLog $audit,
    ) {}

    public function apply(Workspace $workspace, AgentProposal $proposal, int $option, string $userId): AgentProposal
    {
        if ($proposal->status !== 'pending') {
            throw ValidationException::withMessages(['proposal' => __('Esta propuesta ya no está pendiente.')]);
        }
        if (! ReviewAgentKnowledge::stillValid($workspace, $proposal)) {
            $proposal->forceFill(['status' => 'stale'])->save();
            throw ValidationException::withMessages(['proposal' => __('Algo de esto cambió desde que lo revisé. Vuelve a revisar para ver lo que queda por ordenar.')]);
        }
        $chosen = $proposal->options[$option] ?? throw ValidationException::withMessages(['option' => __('Elige una opción.')]);
        $before = KnowledgeInventory::fingerprint($workspace);
        $changes = (array) ($chosen['changes'] ?? []);
        $order = ['delete' => 0, 'edit' => 1, 'create' => 2];
        usort($changes, fn (array $a, array $b) => ($order[$a['op']] ?? 3) <=> ($order[$b['op']] ?? 3));

        DB::transaction(function () use ($workspace, $changes, $userId) {
            $settings = AgentSettings::current($workspace->id);
            // Lo aprobado aquí se publica directo y también queda en el borrador del estudio (0.17.0).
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
                throw ValidationException::withMessages(['proposal' => KnowledgeController::sourcesLimitMessage($this->limits->maxSources($workspace))]);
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
                        $this->sources->create($workspace, 'faq', ['question' => mb_substr((string) ($c['question'] ?? ''), 0, 500), 'body' => $text], null, $userId);
                        break;
                    case $c['op'] === 'create' && ($c['target'] ?? '') === 'rule':
                        $this->lessons->create($workspace->id, $text, 'active', 'review', null, null, null, null, $userId);
                        break;
                }
            }
            if ($settingsChanged) {
                $words = KnowledgeText::wordCount(implode("\n", $profile));
                if ($words > KnowledgeLimits::profileWords()) {
                    throw ValidationException::withMessages(['proposal' => __('La ficha quedaría con :n palabras y el máximo es :max.',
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
        });

        $proposal->forceFill(['status' => 'applied', 'chosen' => $option, 'resolved_by' => $userId, 'resolved_at' => Carbon::now()])->save();
        // Lo que se cambió aquí ya está revisado: no hace falta otra revisión solo por esto.
        if (Cache::get(ReviewAgentKnowledge::fingerprintKey($workspace->id)) === $before) {
            Cache::forever(ReviewAgentKnowledge::fingerprintKey($workspace->id), KnowledgeInventory::fingerprint($workspace));
        }
        $this->audit->handle('agent.proposal_applied', null, ['proposal' => $proposal->publicId(), 'kind' => $proposal->kind, 'option' => $option, 'changes' => count($changes)],
            $workspace->id, null, $userId);

        return $proposal;
    }

    public function dismiss(Workspace $workspace, AgentProposal $proposal, string $userId): AgentProposal
    {
        if (! in_array($proposal->status, ['pending', 'stale'], true)) {
            return $proposal;
        }
        $proposal->forceFill(['status' => 'dismissed', 'resolved_by' => $userId, 'resolved_at' => Carbon::now()])->save();
        $this->audit->handle('agent.proposal_dismissed', null, ['proposal' => $proposal->publicId(), 'kind' => $proposal->kind], $workspace->id, null, $userId);

        return $proposal;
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
