<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;

/**
 * **La** regla del nombre de una persona cuando no lo escribió nadie del negocio (0.36.3).
 *
 * - **Nombre del perfil de WhatsApp** (`fromWhatsApp`): el que la persona puso en su WhatsApp y que mandan Meta
 *   (`contacts[].profile.name`) e Imagina Whats (`sender`) con cada mensaje o llamada. Llena un contacto sin nombre
 *   y queda marcado como provisional (`contacts.name_source = whatsapp_profile`): si la persona cambia su nombre en
 *   WhatsApp, se actualiza con el siguiente mensaje.
 * - **Nombre de los contactos de WhatsApp del negocio** (`fromContactBook`, 0.36.4): el que el negocio le puso a la
 *   persona en sus contactos y que guarda Imagina Whats (`GET /contacts/lookup`, permiso `contacts.view`). Va por
 *   encima del perfil (`contacts.name_source = whatsapp_contacts`: el del perfil ya no lo pisa) y sigue siendo
 *   provisional frente a un nombre de verdad.
 * - **Un nombre de verdad gana siempre:** el de un pedido, un formulario, una importación, la libreta del celular o
 *   el que escribe el equipo reemplaza al provisional y quita la marca (`fill`, `IdentityResolver`, `ImportContacts`,
 *   `ProfileController`, `MergeContacts`). Un nombre de verdad nunca lo pisa el de WhatsApp.
 *
 * El orden es `rank()`: sin nombre (0) < perfil de WhatsApp (1) < contactos de WhatsApp del negocio (2) < de verdad (3).
 */
final class ContactName
{
    public const WHATSAPP_PROFILE = 'whatsapp_profile';

    /** El nombre con el que el negocio guardó a la persona en sus contactos de WhatsApp (Imagina Whats, 0.36.4). */
    public const WHATSAPP_CONTACTS = 'whatsapp_contacts';

    /** Largo máximo de un nombre del perfil (WhatsApp permite 25; se deja margen para otros proveedores). */
    public const PROFILE_MAX = 120;

