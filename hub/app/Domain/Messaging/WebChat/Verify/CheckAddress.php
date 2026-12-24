<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;

/** El correo o el WhatsApp que escribió para recibir el código. `mask` es lo único que se guarda a la vista. */
final class CheckAddress
{
    private function __construct(public readonly string $channel, public readonly string $value, public readonly string $bidx, public readonly string $mask) {}

    public static function parse(Workspace $workspace, mixed $typed): ?self
    {
        $typed = is_string($typed) ? trim($typed) : '';
        if ($typed === '' || mb_strlen($typed) > 190) {
            return null;
        }
        if (str_contains($typed, '@')) {
            $email = mb_strtolower($typed);

            return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null
                : new self(WebChatCheck::EMAIL, $email, BlindIndex::email($workspace->id, $email), mb_substr($email, 0, 1).'•••'.strrchr($email, '@'));
        }
        $phone = Phone::toE164($typed, strtoupper((string) $workspace->setting('default_phone_country', $workspace->country ?: 'CO')));

        return $phone === null ? null : new self(WebChatCheck::WHATSAPP, $phone, BlindIndex::phone($workspace->id, $phone), '••• '.substr($phone, -4));
    }

    /**
     * El correo o el WhatsApp escrito dentro de un mensaje, con lo que queda del texto al quitarlo.
     *
     * @return array{address: self, rest: string}|null
     */
    public static function in(Workspace $workspace, string $text): ?array
    {
        if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $text, $m) === 1 || preg_match('/\+?\d[\d\s().\-]{6,18}\d/', $text, $m) === 1) {
            $address = self::parse($workspace, $m[0]);

            return $address === null ? null : ['address' => $address, 'rest' => trim(str_replace($m[0], '', $text))];
        }

        return null;
    }
}
