<?php

declare(strict_types=1);

namespace App\Domain\Templates\Actions;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\NoticeTemplate;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * «Pedir la aprobación» de una plantilla de la biblioteca que la app usa para avisar (0.91.0 los casos, 0.92.0 las cotizaciones): la deja en Plantillas y la
 * manda a revisión de Meta. **Siempre lo pide una persona**, nunca se manda sola.
 *
 * Idempotente: si Meta ya la tiene no manda otra. Va el texto de la biblioteca o el que el negocio haya escrito en Plantillas. Lo que Meta rechazó se
 * corrige allá.
 */
final class RequestNoticeTemplate
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InstallLibraryTemplate $install, private readonly SubmitWhatsAppTemplate $submit) {}

    /**
     * @param  string  $key  la de la biblioteca
     * @param  Closure(): (Template|null)  $chosen  la que se usa hoy
     * @param  (Closure(Template): mixed)|null  $then  lo que sigue cuando se mandó, antes de que otro la pueda pedir: elegirla en los ajustes
     */
    public function handle(Workspace $workspace, string $key, Closure $chosen, ?string $userId, ?Closure $then = null): void
    {
        $lock = Cache::lock('igr:notice-template:'.$workspace->id.':'.$key, 60);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['template' => __('Ya la estamos enviando a Meta: espera unos segundos.')]);
        }
        try {
            $this->current->run($workspace, function () use ($workspace, $key, $chosen, $userId, $then): void {
                $sent = $this->send($workspace->refresh(), $key, $chosen(), $userId);
                if ($sent !== null && $then !== null) {
                    $then($sent);
                }
            });
        } finally {
            $lock->release();
        }
    }

    /** La que se mandó; null si Meta ya la tiene. */
    private function send(Workspace $workspace, string $key, ?Template $chosen, ?string $userId): ?Template
    {
        $status = NoticeTemplate::status($workspace, $chosen)['status'];
        if ($status === 'none') {
            throw ValidationException::withMessages(['template' => __('Conecta tu WhatsApp en Conexiones y vuelve aquí.')]);
        }
        if (! in_array($status, ['missing', WhatsAppApproval::OTHER_NUMBER], true)) {
            return null;
        }
        $template = $chosen ?? NoticeTemplate::installed($key);
        if ($template === null || ($status === 'missing' && $template->library_key === $key && $template->wa_compose === null)) {
            $made = $this->install->handle($workspace, $key, null, $userId);
            [$template, $result] = [$made['template'], $made['whatsapp'] ?? ['status' => 'failed']];
        } else {
            // Con el texto del negocio, o enlazada a la de un número que ya no está: va como nueva. Si Meta no la recibe, sigue como estaba.
            $template->wa_template_id = $status === WhatsAppApproval::OTHER_NUMBER ? null : $template->wa_template_id;
            $result = $this->submit->handle($workspace, $template, ChannelAccount::defaultFor(Channel::WhatsApp)?->publicId());
        }
        if (in_array($result['status'], ['failed', 'not_connected'], true)) {
            throw ValidationException::withMessages(['template' => $result['message'] ?? __('No pudimos enviarla a Meta. Inténtalo de nuevo.')]);
        }

        return $template;
    }
}
