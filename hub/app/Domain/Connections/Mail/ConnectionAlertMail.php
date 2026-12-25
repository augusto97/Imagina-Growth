<?php

declare(strict_types=1);

namespace App\Domain\Connections\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Workspaces\Data\BrandingData;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Aviso a dueños y administradores de una conexión por vencer (7 días y 1 día antes), vencida o inválida, o de una
 * cuenta de canal que Meta desconectó (ConnectionAlerts). Sale por el correo de la plataforma con la marca del
 * cliente, no por los canales del cliente: si el problema es justo su canal, el aviso igual llega.
 */
final class ConnectionAlertMail extends Mailable
{
    use BrandedMail, Queueable;

    public function __construct(
        public string $workspaceName,
        public string $state,                 // expires_7d | expires_1d | expired | disconnected | reconnecting | problem | problem_ok | restricted | restricted_ok | ai_key | ai_key_ok | lead_ads | low_balance | other_assistant | other_assistant_ok | mail_quiet | mail_back (ConnectionAlerts)
        public string $provider,
        public ?string $account,
        public ?string $expiresOn,
        public ?string $detail,
        public BrandingData $brand,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        $vars = ['provider' => $this->provider, 'workspace' => $this->workspaceName, 'date' => (string) $this->expiresOn, 'account' => (string) $this->account];

        return new Envelope(from: $this->brandFrom($this->brand), subject: match ($this->state) {
            'expires_7d' => __('La conexión con :provider de :workspace vence el :date', $vars),
            'expires_1d' => __('La conexión con :provider de :workspace vence mañana', $vars),
            'disconnected' => __('Tu :provider :account se desconectó de :workspace', $vars),
            'reconnecting' => __('Tu :provider :account todavía no vuelve a :workspace', $vars),
            'problem' => __('Tu :provider :account dejó de enviar en :workspace', $vars),
            'problem_ok' => __('Tu :provider :account ya funciona otra vez en :workspace', $vars),
            'mail_quiet' => __('Dejaron de llegar los correos de :account a :workspace', $vars),
            'mail_back' => __('Vuelven a llegar los correos de :account a :workspace', $vars),
            'restricted' => __('Meta restringió tu :provider :account de :workspace', $vars),
            'restricted_ok' => __('Meta quitó la restricción de tu :provider :account de :workspace', $vars),
            'ai_key' => __('La clave de IA de :provider de :workspace dejó de funcionar', $vars),
            'ai_key_ok' => __('La clave de IA de :provider de :workspace ya funciona otra vez', $vars),
            'lead_ads' => __('Dejaron de llegar los leads de :provider a :workspace', $vars),
            'low_balance' => __('Queda poco saldo de :provider en :workspace', $vars),
            'other_assistant' => __('Otro asistente está contestando en el :provider :account de :workspace', $vars),
            'other_assistant_ok' => __('Los chats del :provider :account de :workspace vuelven a llegar aquí', $vars),
            'sheet' => __('«:account» de :workspace dejó de guardarse en tu hoja de Google', $vars),
            default => __('Vuelve a conectar :provider en :workspace', $vars),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'connections.mail.alert');
    }
}
