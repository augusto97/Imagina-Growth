<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Ingest\Enrichment\DeviceDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Sesiones activas de una persona (0.34.0, revisión de módulos A14, modulos.md M01): **la** regla de qué sesiones tiene
 * abiertas y de cerrarlas. Las sesiones del panel viven en Redis (no se listan por persona), así que cada una lleva
 * dentro su ID (`KEY`) y una fila en `user_sessions`:
 *
 * - `track()` (desde `Http\Middleware\TrackUserSession`, en cada petición con sesión) crea la fila la primera vez y
 *   anota la última actividad como mucho cada `TOUCH_SECONDS`; devuelve false si la cerraron desde otro equipo
 *   (la marca en la caché la ve al momento; la fila, en el siguiente toque).
 * - `active()`: las que no se cerraron y tuvieron actividad dentro de la vida de una sesión (`session.lifetime`).
 * - `close()` y `closeOthers()`: marcan `revoked_at`, dejan la marca en la caché, cambian el token de «recordarme» (un
 *   navegador cerrado no vuelve a entrar con su cookie) y quedan en el registro de actividad sin espacio de trabajo
 *   (`user.session_closed`, `user.sessions_closed`). La sesión de este equipo no se cierra aquí: para eso está «Cerrar
 *   sesión».
 * - `forgetCurrent()` (al cerrar sesión) borra la fila de este equipo.
 *
 * Nunca guarda la IP completa: `ipHint()` deja los dos primeros bloques y la huella es HMAC.
 */
final class UserSessions
{
    /** La clave dentro de la sesión con el ID de su fila. */
    public const KEY = 'igr_session_id';

    /** Cada cuánto se anota la última actividad. */
    public const TOUCH_SECONDS = 300;

    /** Las filas de una persona sin actividad en estos días se borran al iniciar otra sesión. */
    public const KEEP_DAYS = 30;

    public function __construct(
        private readonly DeviceDetector $devices,
        private readonly RecordAuditLog $audit,
    ) {}

    /** ¿Sigue abierta la sesión de esta petición? Crea su fila si no la tiene. */
    public function track(Request $request, User $user): bool
    {
        $session = $request->session();
        $id = $session->get(self::KEY);
        if (is_string($id) && $id !== '') {
            if (Cache::has(self::closedKey($id))) {
                return false;
            }
            if (! Cache::add(self::touchKey($id), 1, self::TOUCH_SECONDS)) {
                return true;
            }
            $row = UserSession::query()->whereKey($id)->first();
            if ($row !== null && $row->user_id === $user->id) {
                if ($row->revoked_at !== null) {
                    return false;
                }
                $row->forceFill(['last_seen_at' => now()])->save();

                return true;
            }
        }
        $row = $this->start($request, $user);
        $session->put(self::KEY, $row->id);
        Cache::put(self::touchKey($row->id), 1, self::TOUCH_SECONDS);

        return true;
    }

    /** @return Collection<int, UserSession> las abiertas, la más reciente primero */
    public function active(User $user): Collection
    {
        $since = now()->subMinutes(max(30, (int) config('session.lifetime', 120)) + (int) ceil(self::TOUCH_SECONDS / 60));

        return UserSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->where('last_seen_at', '>=', $since)
            ->orderByDesc('last_seen_at')->get();
    }

    /** El ID de la fila de esta petición (null sin sesión). */
    public static function currentId(Request $request): ?string
    {
        $id = $request->hasSession() ? $request->session()->get(self::KEY) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Cierra una sesión de la persona que no es la de este equipo. */
    public function close(User $user, UserSession $row): void
    {
        $this->revoke($user, collect([$row]));
        $this->audit->handle('user.session_closed', $row, ['device' => $row->label()], null, null, $user->id);
    }

    /**
     * Cierra todas las demás sesiones abiertas de la persona; devuelve cuántas. El token de «recordarme» cambia siempre,
     * aunque no haya otra sesión activa (0.67.0, A2): un navegador cerrado hace días seguía entrando con su cookie. Quien
     * llama vuelve a dejar la cookie de este equipo (`AccountSecurity::keepThisDevice`).
     */
    public function closeOthers(User $user, ?string $currentId): int
    {
        $rows = $this->active($user)->reject(fn (UserSession $s) => $s->id === $currentId)->values();
        $this->revoke($user, $rows);
        if ($rows->isEmpty()) {
            return 0;
        }
        $this->audit->handle('user.sessions_closed', $user, ['count' => $rows->count()], null, null, $user->id);

        return $rows->count();
    }

    /** Cierra todas (0.81.0): no la pide la persona, así que el registro lo escribe quien llama con su nombre. */
    public function closeAll(User $user): int
    {
        $rows = $this->active($user);
        $this->revoke($user, $rows);

        return $rows->count();
    }

    /** Al cerrar sesión en este equipo: su fila ya no hace falta. */
    public function forgetCurrent(Request $request): void
    {
        $id = self::currentId($request);
        if ($id !== null) {
            UserSession::query()->whereKey($id)->delete();
        }
    }

    /** Los dos primeros bloques de la IP: «190.85.x.x» o «2800:e2::…». Nunca la IP completa. */
    public static function ipHint(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);

            return $parts[0].'.'.$parts[1].'.x.x';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            if ($packed === false) {
                return null;
            }
            $groups = str_split(bin2hex($packed), 4);

            return ltrim($groups[0], '0').':'.ltrim($groups[1], '0').'::…';
        }

        return null;
    }

    private function start(Request $request, User $user): UserSession
    {
        // De paso, lo viejo de esta persona.
        UserSession::query()->where('user_id', $user->id)->where('last_seen_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        $device = $this->devices->detect(Str::limit((string) $request->userAgent(), 512, ''));
        $ip = $request->ip();

        return UserSession::query()->create([
            'user_id' => $user->id,
            'device_type' => $device['type'],
            'os' => Str::limit($device['os'], 40, ''),
            'browser' => Str::limit($device['browser'], 40, ''),
            'ip_hint' => self::ipHint($ip),
            'ip_hash' => $ip !== null && $ip !== '' ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
            'created_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    /** @param  Collection<int, UserSession>  $rows */
    private function revoke(User $user, Collection $rows): void
    {
        $now = now();
        $ttl = now()->addMinutes(max(30, (int) config('session.lifetime', 120)) + 60);
        UserSession::query()->whereIn('id', $rows->pluck('id'))->update(['revoked_at' => $now]);
        foreach ($rows as $row) {
            Cache::put(self::closedKey($row->id), 1, $ttl);
        }
        // Un navegador con «recordarme» volvería a entrar con su cookie: con un token nuevo, ya no.
        $token = Str::random(60);
        User::query()->whereKey($user->id)->update(['remember_token' => $token]);
        $user->setRememberToken($token);
    }

    private static function closedKey(string $id): string
    {
        return 'igr:user_session:'.$id.':closed';
    }

    private static function touchKey(string $id): string
    {
        return 'igr:user_session:'.$id.':touch';
    }
}
