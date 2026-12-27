<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Quién firma un correo que sale de un chat (0.96.0, docs/diseno/correo-que-entra.md §4): la persona que lo escribió, con lo que dejó en «Mi
 * cuenta», o el negocio si lo escribió la IA o salió solo. Una sola: si lo escrito ya termina con la firma (la traía una respuesta rápida), no se
 * pone otra.
 */
final class MailSignatures
{
    public const FIELDS = ['name', 'role', 'phone'];

    /** Hasta dónde se busca la firma en lo que se escribió: sus últimos renglones. */
    private const LAST_LINES = 8;

    /** La firma de un correo, o null si no lleva. */
    public static function for(Workspace $workspace, ?string $userId, string $text): ?string
    {
        $user = $userId !== null ? User::query()->find($userId) : null;
        $signature = $user !== null ? self::person($user, $workspace) : self::business($workspace);

        return $signature === null || self::signed($text, $signature) ? null : $signature;
    }

    /** «Laura Pérez», «Asesora · Clínica Sonrisa», «300 000 0000». null si la apagó. */
    public static function person(User $user, Workspace $workspace): ?string
    {
        $own = self::of($user);
        if ($own['off']) {
            return null;
        }

        return self::lines([$own['name'] !== '' ? $own['name'] : $user->name, implode(' · ', array_filter([$own['role'], self::businessName($workspace)])), $own['phone']]);
    }

    /** La del negocio: su nombre y cómo encontrarlo. */
    public static function business(Workspace $workspace): ?string
    {
        $profile = BusinessProfile::for($workspace);

        return self::lines([self::businessName($workspace), $profile['whatsapp'] !== '' ? __('WhatsApp :phone', ['phone' => $profile['whatsapp']]) : '', $profile['address']]);
    }

    /** @return array{off: bool, name: string, role: string, phone: string} lo que la persona guardó */
    public static function of(User $user): array
    {
        $saved = $user->mail_signature ?? [];
        $text = fn (string $field): string => is_string($saved[$field] ?? null) ? $saved[$field] : '';

        return ['off' => ($saved['off'] ?? false) === true, 'name' => $text('name'), 'role' => $text('role'), 'phone' => $text('phone')];
    }

    /** ¿Lo escrito ya termina con esa firma? Alcanza con su primer renglón, solo, entre los últimos. */
    public static function signed(string $text, string $signature): bool
    {
        $plain = fn (string $line): string => trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $line)));
        $first = $plain(explode("\n", $signature)[0]);

        return $first !== '' && in_array($first, array_map($plain, array_slice(explode("\n", trim($text)), -self::LAST_LINES)), true);
    }

    private static function businessName(Workspace $workspace): string
    {
        $name = BusinessProfile::for($workspace)['name'];

        return $name !== '' ? $name : (string) $workspace->name;
    }

    /** @param list<string> $lines */
    private static function lines(array $lines): ?string
    {
        $kept = array_filter(array_map(fn (string $l): string => trim((string) preg_replace('/\s+/u', ' ', $l)), $lines), fn (string $l): bool => $l !== '');

        return $kept === [] ? null : implode("\n", $kept);
    }
}
