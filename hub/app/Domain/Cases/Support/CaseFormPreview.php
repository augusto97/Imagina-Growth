<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * La vista previa del formulario y de la página de un caso (0.91.0): el panel deja por media hora los ajustes sin guardar con una clave al azar
 * (`POST cases/form/preview`) y las páginas los pintan con `?vista={clave}`, aunque el formulario esté apagado y sin recibir nada. La clave solo
 * vale para su negocio y no cambia nada guardado (como `BookingPagePreview`).
 */
final class CaseFormPreview
{
    public const TTL_SECONDS = 1800;

    /** @param  array<string, mixed>  $values  los de `CaseForm::rules()` */
    public static function put(Workspace $workspace, array $values): string
    {
        $token = Str::random(32);
        Cache::put(self::key($token), ['ws' => $workspace->id, 'form' => array_intersect_key($values, CaseForm::defaults())], self::TTL_SECONDS);

        return $token;
    }

    /** Pone esos ajustes en el modelo en memoria, que nunca se guarda. true si la clave era de ese negocio. */
    public static function apply(Workspace $workspace, mixed $token): bool
    {
        $draft = is_string($token) && preg_match('/^[A-Za-z0-9]{32}$/', $token) === 1 ? Cache::get(self::key($token)) : null;
        if (! is_array($draft) || ($draft['ws'] ?? null) !== $workspace->id) {
            return false;
        }
        CaseForm::put($workspace, (array) ($draft['form'] ?? []));

        return true;
    }

    private static function key(string $token): string
    {
        return 'igr:case-form-preview:'.$token;
    }
}
