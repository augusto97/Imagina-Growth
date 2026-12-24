<?php

declare(strict_types=1);

namespace App\Domain\Flows\Graph;

use App\Domain\Flows\Engine\Handlers\ChatStepHandler;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/** Qué le falta a un paso que le hace algo a un chat (0.93.0, `ChatStepHandler`), con las palabras de quien lo arma; null si está completo. */
final class ChatStepRules
{
    public const LABELS_MAX = 10;

    public const LABEL_MAX = 32;

    /** @param  array<string, mixed>  $c */
    public static function problem(string $type, array $c, string $workspaceId): ?string
    {
        return match ($type) {
            NodeTypes::CHAT_CLOSE => self::close($c, $workspaceId),
            NodeTypes::CHAT_PENDING => self::pending($c),
            NodeTypes::CHAT_LABEL => self::label($c),
            NodeTypes::CHAT_NOTE => self::note($c),
            NodeTypes::CHAT_AI => in_array($c['mode'] ?? null, ['auto', 'off'], true) ? null : (string) __('Elige si es prender o pausar la IA en ese chat.'),
            default => null,
        };
    }

    /** El equipo al que se pasa un chat: uno que exista en este negocio. */
    public static function team(mixed $teamId, string $workspaceId): ?string
    {
        $id = PrefixedId::decode(InboxTeam::ID_PREFIX, is_string($teamId) ? $teamId : null);

        return $id !== null && InboxTeam::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereKey($id)->exists() ? $id : null;
    }

    /** @param  array<string, mixed>  $c */
    private static function close(array $c, string $workspaceId): ?string
    {
        $workspace = Workspace::query()->findOrFail($workspaceId);
        $outcome = is_string($c['outcome'] ?? null) && $c['outcome'] !== '' ? $c['outcome'] : null;
        if ($outcome === null) {
            return CloseOutcomes::of($workspace)['mode'] === 'required' ? (string) __('Elige cómo termina el chat: tu negocio lo pide al cerrar.') : null;
        }

        return CloseOutcomes::offered($workspace, $outcome) === null ? (string) __('Ese resultado ya no está en tu lista. Elige otro.') : null;
    }

    /** @param  array<string, mixed>  $c */
    private static function pending(array $c): ?string
    {
        if (($c['mode'] ?? 'for') === 'tomorrow') {
            return null;
        }
        $seconds = ($c['mode'] ?? 'for') === 'for' ? Durations::seconds($c['duration'] ?? null) : null;

        return $seconds === null || $seconds > ChatStepHandler::PENDING_MAX ? (string) __('Elige cuánto tiempo queda en espera, hasta un día.') : null;
    }

    /** @param  array<string, mixed>  $c */
    private static function label(array $c): ?string
    {
        $labels = [...(array) ($c['add'] ?? []), ...(array) ($c['remove'] ?? [])];
        $bad = array_filter($labels, fn ($l): bool => ! is_string($l) || trim($l) === '' || mb_strlen(trim($l)) > self::LABEL_MAX) !== [];

        return $labels === [] || $bad || count((array) ($c['add'] ?? [])) > self::LABELS_MAX
            ? (string) __('Escribe al menos una etiqueta (máximo :max caracteres cada una).', ['max' => self::LABEL_MAX]) : null;
    }

    /** @param  array<string, mixed>  $c */
    private static function note(array $c): ?string
    {
        $text = trim((string) (is_scalar($c['text'] ?? null) ? $c['text'] : ''));
        if ($text === '' || mb_strlen($text) > ChatStepHandler::NOTE_MAX) {
            return (string) __('Escribe la nota (máximo :max caracteres).', ['max' => ChatStepHandler::NOTE_MAX]);
        }
        $unknown = QuickReplyContent::unknown($text);

        return $unknown !== [] ? (string) __('La nota usa datos que no existen aquí: :vars.', ['vars' => implode(', ', $unknown)]) : null;
    }
}
