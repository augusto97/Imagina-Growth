<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Workspaces\Actions\InviteMember;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Data\BrandingData;
use App\Domain\Workspaces\Data\IssuedInvitation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * Va por la cola: si el SMTP falla, la invitación igual queda creada y el correo se reintenta. Lleva la marca de la agencia si el
 * negocio es suyo (0.87.0): a quien invita una agencia con marca blanca no le llega el nombre de la plataforma.
 */
final class InvitationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    /** Al aceptar entra además a los negocios de todos los clientes de la agencia (0.87.0). Con su valor aquí, un correo que ya estaba en la cola sale igual. */
    public bool $agency = false;

    /** Cuántos días sirve el enlace: la que manda la plataforma dura más que la de «Equipo» (0.87.0). */
    public int $days = InviteMember::DAYS;

    public function __construct(
        public Workspace $workspace,
        public User $inviter,
        public string $token,
        public WorkspaceRole $role,
        bool $agency = false,
        int $days = InviteMember::DAYS,
    ) {
        $this->agency = $agency;
        $this->days = $days;
    }

    public function envelope(): Envelope
    {
        // 0.67.0 (A16): el asunto lleva lo que escribió quien invita; sin enlaces ni direcciones y corto, para que no se
        // pueda usar como un correo de engaño desde el dominio de la plataforma.
        return new Envelope(from: $this->brandFrom($this->brand()), subject: __(':name te invitó a :workspace en :brand', [
            'name' => self::plain($this->inviter->name, 40),
            'workspace' => self::plain($this->workspace->name, 60),
            'brand' => self::plain($this->brand()->name, 40),
        ]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.invitation', with: [
            'url' => IssuedInvitation::mailUrlFor($this->token),
            'workspaceName' => self::plain($this->workspace->name, 80),
            'inviterName' => self::plain($this->inviter->name, 60),
            'brand' => $this->brand(),
        ]);
    }

    private function brand(): BrandingData
    {
        return app(Branding::class)->for($this->workspace);
    }

    /**
     * Un nombre para el asunto y el cuerpo: sin enlaces (tampoco los de Markdown), dominios ni correos, en una línea y con
     * un largo máximo.
     */
    public static function plain(string $value, int $max): string
    {
        $value = (string) preg_replace('~(?:[a-z][a-z0-9+.-]*://|www\.)\S+|\S+@\S+|\b[\w-]+(?:\.[\w-]+)*\.(?:com|co|net|org|io|app|me|info|xyz|site|online|link|ly|mx|ve|ar|pe|cl|ec|es|us|ai)\b\S*~iu', '', $value);
        $value = trim((string) preg_replace(['/[\[\]()<>*_`#|]/u', '/\s+/u'], ['', ' '], $value));

        return $value === '' ? '—' : Str::limit($value, $max, '…');
    }
}
