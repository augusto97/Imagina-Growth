<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;

/**
 * Lo que se sabe de la acción de un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6): la que corre, cuándo se
 * vence y cómo la ve la bandeja. Corre con el espacio de trabajo activo.
 */
final class ChatTasks
{
    /** La acción que corre en ese chat, o null. */
    public static function live(?string $conversationId): ?ChatTask
    {
        return $conversationId !== null ? ChatTask::query()->where('active_conversation_id', $conversationId)->first() : null;
    }

    /** La acción de agendar que corre en ese chat, o null: la cita que salga de ella es del equipo (`channel = inbox`). */
    public static function booking(?string $conversationId): ?ChatTask
    {
        $task = self::live($conversationId);

        return $task?->kind === 'booking' ? $task : null;
    }

    /**
     * Se le mostraron horarios fuera del paso de la acción (tocó un servicio o «Ver otros días», `ChatBookingReply`): la
     * acción sigue en ese servicio, la barra dice cuántos horarios vio y el tiempo sin respuesta vuelve a empezar.
     *
     * @param  list<CarbonImmutable>  $starts
     */
    public static function offered(?string $conversationId, string $serviceId, array $starts): void
    {
        $task = self::booking($conversationId);
        if ($task === null) {
            return;
        }
        $task->forceFill([
            'step' => BookingTask::TIME,
            'data' => BookingTask::remember((array) $task->data, $serviceId, $starts),
            'prompts' => $task->prompts + 1, 'misses' => 0, 'last_prompt_at' => now(), 'expires_at' => self::expiresAt($task),
        ])->save();
    }

    /** Hasta cuándo espera desde ahora: el tiempo sin respuesta, sin pasar de lo que puede durar en total. */
    public static function expiresAt(ChatTask $task): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes((int) config('igr-inbox.tasks.no_answer_minutes', 120))->min(self::endsAt($task));
    }

    /** La hora en que se cierra aunque la persona siga respondiendo. */
    public static function endsAt(ChatTask $task): CarbonImmutable
    {
        return CarbonImmutable::instance($task->created_at ?? now())->addHours((int) config('igr-inbox.tasks.max_hours', 24));
    }

    /** Quién sigue con el chat: quien lo tiene o, sin dueño, quien inició la acción. Null si ya no está en el equipo. */
    public static function person(ChatTask $task, Conversation $conversation): ?User
    {
        foreach ([$conversation->assignee_id, $task->started_by] as $id) {
            if ($id !== null && TeamMembership::has($task->workspace_id, $id)) {
                return User::query()->find($id);
            }
        }

        return null;
    }

    /**
     * La acción para la barra del chat (`ChatTask` de `features/inbox/types.ts`).
     *
     * @return array<string, mixed>
     */
    public static function present(ChatTask $task): array
    {
        $data = (array) $task->data;
        $questions = $task->kind === 'questions' ? array_values((array) ($data['questions'] ?? [])) : null;
        $at = $questions !== null ? array_search($task->step, array_column($questions, 'id'), true) : false;

        return [
            'id' => $task->publicId(),
            'kind' => $task->kind,
            'status' => $task->status,
            'end_reason' => $task->end_reason,
            'name' => self::name($task),
            'offered' => $task->kind === 'booking' ? (int) ($data['offered'] ?? 0) : null,
            'question' => $at !== false ? (int) $at + 1 : null,
            'questions' => $questions !== null ? count($questions) : null,
            'after' => $task->after,
            'started_by' => $task->started_by !== null ? User::query()->whereKey($task->started_by)->value('name') : null,
            'started_at' => $task->created_at?->toIso8601String(),
            'expires_at' => $task->isRunning() ? $task->expires_at?->toIso8601String() : null,
        ];
    }

    /** El servicio o el juego de preguntas; null: el servicio lo elige la persona y no lo ha elegido. */
    public static function name(ChatTask $task): ?string
    {
        $data = (array) $task->data;
        if ($task->kind === 'questions') {
            return is_string($data['name'] ?? null) ? $data['name'] : null;
        }

        return is_string($data['service'] ?? null) ? BookingService::query()->whereKey($data['service'])->value('name') : null;
    }

    /** El ID interno de un prefijo, o null si no es de ese tipo. */
    public static function id(string $prefix, ?string $publicId): ?string
    {
        return $publicId !== null ? PrefixedId::decode($prefix, $publicId) : null;
    }

    /** La hora local del negocio. */
    public static function timezone(Workspace $workspace): string
    {
        return $workspace->timezone ?: 'America/Bogota';
    }
}
