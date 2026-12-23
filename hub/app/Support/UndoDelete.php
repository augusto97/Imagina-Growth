<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * «Deshacer» de algo pequeño que se borra al primer toque (0.84.0): una nota, un vendedor. Lo que se borra se borra de verdad y no
 * queda copia en el servidor: la fila viaja cerrada (cifrada y firmada con la llave de la app) en la respuesta y, si la misma persona
 * la devuelve a tiempo desde el mismo espacio de trabajo, vuelve igual: mismo identificador, misma fecha y mismo autor.
 *
 * Lo que no vuelve (un embudo, un dominio) no usa esto: la pantalla pregunta antes, con su nombre.
 */
final class UndoDelete
{
    /** El aviso con «Deshacer» dura 10 s; esto cubre a quien lo deja quieto con el puntero o tiene mala señal. */
    public const MINUTES = 5;

    /** La fila que se va a borrar, cerrada. Se pide antes de `delete()`. */
    public static function seal(Model $row): string
    {
        return Crypt::encryptString(json_encode([
            'model' => $row::class,
            'by' => Auth::id(),
            'until' => now()->addMinutes(self::MINUTES)->getTimestamp(),
            'row' => $row->getRawOriginal(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Devuelve la fila borrada. `$check` revisa que todavía quepa (que la persona siga, que no haya otra igual) y lanza lo que
     * corresponda. Si ya volvió (dos toques), no la repite.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  callable(T): mixed  $check
     * @return T
     *
     * @throws ValidationException
     */
    public static function restore(string $model, string $token, callable $check): Model
    {
        $row = self::open($model, $token) ?? throw ValidationException::withMessages(['undo' => __('Ya pasó el tiempo para deshacerlo.')]);
        $back = (new $model)->setRawAttributes($row);
        $check($back);
        $there = $model::query()->whereKey($back->getKey())->first();
        if ($there !== null) {
            return $there;
        }
        $back->timestamps = false;
        $back->save();

        return $back;
    }

    /** @return array<string, mixed>|null la fila, o null si no es de aquí, no es de esta persona o ya pasó el tiempo */
    private static function open(string $model, string $token): ?array
    {
        try {
            $sealed = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($sealed) || ! is_array($sealed['row'] ?? null)) {
            return null;
        }
        $valid = ($sealed['model'] ?? null) === $model
            && ($sealed['by'] ?? null) === Auth::id()
            && (int) ($sealed['until'] ?? 0) >= now()->getTimestamp()
            && ($sealed['row']['workspace_id'] ?? null) === app(CurrentWorkspace::class)->id();

        return $valid ? $sealed['row'] : null;
    }
}
