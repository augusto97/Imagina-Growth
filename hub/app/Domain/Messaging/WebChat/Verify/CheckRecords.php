<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SecretText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que queda escrito de cada comprobación (0.90.0): lo que entra en la copia de los datos de una persona, lo que se borra con ella y lo
 * que se limpia cada noche (`igr:retention:purge`). Al unir dos perfiles pasa al que queda (`ContactTables`).
 */
final class CheckRecords
{
    /** Las que nadie terminó: el código venció hace rato. Más de lo que vive un `chat_token` sin uso (`ChatToken::TTL_DAYS`). */
    public const UNFINISHED_DAYS = 31;

    /**
     * Cuándo se le pidió, por dónde y cuándo lo comprobó. Sin el código ni su huella, y sin decir si algún correo es de un cliente.
     *
     * @param  list<string>  $contactIds
     * @return list<array<string, mixed>>
     */
    public static function export(string $workspaceId, array $contactIds): array
    {
        return array_values(self::of($workspaceId, $contactIds)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (WebChatCheck $c): array => ['asked_by' => $c->asked_by, 'channel' => $c->channel, 'to' => $c->to_mask, 'verified' => $c->verified_at !== null,
                'verified_at' => $c->verified_at?->toIso8601String(), 'valid_until' => $c->valid_until?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()])->all());
    }

    /**
     * Las suyas y las de sus chats, con el correo o el teléfono que quedó guardado para «Mandar otro». Desde ahí, el navegador donde lo
     * comprobó ya no abre nada.
     *
     * @param  list<string>  $contactIds
     */
    public static function erase(string $workspaceId, array $contactIds): int
    {
        $ids = self::of($workspaceId, $contactIds)->pluck('id')->all();
        foreach ($ids as $id) {
            SecretText::forget($workspaceId, 'check:'.$id);
        }

        return $ids === [] ? 0 : WebChatCheck::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->delete();
    }

    /**
     * @param  list<string>  $contactIds
     * @return Builder<WebChatCheck>
     */
    private static function of(string $workspaceId, array $contactIds): Builder
    {
        return WebChatCheck::query()->where('workspace_id', $workspaceId)->where(fn ($q) => $q->whereIn('contact_id', $contactIds)
            ->orWhereIn('conversation_id', DB::table('conversations')->select('id')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)));
    }
}
