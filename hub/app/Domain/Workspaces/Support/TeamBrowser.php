<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Quién tiene el panel abierto en este navegador, visto desde una página pública (0.92.0). Las páginas de `/p` no llevan sesión: esto lee la
 * del panel sin crearla, sin alargarla y sin dejar ninguna galleta. Sirve para no contar como visita de un cliente la de alguien del equipo.
 */
final class TeamBrowser
{
    /** ¿Es alguien que trabaja en este negocio, directo o por la agencia? Quien solo tiene cuenta en otro negocio es un cliente. */
    public static function belongs(Request $request, Workspace $workspace): bool
    {
        return self::member($request, $workspace) !== null;
    }

    /** Quién es, si trabaja en este negocio. */
    public static function member(Request $request, Workspace $workspace): ?User
    {
        $user = self::user($request);

        return $user !== null && ResolveWorkspace::roleFor($user, $workspace) !== null ? $user : null;
    }

    public static function user(Request $request): ?User
    {
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            return null;
        }
        try {
            $id = self::inSession($request, $guard->getName());

            return $id !== null ? User::query()->find($id) : self::remembered($request, $guard->getRecallerName());
        } catch (Throwable) {
            return null; // una galleta vieja o dañada es como no tenerla
        }
    }

    private static function inSession(Request $request, string $key): ?string
    {
        $session = self::cookie($request, (string) config('session.cookie'));
        $raw = $session !== null ? app('session')->driver()->getHandler()->read($session) : '';
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $raw = config('session.encrypt') ? Crypt::decrypt($raw) : $raw;
        $data = config('session.serialization') === 'json' ? json_decode($raw, true) : unserialize($raw, ['allowed_classes' => false]);
        $id = is_array($data) ? ($data[$key] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** «Recordarme»: la sesión se acabó, pero al volver al panel entra solo. */
    private static function remembered(Request $request, string $name): ?User
    {
        $recaller = ($value = self::cookie($request, $name)) !== null ? new Recaller($value) : null;
        $user = $recaller?->valid() === true ? User::query()->find($recaller->id()) : null;
        $token = (string) $user?->getRememberToken();

        return $token !== '' && hash_equals($token, (string) $recaller?->token()) ? $user : null;
    }

    private static function cookie(Request $request, string $name): ?string
    {
        $value = $request->cookies->get($name);

        return is_string($value) && $value !== '' ? CookieValuePrefix::validate($name, Crypt::decryptString($value), Crypt::getAllKeys()) : null;
    }
}
