<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Actions;

use App\Domain\Platform\Legal\Jobs\ProcessPlatformDeletionRequest;
use App\Domain\Platform\Legal\Models\PlatformDeletionRequest;
use Illuminate\Support\Str;

/**
 * Anota un pedido de borrado que llegó de Meta y encola el borrado. El identificador de Facebook no se guarda: solo su
 * HMAC con la clave de la app, y viaja cifrado en el trabajo. Un pedido repetido de la misma persona en las últimas 24
 * horas devuelve el mismo código (Meta puede reintentar).
 */
final class RecordPlatformDeletionRequest
{
    public const REPEAT_HOURS = 24;

    public function handle(string $provider, string $subject): PlatformDeletionRequest
    {
        $hash = self::hash($provider, $subject);
        $recent = PlatformDeletionRequest::query()
            ->where('provider', $provider)->where('subject_hash', $hash)
            ->where('created_at', '>=', now()->subHours(self::REPEAT_HOURS))
            ->latest('created_at')->first();
        if ($recent !== null) {
            if ($recent->status !== PlatformDeletionRequest::COMPLETED) {
                ProcessPlatformDeletionRequest::dispatch($recent->id, $subject);
            }

            return $recent;
        }

        $request = PlatformDeletionRequest::query()->create([
            'provider' => $provider,
            'subject_hash' => $hash,
            'confirmation_code' => self::code(),
            'status' => PlatformDeletionRequest::RECEIVED,
        ]);
        ProcessPlatformDeletionRequest::dispatch($request->id, $subject);

        return $request;
    }

    public static function hash(string $provider, string $subject): string
    {
        return hash_hmac('sha256', $provider.':'.$subject, (string) config('app.key'));
    }

    /** 12 letras y números sin los que se confunden (0, O, 1, I, L), en grupos de 4: «K7QM-2XRD-9PTA». */
    private static function code(): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        do {
            $raw = '';
            for ($i = 0; $i < 12; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = implode('-', str_split($raw, 4));
        } while (PlatformDeletionRequest::query()->where('confirmation_code', $code)->exists());

        return Str::upper($code);
    }
}
