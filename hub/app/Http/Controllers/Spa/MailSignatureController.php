<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Messaging\Email\Mailbox\MailSignatures;
use App\Domain\Workspaces\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «Tu firma» en «Mi cuenta» (0.96.0, docs/diseno/correo-que-entra.md §4): la que llevan los correos que esa persona responde en los chats. */
final class MailSignatureController
{
    public function show(Request $request): JsonResponse
    {
        return $this->answer($request->user());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['off' => ['required', 'boolean'], 'name' => ['nullable', 'string', 'max:80'], 'role' => ['nullable', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:40']]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $user->forceFill(['mail_signature' => ['off' => (bool) $data['off']] + array_filter(array_map(
            fn (string $field): string => trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) ($data[$field] ?? ''))), array_combine(MailSignatures::FIELDS, MailSignatures::FIELDS)))])->save();

        return $this->answer($user);
    }

    private function answer(mixed $user): JsonResponse
    {
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => MailSignatures::of($user)]);
    }
}
