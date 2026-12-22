<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Access;

use App\Domain\Contacts\Models\Contact;

/**
 * Quién está en la página de reservas (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.9): cualquiera (`typed`: lo que
 * escriba no prueba quién es) o quien abrió su enlace personal (`link`).
 */
final readonly class BookingVisitor
{
    private function __construct(public ?Contact $contact = null, private ?string $token = null) {}

    public static function anyone(): self
    {
        return new self;
    }

    public static function link(Contact $contact, string $token): self
    {
        return new self($contact, $token);
    }

    public function known(): bool
    {
        return $this->contact !== null;
    }

    /** @return 'link'|'typed' */
    public function identity(): string
    {
        return $this->known() ? 'link' : 'typed';
    }

    /** @return 'link'|'page' */
    public function place(): string
    {
        return $this->known() ? 'link' : 'page';
    }

    /** El camino de su página dentro de `/p/{clave}`: con su enlace personal, todos los pasos lo conservan. */
    public function path(?string $slug = null): string
    {
        return '/reservar'.($this->token !== null ? '/mi/'.$this->token : '').($slug !== null ? '/'.$slug : '');
    }

    /** «Carlos», para saludar; null si el perfil no tiene nombre. */
    public function firstName(): ?string
    {
        $name = trim((string) $this->contact?->first_name);

        return $name !== '' ? $name : null;
    }

    /**
     * «Carlos P. (••• 4567)»: lo justo para que la persona se reconozca. Quien reciba el enlace reenviado no ve ni el
     * apellido ni el dato completo.
     */
    public function who(): string
    {
        $last = trim((string) $this->contact?->last_name);
        $name = trim(($this->firstName() ?? '').($last !== '' ? ' '.mb_strtoupper(mb_substr($last, 0, 1)).'.' : ''));
        $phone = preg_replace('/\D+/', '', (string) $this->contact?->phone) ?? '';
        $email = (string) $this->contact?->email;
        $hint = match (true) {
            strlen($phone) >= 7 => '••• '.substr($phone, -4),
            str_contains($email, '@') => mb_substr($email, 0, 1).'•••@'.substr((string) strrchr($email, '@'), 1),
            default => null,
        };

        return $name === '' ? ($hint ?? __('ti')) : $name.($hint !== null ? ' ('.$hint.')' : '');
    }
}
