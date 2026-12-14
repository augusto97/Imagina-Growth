<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Actions\SetReviewAccess;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Cuenta para el revisor desde Plataforma → Clientes (0.44.1, `SetReviewAccess`). Solo para personas de un negocio de
 * un cliente; pide la 2FA de quien lo hace (`RequirePlatformTwoFactor` en la ruta).
 */
final class PlatformReviewAccessController
{
    /** PUT /api/platform/users/{user}/review-access {days: 1..30 | null} */
    public function update(Request $request, string $user, SetReviewAccess $set): JsonResponse
    {
        $data = $request->validate([
            'days' => ['present', 'nullable', 'integer', 'min:1', 'max:'.TwoFactorRequirement::REVIEW_MAX_DAYS],
        ]);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $target = User::findByPublicId($user);
        abort_if($target === null || ! $target->workspaces()->exists(), 404);

        try {
            $until = $set->handle($target, isset($data['days']) ? (int) $data['days'] : null, $actor);
        } catch (InvalidArgumentException) {
            return response()->json([
                'error' => 'platform_admin',
                'message' => __('Quien administra la plataforma siempre necesita la verificación en dos pasos.'),
            ], 422);
        }

        return response()->json(['user' => ['id' => $target->publicId(), 'review_until' => $until?->toIso8601String()]]);
    }
}
