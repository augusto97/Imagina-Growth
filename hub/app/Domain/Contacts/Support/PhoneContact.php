<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * **La** forma de encontrar o crear a una persona por su teléfono en E.164 (0.27.0): por el índice ciego del contacto
 * o, si se fusionó, por su identidad `phone_hash`. La usan lo que entra por WhatsApp o SMS (`InboundHandler`) y
 * «Nuevo chat» de la bandeja (`StartConversation`). Una persona nueva nace como lead, sin consentimiento.
 */
final class PhoneContact
{
    public static function find(Workspace $workspace, string $e164): ?Contact
    {
        $bidx = BlindIndex::phone($workspace->id, $e164);
        $contact = Contact::query()->where('phone_bidx', $bidx)->whereNull('merged_into_id')->first();
        if ($contact === null) {
            $owner = ContactIdentity::query()->where('type', 'phone_hash')->where('value', $bidx)->value('contact_id');
            $contact = is_string($owner) ? Contact::query()->find($owner) : null;
        }

        return $contact;
    }

    /** La persona de ese teléfono o una nueva (`wasRecentlyCreated` dice cuál). */
    public static function findOrCreate(Workspace $workspace, string $e164): Contact
    {
        $contact = self::find($workspace, $e164);
        if ($contact !== null) {
            return $contact;
        }
        $bidx = BlindIndex::phone($workspace->id, $e164);

        return NewContact::create($workspace, ['phone' => $e164, 'phone_bidx' => $bidx, 'country' => self::countryOf($e164)],
            'phone_hash', $bidx, fn () => self::find($workspace, $e164));
    }

    public static function countryOf(string $e164): ?string
    {
        try {
            $util = PhoneNumberUtil::getInstance();

            return $util->getRegionCodeForNumber($util->parse($e164)) ?: null;
        } catch (NumberParseException) {
            return null;
        }
    }
}
