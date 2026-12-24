<?php

declare(strict_types=1);

namespace App\Domain\Cases\Actions;

use App\Domain\Cases\Support\CaseNews;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * «Pedir la aprobación» de «Novedad de tu caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): la deja en Plantillas, la manda a revisión de
 * Meta y la elige para avisarles a los clientes por WhatsApp. **Siempre lo pide una persona**, nunca se manda sola.
 *
 * Idempotente: si Meta ya la tiene no manda otra. Va el texto de la biblioteca o el que el negocio haya escrito en Plantillas. Lo que Meta
 * rechazó se corrige allá.
 */
final class PrepareCaseTemplate
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InstallLibraryTemplate $install, private readonly SubmitWhatsAppTemplate $submit) {}

    public function handle(Workspace $workspace, ?string $userId): void
    {
        $lock = Cache::lock('igr:case-template:'.$workspace->id, 60);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['template' => __('Ya la estamos enviando a Meta: espera unos segundos.')]);
        }
        try {
            $this->current->run($workspace, fn () => $this->send($workspace->refresh(), $userId));
        } finally {
            $lock->release();
        }
    }

    private function send(Workspace $workspace, ?string $userId): void
    {
        $status = CaseNews::whatsApp($workspace)['status'];
        if ($status === 'none') {
            throw ValidationException::withMessages(['template' => __('Conecta tu WhatsApp en Conexiones y vuelve aquí.')]);
        }
        if (! in_array($status, ['missing', WhatsAppApproval::OTHER_NUMBER], true)) {
            return;
        }
        $template = CaseNews::template($workspace) ?? Template::query()->inLibrary()->where('library_key', CaseNews::TEMPLATE)->where('status', '!=', 'archived')->oldest()->first();
        if ($template === null || ($status === 'missing' && $template->library_key === CaseNews::TEMPLATE && $template->wa_compose === null)) {
            $made = $this->install->handle($workspace, CaseNews::TEMPLATE, null, $userId);
            [$template, $result] = [$made['template'], $made['whatsapp'] ?? ['status' => 'failed']];
        } else {
            // Con el texto del negocio, o enlazada a la de un número que ya no está: va como nueva. Si Meta no la recibe, sigue como estaba.
            $template->wa_template_id = $status === WhatsAppApproval::OTHER_NUMBER ? null : $template->wa_template_id;
            $result = $this->submit->handle($workspace, $template, ChannelAccount::defaultFor(Channel::WhatsApp)?->publicId());
        }
        if (in_array($result['status'], ['failed', 'not_connected'], true)) {
            throw ValidationException::withMessages(['template' => $result['message'] ?? __('No pudimos enviarla a Meta. Inténtalo de nuevo.')]);
        }
        CaseSettings::save($workspace, ['template' => $template->publicId()]);
    }
}
