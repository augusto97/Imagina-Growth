<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;

/**
 * Lo que un mensaje tiene de correo, para la bandeja (0.96.0, docs/diseno/correo-que-entra.md §4): quién lo escribió, a quién más le llegó, su
 * firma, lo citado y si se puede ver como venía.
 *
 * @phpstan-type Person array{email: string, name?: string}
 * @phpstan-type Row array{subject: string|null, from: Person|null, guest: bool, proven: bool|null, to: list<Person>, cc: list<Person>, others: list<Person>, signature: string|null, previous: string|null, only: string|null, original: bool, download: bool, missed?: list<string>}
 */
final class MailRow
{
    /**
     * @param  Collection<int, Message>  $messages
     * @return array<string, Row> por el ID del mensaje
     */
    public static function many(Collection $messages): array
    {
        $mails = $messages->filter(fn (Message $m): bool => $m->channel === Channel::Email && is_array(((array) $m->payload)['mail'] ?? null));
        if ($mails->isEmpty()) {
            return [];
        }
        // Sin traer lo que decía cada uno: pesa hasta 3 MB.
        $stored = InboundEmail::query()->whereIn('message_id', $mails->where('direction', 'in')->pluck('id')->all())
            ->selectRaw('id, message_id, signed_by, writer, envelope, content IS NOT NULL AS has_content')->get()->keyBy('message_id');

        return $mails->mapWithKeys(fn (Message $m): array => [$m->id => $m->direction === 'in' ? self::received($m, $stored->get($m->id)) : self::sent($m)])->all();
    }

    /** @return Row */
    private static function received(Message $m, ?InboundEmail $stored): array
    {
        $payload = (array) $m->payload;
        $mail = (array) $payload['mail'];
        $gone = ErasedFile::gone($payload);
        [$to, $cc] = [self::people($mail['to'] ?? []), self::people($mail['copy'] ?? [])];
        $names = array_column([...$to, ...$cc], 'name', 'email');
        $others = array_map(fn (string $email): array => ['email' => $email] + (isset($names[$email]) ? ['name' => $names[$email]] : []), array_values(array_filter((array) ($mail['cc'] ?? []), is_string(...))));

        return [
            'subject' => self::text($payload['subject'] ?? null), 'from' => self::people([['email' => $mail['from'] ?? null, 'name' => $mail['name'] ?? null]])[0] ?? null,
            'guest' => ($mail['guest'] ?? false) === true, 'proven' => $stored?->proven() ?? false, 'to' => $to, 'cc' => $cc, 'others' => $others,
            'signature' => $gone ? null : self::text($mail['signature'] ?? null), 'previous' => $gone ? null : self::text($mail['previous'] ?? null),
            'only' => $gone ? null : self::text($mail['only'] ?? null),
            'original' => ! $gone && (bool) $stored?->getAttribute('has_content'), 'download' => ! $gone && (bool) $stored?->getAttribute('has_content') && MailOriginal::downloadable($m),
        ];
    }

    /** @return Row */
    private static function sent(Message $m): array
    {
        $payload = (array) $m->payload;
        $mail = (array) $payload['mail'];

        return [
            'subject' => self::text($payload['subject'] ?? null), 'from' => self::people([['email' => $mail['from'] ?? null]])[0] ?? null, 'guest' => false, 'proven' => null,
            'to' => self::people([['email' => $payload['to'] ?? null]]), 'cc' => self::people($payload['cc'] ?? []), 'others' => [],
            'signature' => self::text($mail['signature'] ?? null), 'previous' => null, 'only' => null, 'original' => is_string($payload['html'] ?? null) && $payload['html'] !== '', 'download' => false,
        ] + (($missed = array_values(array_filter((array) ($payload['cc_failed'] ?? []), is_string(...)))) !== [] ? ['missed' => $missed] : []); // a quién de los que iban en copia no le llegó
    }

    /** @return list<Person> */
    private static function people(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $p) {
            if (is_array($p) && is_string($p['email'] ?? null) && $p['email'] !== '') {
                $out[] = ['email' => $p['email']] + (is_string($p['name'] ?? null) && trim($p['name']) !== '' ? ['name' => trim($p['name'])] : []);
            }
        }

        return $out;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
