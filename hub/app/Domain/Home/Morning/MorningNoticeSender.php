<?php

declare(strict_types=1);

namespace App\Domain\Home\Morning;

use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Home\Mail\MorningNoticeMail;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Manda el resumen de la mañana por donde la persona lo pidió en «Mis avisos» (0.89.0): al celular, con lo primero que hay que hacer; por
 * WhatsApp, en una línea, con la plantilla de avisos al equipo (`team_alert`) aprobada; y por correo, con cada punto y su botón. Si salió por
 * WhatsApp no manda además el correo. El correo sale por el de la plataforma, que no depende de lo que haya conectado el negocio; si no hay,
 * por el del negocio con la misma plantilla de avisos.
 */
final class MorningNoticeSender
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly PushNotifier $push, private readonly Branding $branding) {}

    /**
     * @param  array<string, bool|int|string>  $prefs  `NoticePreferences`, grupo `daily_summary`
     * @param  string  $day  la fecha en el negocio: con ella, un envío repetido no sale dos veces
     * @return bool si salió por algún lado
     */
    public function send(Workspace $workspace, User $user, array $prefs, ?NoticePreference $saved, MorningNotice $notice, string $day): bool
    {
        $brand = $this->branding->for($workspace);
        $home = rtrim((string) ($brand->panelUrl ?: config('app.url')), '/').'/w/'.$workspace->publicId();
        $sent = $prefs['push'] === true && $this->toPhone($workspace, $user, $notice);
        $phone = $prefs['whatsapp'] === true ? NoticePreferences::phone((string) $user->id, $saved) : null;
        if ($phone !== null && $this->byWhatsapp($workspace, $phone, $notice, $home, "home_daily:{$user->id}:{$day}:wa")) {
            return true;
        }
        if ($prefs['email'] !== true || filter_var($user->email, FILTER_VALIDATE_EMAIL) === false) {
            return $sent;
        }

        return (PlatformMail::available()
            ? $this->byEmail((string) $user->email, new MorningNoticeMail($workspace->name, $notice, $home, (int) $prefs['hour'], $brand))
            : $this->byOwnEmail($workspace, (string) $user->email, $notice, $home, "home_daily:{$user->id}:{$day}:mail")) || $sent;
    }

    private function toPhone(Workspace $workspace, User $user, MorningNotice $notice): bool
    {
        try {
            return $this->push->notify($workspace->id, (string) $user->id, new PushMessage(
                title: $notice->title(), url: '/w/'.$workspace->publicId().$notice->path(), body: $notice->detail(), tag: 'home:'.$workspace->publicId(),
            )) > 0;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function byWhatsapp(Workspace $workspace, string $phone, MorningNotice $notice, string $home, string $key): bool
    {
        $template = TemplateRef::resolve($workspace->id, 'whatsapp', null, TemplateRef::TEAM_ALERT);
        $line = $notice->line();

        return $template !== null && $this->dispatch($workspace, Channel::WhatsApp, $template, $phone, $key,
            ['titulo' => __('home.daily.title'), 'resumen' => $line, 'detalle' => $line, 'texto' => $line, 'url' => $home.$notice->path()]);
    }

    private function byEmail(string $to, MorningNoticeMail $mail): bool
    {
        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Sin el correo de la plataforma, por el del negocio. */
    private function byOwnEmail(Workspace $workspace, string $to, MorningNotice $notice, string $home, string $key): bool
    {
        $template = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        if ($template === null) {
            TemplateLibrary::install($workspace, TemplateRef::TEAM_ALERT, copy: true);
            $template = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        }

        return $template !== null && $this->dispatch($workspace, Channel::Email, $template, $to, $key,
            ['titulo' => $notice->subject(), 'resumen' => $notice->summary(), 'detalle' => $notice->todo(), 'texto' => $notice->line(), 'url' => $home.$notice->path()]);
    }

    /** @param array<string, string> $about */
    private function dispatch(Workspace $workspace, Channel $channel, string $template, string $to, string $key, array $about): bool
    {
        try {
            return $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: null, channel: $channel, kind: MessageKind::Utility, sourceType: 'system',
                templateId: $template, context: ['aviso' => $about], idempotencyKey: $key, to: $to,
            ))->sent();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
