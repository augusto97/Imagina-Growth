<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\EmailChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El correo nuevo de la cuenta que falta confirmar (0.81.0, `EmailChange`, modulos.md M01): confirmarlo con el enlace que
 * llegó a ese correo, con la sesión de la misma cuenta, o cancelarlo. Pedirlo es de Fortify
 * (`PUT /auth/user/profile-information`).
 */
final class EmailChangeController
{
    /** POST /api/me/email/confirm {token} */
    public function confirm(Request $request, EmailChange $emails): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:128']]);
        /** @var User $user */
        $user = $request->user();
        $emails->confirm($user, (string) $data['token'], $request);

        return response()->json(['email' => $user->email]);
    }

    /** DELETE /api/me/email */
    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        EmailChange::forget($user);

        return response()->json(['ok' => true]);
    }
}
