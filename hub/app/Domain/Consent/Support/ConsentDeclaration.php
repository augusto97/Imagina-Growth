<?php

declare(strict_types=1);

namespace App\Domain\Consent\Support;

use App\Domain\Consent\Models\ContactConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Declaración del consentimiento de contactos importados (cumplimiento.md §3.1): canales, de dónde salió, cómo se
 * obtuvo la autorización (la base legal: siempre una autorización previa y expresa, §2) y su fecha. La usan la
 * importación CSV y la del historial del plugin. Sin declaración, los importados solo reciben mensajes
 * transaccionales: nunca se infiere consentimiento.
 *
 * Nunca se le devuelve el consentimiento a quien lo revocó o se dio de baja: una lista vieja no pisa una baja.
 */
final class ConsentDeclaration
{
    /** Cómo se obtuvo la autorización (Ley 1581: previa, expresa e informada). */
    public const LEGAL_BASES = ['online_form', 'checkout_checkbox', 'written_form', 'recorded_call', 'messaging_optin'];

    public const CHANNELS = ['email', 'whatsapp', 'sms'];

    /** Motivos por los que una lista no le devuelve el permiso a ese correo o ese teléfono. */
    private const SUPPRESSED = ['unsubscribe', 'complaint', 'bounce', 'wa_block', 'manual', 'erased'];

    /**
     * @return array{channels: list<string>, source: string, legal_basis: string, date: string}
     *
     * @throws ValidationException
     */
    public static function validate(mixed $input, string $field = 'consent'): array
    {
        $valid = is_array($input) && is_array($input['channels'] ?? null) && $input['channels'] !== []
            && array_diff($input['channels'], self::CHANNELS) === []
            && is_string($input['source'] ?? null) && mb_strlen(trim($input['source'])) >= 10 && mb_strlen(trim($input['source'])) <= 300
            && is_string($input['date'] ?? null) && strtotime($input['date']) !== false && strtotime($input['date']) <= time();
        if (! $valid) {
            throw ValidationException::withMessages([$field => __('Declara los canales, de dónde salió el consentimiento (al menos 10 caracteres) y su fecha.')]);
        }
        if (! in_array($input['legal_basis'] ?? null, self::LEGAL_BASES, true)) {
            throw ValidationException::withMessages([$field.'.legal_basis' => __('Indica cómo se obtuvo la autorización.')]);
        }

        return [
            'channels' => array_values(array_unique(array_map('strval', $input['channels']))),
            'source' => trim($input['source']),
            'legal_basis' => (string) $input['legal_basis'],
            'date' => date('Y-m-d', (int) strtotime($input['date'])),
        ];
    }

    /**
     * Canales en los que el contacto revocó o se dio de baja (no se le vuelve a dar el consentimiento por una lista).
     *
     * @return list<string>
     */
    public static function blockedChannels(string $workspaceId, ?string $contactId, ?string $emailBidx, ?string $phoneBidx): array
    {
        return self::blocked($workspaceId, [['id' => $contactId, 'email' => $emailBidx, 'phone' => $phoneBidx]])[0];
    }

    /**
     * Lo mismo para varias personas, con dos consultas (0.84.0). Una persona nueva (`id` null) no tiene revocaciones, pero su
     * correo o su teléfono sí puede estar en las bajas.
     *
     * @template K of array-key
     *
     * @param  array<K, array{id: string|null, email: string|null, phone: string|null}>  $people
     * @return array<K, list<string>>
     */
    public static function blocked(string $workspaceId, array $people): array
    {
        $values = fn (string $key): array => array_values(array_unique(array_filter(array_column($people, $key), fn ($v) => $v !== null && $v !== '')));
        $ids = $values('id');
        $revoked = [];
        foreach ($ids === [] ? [] : ContactConsent::query()->whereIn('contact_id', $ids)->where('purpose', 'marketing')->where('status', 'revoked')->get(['contact_id', 'channel']) as $row) {
            $revoked[(string) $row->contact_id][] = (string) $row->channel;
        }
        [$emails, $phones] = [$values('email'), $values('phone')];
        $out = [];
        if ($emails !== [] || $phones !== []) {
            $rows = DB::table('suppressions')->where('workspace_id', $workspaceId)->whereIn('reason', self::SUPPRESSED)
                ->where(fn ($q) => $q->where(fn ($e) => $e->where('channel', 'email')->whereIn('value_bidx', $emails))
                    ->orWhere(fn ($p) => $p->whereIn('channel', ['whatsapp', 'sms'])->whereIn('value_bidx', $phones)))->get(['channel', 'value_bidx']);
            foreach ($rows as $row) {
                $out[$row->channel.':'.$row->value_bidx] = true;
            }
        }

        return array_map(fn (array $p): array => array_values(array_unique([
            ...$revoked[(string) $p['id']] ?? [],
            ...array_filter(self::CHANNELS, fn (string $c) => isset($out[$c.':'.($c === 'email' ? $p['email'] : $p['phone'])])),
        ])), $people);
    }
}
