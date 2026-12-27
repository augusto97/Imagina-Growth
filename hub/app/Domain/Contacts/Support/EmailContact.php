<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;

/**
 * **La** forma de encontrar o crear a una persona por el correo con el que escribe (0.96.0), como `PhoneContact` por su teléfono: por el índice
 * ciego del contacto o, si se fusionó o tiene varios correos, por su identidad `email_hash`. Con dos fichas del mismo correo, la de siempre: la
 * que tiene la identidad. Una persona nueva nace como lead, sin consentimiento.
 */
final class EmailContact
{
    public static function find(Workspace $workspace, string $email): ?Contact
    {
        $bidx = BlindIndex::email($workspace->id, $email);
        $owner = ContactIdentity::query()->where('type', 'email_hash')->where('value', $bidx)->value('contact_id');
        $contact = is_string($owner) ? Contact::query()->find($owner) : null;
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }

        return $contact ?? Contact::query()->where('email_bidx', $bidx)->whereNull('merged_into_id')->orderBy('id')->first();
    }

    /**
     * La persona de ese correo o una nueva (`wasRecentlyCreated` dice cuál).
     *
     * @param  string|null  $name  como firma sus correos: solo llena un contacto sin nombre
     */
    public static function findOrCreate(Workspace $workspace, string $email, ?string $name = null): Contact
    {
        $email = BlindIndex::normalizeEmail($email);
        $bidx = BlindIndex::email($workspace->id, $email);
        $contact = self::find($workspace, $email)
            ?? NewContact::create($workspace, ['email' => $email, 'email_bidx' => $bidx], 'email_hash', $bidx, fn () => self::find($workspace, $email));
        ContactName::fill($contact, ContactName::clean($name));

        return $contact;
    }
}
