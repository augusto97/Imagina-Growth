<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\HelpPage\Support\FromChat;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\TaughtAnswers;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Http\KnowledgeController;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * El dueño responde una pregunta del agente (0.13.0, inteligencia.md §6.10) y la respuesta queda donde sirve. Responder es
 * aprobar: lo que escribe el dueño se usa desde ya.
 *
 * - `faq`: una pregunta frecuente en «Lo que sabe» (la pregunta del cliente y la respuesta del dueño).
 * - `lesson`: una regla activa en «Lo que aprendió» (hasta 280 caracteres).
 * - `profile`: se agrega a esa parte de la ficha, dentro del tope de palabras.
 * - `handoff`: «que lo atienda mi equipo»: una regla para pasar el chat cuando pregunten eso.
 *
 * Las preguntas sin responder de las que salió quedan respondidas (o descartadas, si el dueño la descarta).
 */
final class AnswerAgentQuestion
{
    public function __construct(
        private readonly SaveKnowledgeSource $sources,
        private readonly SaveAgentLesson $lessons,
        private readonly KnowledgeLimits $limits,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string|null  $situation  la pregunta del cliente para la pregunta frecuente (si el dueño la cambió)
     * @param  string|null  $profileKey  la parte de la ficha (si guarda en la ficha otra distinta a la sugerida)
     */
    public function answer(Workspace $workspace, AgentQuestion $question, string $answer, string $saveAs, ?string $situation, ?string $profileKey, string $userId): AgentQuestion
    {
        $answer = trim($answer);
        // Si borraron lo que se le había enseñado (0.89.0), se contesta otra vez.
        if ($question->status === 'answered' && TaughtAnswers::locate($question)) {
            throw ValidationException::withMessages(['answer' => __('Esta pregunta ya tiene respuesta.')]);
        }
        if ($answer === '' && $saveAs !== 'handoff') {
            throw ValidationException::withMessages(['answer' => __('Escribe la respuesta.')]);
        }
        $situation = trim((string) $situation) ?: trim((string) ($question->context['situation'] ?? '')) ?: $question->question;
        $resultId = match ($saveAs) {
            'faq' => $this->faq($workspace, $situation, $answer, $userId),
            'lesson' => $this->lesson($workspace, $answer, $question, $userId),
            'profile' => $this->profile($workspace, $profileKey ?? $question->profileKey() ?? 'other', $answer, $userId, $question->origin === 'team'),
            'handoff' => $this->lesson($workspace, self::handoffLesson($situation, $answer), $question, $userId),
            default => throw ValidationException::withMessages(['save_as' => __('Elige dónde guardar la respuesta.')]),
        };

        return $this->markAnswered($workspace, $question, $answer, $saveAs, $resultId, $userId);
    }

    /**
     * Deja la pregunta respondida con lo que ya se guardó (también desde «Entrenar», 0.38.0, que guarda por su cuenta) y
     * cierra lo que el agente no supo responder. Con `$at` (0.89.0), desde cuándo lo sabe: se lo enseñaron por otro lado.
     */
    public function markAnswered(Workspace $workspace, AgentQuestion $question, string $answer, string $saveAs, ?string $resultId, ?string $userId, ?CarbonInterface $at = null): AgentQuestion
    {
        $question->forceFill([
            'status' => 'answered', 'answer' => $answer !== '' ? $answer : null, 'saved_as' => $saveAs, 'result_id' => $resultId,
            'answered_by' => $userId, 'answered_at' => $at ?? Carbon::now(),
        ])->save();
        $this->closeGaps($question, 'answered', $saveAs === 'faq' ? $resultId : null);
        $this->audit->handle('agent.question_answered', null, ['question' => $question->publicId(), 'saved_as' => $saveAs], $workspace->id, null, $userId);

        return $question;
    }

    public function dismiss(Workspace $workspace, AgentQuestion $question, string $userId): AgentQuestion
    {
        if ($question->status === 'dismissed' || ($question->status === 'answered' && TaughtAnswers::locate($question))) {
            return $question;
        }
        $question->forceFill(['status' => 'dismissed', 'answered_by' => $userId, 'answered_at' => Carbon::now()])->save();
        $this->closeGaps($question, 'dismissed', null);
        $this->audit->handle('agent.question_dismissed', null, ['question' => $question->publicId()], $workspace->id, null, $userId);

        return $question;
    }

    private function faq(Workspace $workspace, string $situation, string $answer, string $userId): string
    {
        if (! $this->limits->canAddSources($workspace)) {
            throw ValidationException::withMessages(['answer' => KnowledgeController::sourcesLimitMessage($this->limits->maxSources($workspace))]);
        }
        if (mb_strlen($answer) > 5000) {
            throw ValidationException::withMessages(['answer' => __('La respuesta puede tener hasta 5.000 caracteres.')]);
        }

        return $this->sources->create($workspace, 'faq', ['question' => mb_substr($situation, 0, 500), 'body' => $answer, 'from_chat' => true], null, $userId)->id;
    }

    private function lesson(Workspace $workspace, string $text, AgentQuestion $question, string $userId): string
    {
        if (mb_strlen($text) > AgentLesson::MAX_CHARS) {
            throw ValidationException::withMessages(['answer' => __('Una regla puede tener hasta :max caracteres. Si es más larga, guárdala como pregunta frecuente.',
                ['max' => AgentLesson::MAX_CHARS])]);
        }
        $turn = $question->refs['turns'][0] ?? null;
        $example = (string) ($question->context['examples'][0] ?? '');

        return $this->lessons->create($workspace->id, $text, 'active', 'question', null, $turn !== null ? (string) $turn : null, null,
            $example !== '' ? ['customer' => $example] : null, $userId)->id;
    }

    /** @param bool $fromChat la respuesta es la que alguien del equipo le dio a un cliente (0.91.0) */
    private function profile(Workspace $workspace, string $key, string $answer, string $userId, bool $fromChat = false): string
    {
        if (! in_array($key, AgentSettings::PROFILE_KEYS, true)) {
            throw ValidationException::withMessages(['profile_key' => __('Elige una parte de la ficha.')]);
        }
        $settings = AgentSettings::current($workspace->id);
        $profile = $settings->profile ?? [];
        foreach (AgentSettings::PROFILE_KEYS as $k) {
            $profile[$k] = trim((string) ($profile[$k] ?? ''));
        }
        $before = $settings->profileWords();
        $profile[$key] = trim($profile[$key] !== '' ? $profile[$key]."\n".$answer : $answer);
        $words = KnowledgeText::wordCount(implode("\n", $profile));
        if ($words > KnowledgeLimits::profileWords()) {
            throw ValidationException::withMessages(['answer' => __('La ficha quedaría con :n palabras y el máximo es :max. Guárdala como pregunta frecuente.',
                ['n' => number_format($words, 0, ',', '.'), 'max' => number_format(KnowledgeLimits::profileWords(), 0, ',', '.')])]);
        }
        $profileBefore = $settings->profileTexts();
        $sectionsBefore = $settings->instructionSections();
        $settings->fill(['workspace_id' => $workspace->id, 'profile' => $profile, 'updated_by' => $userId]);
        // Se publica directo y también queda en el borrador del estudio (0.17.0).
        AgentConfig::carryToDraft($settings, $profileBefore, $sectionsBefore);
        if ($fromChat) {
            FromChat::policies($settings, $profileBefore);
        }
        $settings->save();
        $this->audit->handle('agent.profile_updated', null, ['before' => ['words' => $before], 'after' => ['words' => $words], 'from' => 'question'], $workspace->id, null, $userId);

        return 'profile:'.$key;
    }

    /** La regla de «que lo atienda mi equipo», con lo que el dueño quiera que diga mientras tanto. */
    private static function handoffLesson(string $situation, string $note): string
    {
        $situation = rtrim(mb_substr(trim($situation, " \t\n\r¿?"), 0, 120));
        $text = __('Si preguntan «:s», no lo respondas tú: pasa el chat a una persona del equipo.', ['s' => $situation]);

        return $note !== '' ? mb_substr($text.' '.$note, 0, AgentLesson::MAX_CHARS) : $text;
    }

    private function closeGaps(AgentQuestion $question, string $status, ?string $sourceId): void
    {
        $ids = array_values(array_map('strval', (array) ($question->refs['gaps'] ?? [])));
        if ($ids === []) {
            return;
        }
        KnowledgeGap::query()->where('workspace_id', $question->workspace_id)->whereIn('id', $ids)->where('status', 'open')
            ->update(['status' => $status, 'source_id' => $sourceId]);
    }
}