    /**
     * El nombre del perfil limpio, o null si no sirve como nombre: vacío, sin letras, con forma de teléfono o de
     * identificador de WhatsApp (`…@s.whatsapp.net`). Quita caracteres de control e invisibles y espacios repetidos;
     * deja los emojis, como los muestra WhatsApp.
     */
    public static function clean(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        // Controles, marcas de dirección y espacios de ancho cero (se deja el ZWJ, que une los emojis compuestos).
        $name = (string) preg_replace('/[\p{Cc}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        // WhatsApp muestra «~Nombre» para quien no está en la libreta del teléfono: la tilde no es del nombre.
        $name = trim(ltrim($name, '~'));
        if ($name === '' || str_contains($name, '@') || str_starts_with($name, '+')) {
            return null;
        }
        if (preg_match('/\p{L}/u', $name) !== 1 || preg_match_all('/\d/u', $name) >= 6) {
            return null;
        }

        return mb_substr($name, 0, self::PROFILE_MAX);
    }

    /** El nombre que tiene vino de WhatsApp (perfil o contactos): un nombre de verdad lo reemplaza. */
    public static function provisional(Contact $contact): bool
    {
        return in_array($contact->getAttribute('name_source'), [self::WHATSAPP_PROFILE, self::WHATSAPP_CONTACTS], true);
    }

    /** Qué tan bueno es el nombre que tiene: 0 sin nombre, 1 perfil, 2 contactos del negocio, 3 de verdad. */
    public static function rank(Contact $contact): int
    {
        if ($contact->first_name === null || $contact->first_name === '') {
            return 0;
        }

        return match ($contact->getAttribute('name_source')) {
            self::WHATSAPP_PROFILE => 1,
            self::WHATSAPP_CONTACTS => 2,
            default => 3,
        };
    }

    /** Tiene un nombre que escribió alguien (un pedido, un formulario, el equipo…): ese no se toca. */
    public static function hasRealName(Contact $contact): bool
    {
        return $contact->first_name !== null && $contact->first_name !== '' && ! self::provisional($contact);
    }

    /**
     * El nombre del perfil de WhatsApp: llena un contacto sin nombre o actualiza uno provisional que cambió. Guarda y
     * devuelve si cambió algo. Nunca pisa un nombre de verdad.
     */
    public static function fromWhatsApp(Contact $contact, ?string $profileName): bool
    {
        return self::provisionalName($contact, $profileName, self::WHATSAPP_PROFILE);
    }

    /**
     * El nombre con el que el negocio guardó a la persona en sus contactos de WhatsApp (0.36.4): llena un contacto sin
     * nombre, reemplaza el del perfil y actualiza el de los contactos si cambió. Guarda y devuelve si cambió algo.
     * Nunca pisa un nombre de verdad.
     */
    public static function fromContactBook(Contact $contact, ?string $savedName): bool
    {
        return self::provisionalName($contact, $savedName, self::WHATSAPP_CONTACTS);
    }

    /**
     * Un nombre de verdad que solo llena lo vacío (la libreta del celular, el perfil de Messenger o Instagram): un
     * contacto sin nombre o con el provisional de WhatsApp lo toma y deja de ser provisional. Guarda y devuelve si
     * cambió algo.
     */
    public static function fill(Contact $contact, ?string $fullName, ?string $firstName = null, ?string $lastName = null): bool
    {
        if (self::hasRealName($contact)) {
            return false;
        }
        $full = trim((string) ($fullName ?? trim(($firstName ?? '').' '.($lastName ?? ''))));
        if ($full === '') {
            return false;
        }
        [$first, $last] = $lastName !== null && trim((string) $firstName) !== ''
            ? [trim((string) $firstName), trim($lastName) !== '' ? trim($lastName) : null]
            : self::split($full, $firstName);
        // Un apellido que ya estaba se queda, salvo que fuera el del perfil de WhatsApp.
        if (! self::provisional($contact) && $contact->last_name !== null && $contact->last_name !== '') {
            $last = $contact->last_name;
        }
        self::put($contact, $first, $last, null);
        $contact->save();

        return true;
    }

    /**
     * Con el nombre provisional, un nombre de verdad que llega lo reemplaza entero (nombre y apellido) y quita la
     * marca, sin guardar: lo usa quien guarda después (`IdentityResolver`, `ImportContacts`). Devuelve si lo cambió.
     */
    public static function replaceProvisional(Contact $contact, ?string $firstName, ?string $lastName, int $max = 120): bool
    {
        $first = trim((string) $firstName);
        if (! self::provisional($contact) || $first === '') {
            return false;
        }
        $last = trim((string) $lastName);
        $contact->first_name = mb_substr($first, 0, $max);
        $contact->last_name = $last !== '' ? mb_substr($last, 0, $max) : null;
        $contact->setAttribute('name_source', null);

        return true;
    }

    /** Un nombre provisional de `$source`: solo si no hay uno mejor y si cambió. */
    private static function provisionalName(Contact $contact, ?string $raw, string $source): bool
    {
        $name = self::clean($raw);
        $mine = $source === self::WHATSAPP_CONTACTS ? 2 : 1;
        if ($name === null || self::rank($contact) > $mine) {
            return false;
        }
        [$first, $last] = self::split($name, null);
        if ($contact->getAttribute('name_source') === $source && $contact->first_name === $first && $contact->last_name === $last) {
            return false;
        }
        self::put($contact, $first, $last, $source);
        $contact->save();

        return true;
    }

    /**
     * Nombre y apellido de un nombre completo: el primer nombre dado si el completo empieza por él; si no, la primera
     * palabra.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function split(string $full, ?string $firstName): array
    {
        $first = trim((string) $firstName);
        if ($first === '' || ! str_starts_with(mb_strtolower($full), mb_strtolower($first))) {
            $first = (string) (preg_split('/\s+/u', $full)[0] ?? $full);
        }
        $last = trim(mb_substr($full, mb_strlen($first)));

        return [$first, $last !== '' ? $last : null];
    }

    private static function put(Contact $contact, string $first, ?string $last, ?string $source): void
    {
        $contact->first_name = mb_substr($first, 0, 100);
        $contact->last_name = $last !== null ? mb_substr($last, 0, 100) : null;
        $contact->setAttribute('name_source', $source);
        $contact->name_prefix_bidx = IdentityResolver::namePrefixes($contact->workspace_id, $contact->first_name.' '.($contact->last_name ?? ''));
    }
}
