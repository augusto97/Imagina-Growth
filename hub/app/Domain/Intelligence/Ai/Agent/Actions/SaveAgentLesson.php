<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Guarda una lección del agente (0.12.0): una nueva (la escribe alguien del equipo al corregir una respuesta o la propone
 * la IA al ver cómo respondió el equipo), su cambio de texto y su estado (aprobar, descartar). Une las repetidas: si ya
 * existe una igual o muy parecida, suma `times` y no crea otra; una descartada no vuelve.
 */
final class SaveAgentLesson
{
    /**
     * @param  array{customer?: string, ai?: string, team?: string}|null  $example
     */
    public function create(string $workspaceId, string $text, string $status, string $source, ?string $kind = null, ?string $turnId = null,
        ?string $conversationId = null, ?array $example = null, ?string $userId = null): AgentLesson
    {
        $text = self::clean($text);
        $hash = AgentLessons::hash($text);
        $same = AgentLesson::query()->where('workspace_id', $workspaceId)->where('lesson_hash', $hash)->first()
            ?? collect(AgentLesson::query()->where('workspace_id', $workspaceId)->whereIn('status', ['active', 'pending'])->orderByDesc('updated_at')->limit(200)->get())
                ->first(fn (AgentLesson $l) => AgentLessons::similar($l->lesson, $text));
        if ($same !== null) {
            // Lo mismo otra vez: cuenta. Si una persona la escribe, queda activa (salvo que la hubieran descartado y la IA la repita).
            $same->forceFill(['times' => $same->times + 1]);
            if ($userId !== null && $source !== 'team_reply' && $source !== 'edited') {
                $same->forceFill(['status' => 'active', 'reviewed_by' => $userId, 'reviewed_at' => Carbon::now()]);
            }
            $same->save();

            return $same;
        }
        $active = $status === 'active'
            && AgentLesson::query()->where('workspace_id', $workspaceId)->where('status', 'active')->count() >= (int) config('igr-ai.learning.max_active', 40);

        return AgentLesson::query()->create([
            'workspace_id' => $workspaceId, 'lesson' => $text, 'kind' => AgentLessons::kindOf($text, $kind),
            // Con el tope de lecciones activas lleno, la nueva espera a que alguien haga espacio.
            'status' => $active ? 'pending' : $status, 'source' => $source, 'turn_id' => $turnId, 'conversation_id' => $conversationId,
            'example' => $example, 'lesson_hash' => $hash, 'times' => 1, 'created_by' => $userId,
            'reviewed_by' => $status === 'active' && $userId !== null ? $userId : null, 'reviewed_at' => $status === 'active' && $userId !== null ? Carbon::now() : null,
        ]);
    }

    /** Cambia el texto o el estado (aprobar, descartar o volver a activar). */
    public function update(AgentLesson $lesson, ?string $text, ?string $status, string $userId): AgentLesson
    {
        if ($text !== null) {
            $text = self::clean($text);
            $hash = AgentLessons::hash($text);
            if ($hash !== $lesson->lesson_hash && AgentLesson::query()->where('workspace_id', $lesson->workspace_id)->where('lesson_hash', $hash)->exists()) {
                throw ValidationException::withMessages(['lesson' => __('Ya hay una lección igual.')]);
            }
            $lesson->forceFill(['lesson' => $text, 'lesson_hash' => $hash, 'kind' => AgentLessons::kindOf($text, $lesson->kind === 'fact' ? 'fact' : null)]);
        }
        if ($status !== null) {
            if ($status === 'active' && $lesson->status !== 'active'
                && AgentLesson::query()->where('workspace_id', $lesson->workspace_id)->where('status', 'active')->count() >= (int) config('igr-ai.learning.max_active', 40)) {
                throw ValidationException::withMessages(['status' => __('Ya usa :max lecciones: quita alguna antes de activar otra.', ['max' => (int) config('igr-ai.learning.max_active', 40)])]);
            }
            $lesson->forceFill(['status' => $status]);
        }
        $lesson->forceFill(['reviewed_by' => $userId, 'reviewed_at' => Carbon::now()])->save();

        return $lesson;
    }

    /** Una línea, sin correos ni teléfonos y recortada. */
    public static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) PiiScrubber::scrub($text)));
        if ($text === '') {
            throw ValidationException::withMessages(['lesson' => __('Escribe la lección.')]);
        }

        return mb_substr($text, 0, AgentLesson::MAX_CHARS);
    }
}
