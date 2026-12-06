<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Knowledge\Actions\SaveAgentProfile;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Onboarding\Support\AgentSetupStatus;
use App\Domain\Onboarding\Support\AgentTemplates;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Guarda lo que la persona aprobó en «Tu agente aprende» (0.15.0), ya revisado y cambiado por ella:
 *
 * - la plantilla del oficio (tono, habilidades e instrucciones; las instrucciones solo si no había escritas);
 * - la ficha, uniendo lo aprobado con lo que ya tenía (SaveAgentProfile);
 * - las preguntas frecuentes, una fuente `faq` cada una (SaveKnowledgeSource), sin repetir las que ya existen y hasta el
 *   tope del plan;
 * - lo que no sabe, como preguntas para después en «Por revisar» (`ai_agent_questions`, origen `setup`).
 */
final class ApplyAgentSetup
{
    public function __construct(
        private readonly SaveAgentProfile $profile,
        private readonly SaveKnowledgeSource $sources,
        private readonly KnowledgeLimits $limits,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{template?: string|null, profile?: array<string, string|null>, faqs?: list<array{question: string, answer: string}>, questions?: list<array{text: string, key?: string|null}>}  $data
     * @return array{template: string|null, profile: int, faqs: int, questions: int, skipped_faqs: int}
     */
    public function handle(Workspace $workspace, array $data, ?string $userId): array
    {
        $template = isset($data['template']) && in_array($data['template'], AgentTemplates::keys(), true) ? (string) $data['template'] : null;
        if ($template !== null) {
            $this->template($workspace, $template, $userId);
        }
        $profile = array_filter(array_map(fn ($v) => trim((string) $v), array_intersect_key((array) ($data['profile'] ?? []), array_flip(AgentSettings::PROFILE_KEYS))));
        if ($profile !== []) {
            $this->profile->handle($workspace, $profile, $userId, merge: true);
        }

        $existing = KnowledgeSource::query()->where('kind', 'faq')->pluck('question')->map(fn ($q) => KnowledgeText::normalize((string) $q))->flip()->all();
        $faqs = 0;
        $skipped = 0;
        foreach ((array) ($data['faqs'] ?? []) as $faq) {
            $question = trim((string) ($faq['question'] ?? ''));
            $answer = trim((string) ($faq['answer'] ?? ''));
            $norm = KnowledgeText::normalize($question);
            if ($question === '' || $answer === '' || isset($existing[$norm])) {
                continue;
            }
            if (! $this->limits->canAddSources($workspace)) {
                $skipped++;

                continue;
            }
            $this->sources->create($workspace, 'faq', ['question' => $question, 'body' => $answer], null, $userId);
            $existing[$norm] = true;
            $faqs++;
        }

        $questions = 0;
        foreach ((array) ($data['questions'] ?? []) as $q) {
            $text = trim((string) ($q['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $key = isset($q['key']) && in_array($q['key'], AgentSettings::PROFILE_KEYS, true) ? (string) $q['key'] : null;
            try {
                $created = AgentQuestion::query()->firstOrCreate(['workspace_id' => $workspace->id, 'question_hash' => AgentLessons::hash($text)], [
                    'question' => mb_substr($text, 0, 300), 'kind' => $key !== null ? 'profile' : 'unknown', 'target' => $key !== null ? 'profile:'.$key : 'faq',
                    'status' => 'pending', 'origin' => 'setup', 'asks' => 1,
                ]);
                $questions += $created->wasRecentlyCreated ? 1 : 0;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }
        AgentSetupStatus::forget($workspace->id);
        $this->audit->handle('agent.setup_applied', null, ['template' => $template, 'profile' => array_keys($profile), 'faqs' => $faqs, 'questions' => $questions], $workspace->id, null, $userId);

        return ['template' => $template, 'profile' => count($profile), 'faqs' => $faqs, 'questions' => $questions, 'skipped_faqs' => $skipped];
    }

    private function template(Workspace $workspace, string $key, ?string $userId): void
    {
        $settings = AgentSettings::current($workspace->id);
        $template = AgentTemplates::settings($key);
        $settings->personality = (new AgentSettings(['personality' => array_replace($settings->personalityRules(), $template['personality'])]))->personalityRules();
        $settings->skills = array_replace($settings->skillRules(), $template['skills']);
        // Solo si no hay instrucciones (0.17.0: ni en el texto de antes ni en las secciones); queda como la sección general.
        if (trim($settings->instructionsText()) === '') {
            $settings->instructions = $template['instructions'];
            $settings->instruction_sections = null;
        }
        $settings->updated_by = $userId;
        AgentConfig::prune($settings);
        $settings->save();
    }
}
