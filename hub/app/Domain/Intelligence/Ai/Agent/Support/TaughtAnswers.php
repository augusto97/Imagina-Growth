<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Knowledge\Models\KnowledgeSource;

/**
 * Lo que el dueño contestó, como está hoy (0.89.0, docs/diseno/se-mantiene-solo.md §6.1). La respuesta vive donde quedó —una pregunta frecuente o
 * una regla— y ahí se corrige, se une con otra o se borra como lo demás que sabe el agente. La hoja de un freno, la prueba y «si sirvió» miran lo
 * que hay ahora, no lo que se escribió ese día. Lo que quedó en la ficha se cambia con el resto de esa parte: no se sigue.
 */
final class TaughtAnswers
{
    /** Preguntas frecuentes que se miran cuando la suya ya no está. */
    private const LOOK = 300;

    /**
     * Pone en la pregunta (sin guardarla) lo que sabe hoy de ella y dónde está; si unieron dos preguntas frecuentes, la que quedó. False si lo que
     * se le enseñó ya no está: se puede contestar otra vez.
     */
    public static function locate(AgentQuestion $question): bool
    {
        if ($question->status !== 'answered' || $question->saved_as === 'profile') {
            return true;
        }
        if ($question->saved_as === 'faq') {
            $faq = self::faq($question);
            if ($faq !== null) {
                $question->forceFill(['result_id' => $faq->id, 'answer' => (string) $faq->body]);
            }

            return $faq !== null;
        }
        $rule = AgentLesson::query()->where('workspace_id', $question->workspace_id)->whereKey($question->result_id)->where('status', '!=', 'dismissed')->first();
        if ($rule !== null && $question->saved_as === 'lesson') {
            $question->answer = $rule->lesson;
        }

        return $rule !== null;
    }

    /**
     * La corrigieron en «Lo que sabe»: la prueba de antes ya no dice nada. Si desde que se contestó hubo más chats sin respuesta, se mide otra vez
     * desde hoy: el renglón que pedía revisarla ya cumplió.
     */
    public static function corrected(KnowledgeSource|AgentLesson $kept): void
    {
        [$changed, $text, $savedAs] = $kept instanceof KnowledgeSource
            ? [$kept->kind === 'faq' && $kept->wasChanged('body'), (string) $kept->body, 'faq']
            : [$kept->wasChanged('lesson'), $kept->lesson, 'lesson'];
        if (! $changed) {
            return;
        }
        $questions = AgentQuestion::withoutWorkspaceScope()->where('workspace_id', $kept->workspace_id)->where('status', 'answered')->where('saved_as', $savedAs)->where('result_id', $kept->id)->get();
        foreach ($questions as $question) {
            $went = AgentTurn::withoutWorkspaceScope()->where('workspace_id', $kept->workspace_id)->where('friction_id', $question->id)->where('created_at', '>', $question->answered_at)->exists();
            $question->forceFill(['answer' => $text, 'check_run_id' => null] + ($went ? ['answered_at' => now()] : []))->save();
        }
    }

    private static function faq(AgentQuestion $question): ?KnowledgeSource
    {
        $faqs = KnowledgeSource::query()->where('workspace_id', $question->workspace_id)->where('kind', 'faq');
        $own = (clone $faqs)->whereKey($question->result_id)->first();
        if ($own !== null) {
            return $own;
        }
        $words = ['x' => FrictionWords::forms($question->situation(), (string) $question->theme, $question->question)];

        return $faqs->orderByDesc('id')->limit(self::LOOK)->get()->first(fn (KnowledgeSource $f): bool => FrictionWords::closest([(string) $f->question], $words) !== null);
    }
}
