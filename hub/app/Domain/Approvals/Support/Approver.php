<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use Illuminate\Validation\ValidationException;

/** A quién se le pide aprobar (0.94.0): alguien del equipo (`userId`) o alguien sin cuenta, con su WhatsApp o su correo. */
final readonly class Approver
{
    public const NAME = 80;

    /**
     * @param  string  $channel  app | email | whatsapp
     * @param  string|null  $contact  el correo o el WhatsApp (E.164) de alguien sin cuenta
     */
    public function __construct(public string $channel, public string $name, public ?string $userId = null, public ?string $contact = null) {}

    /** Alguien sin cuenta, con su contacto revisado. */
    public static function guest(Workspace $workspace, string $name, string $channel, string $contact): self
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > self::NAME) {
            throw ValidationException::withMessages(['to.name' => __('Escribe el nombre de quien aprueba.')]);
        }
        if ($channel === ApprovalRequest::WHATSAPP) {
            $phone = Phone::toE164($contact, (string) ($workspace->country ?: 'CO')) ?? throw ValidationException::withMessages(['to.contact' => __('Ese WhatsApp no parece correcto. Escríbelo con el código del país: +57 300 123 4567.')]);

            return new self($channel, $name, contact: $phone);
        }
        $email = mb_strtolower(trim($contact));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw ValidationException::withMessages(['to.contact' => __('Ese correo no parece correcto. Revísalo.')]);
        }

        return new self(ApprovalRequest::EMAIL, $name, contact: $email);
    }

    /** «Laura»: con el nombre basta para hablar de alguien que el negocio conoce. */
    public static function first(?string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? (string) __('la persona') : explode(' ', $name)[0];
    }

    public function is(ApprovalRequest $request): bool
    {
        return $this->userId !== null ? $this->userId === $request->approver_id : $this->contact !== null && $this->contact === $request->approver_contact;
    }
}
