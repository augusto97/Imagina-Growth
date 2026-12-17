<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Support\AccountSecurity;
use App\Domain\Workspaces\Support\UserSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sesiones activas de la persona (0.34.0, revisión de módulos A14, modulos.md M01), en Seguridad: cuáles tiene
 * abiertas (`GET me/sessions`), cerrar una (`DELETE me/sessions/{id}`) o todas las demás
 * (`POST me/sessions/close-others`). Son de la persona: una sesión de otra persona responde 404 y la de este equipo no
 * se cierra aquí (422, para eso está «Cerrar sesión»). Desde la 0.67.0 (A2, A19) cerrar las demás también desconecta las
 * aplicaciones conectadas con OAuth (`apps`) y este equipo conserva su «Mantener la sesión iniciada».
 */
final class SessionController
{
    public function __construct(private readonly UserSessions $sessions, private readonly AccountSecurity $security) {}

    public function index(Request $request): JsonResponse
    {
        $user = self::user($request);
        $current = UserSessions::currentId($request);

        return response()->json(['sessions' => $this->sessions->active($user)
            ->sortByDesc(fn (UserSession $s) => $s->id === $current ? 1 : 0)
            ->map(fn (UserSession $s) => self::present($s, $current))->values()->all()]);
    }

    public function destroy(Request $request, string $session): JsonResponse
    {
        $user = self::user($request);
        $row = UserSession::findByPublicId($session);
        if ($row === null || $row->user_id !== $user->id || $row->revoked_at !== null) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if ($row->id === UserSessions::currentId($request)) {
            return response()->json(['error' => 'current_session', 'message' => __('Esta es la sesión de este equipo: usa «Cerrar sesión».')], 422);
        }
        $this->sessions->close($user, $row);
        $this->security->keepThisDevice($user, $request);

        return response()->json(['closed' => 1]);
    }

    public function closeOthers(Request $request): JsonResponse
    {
        $user = self::user($request);

        return response()->json($this->security->closeOtherSessions($user, $request));
    }

    /** @return array<string, mixed> */
    private static function present(UserSession $s, ?string $current): array
    {
        return [
            'id' => $s->publicId(),
            'device_type' => $s->device_type !== '' ? $s->device_type : 'desktop',
            'os' => $s->os,
            'browser' => $s->browser,
            'ip_hint' => $s->ip_hint,
            'created_at' => $s->created_at->toIso8601String(),
            'last_seen_at' => $s->last_seen_at->toIso8601String(),
            'current' => $s->id === $current,
        ];
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
