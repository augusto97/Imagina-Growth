<?php

declare(strict_types=1);

namespace App\Domain\Templates\Library;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Instalar con un clic una plantilla de la biblioteca o de la galería (M08). Idempotente: la misma clave devuelve la
 * plantilla que ya tiene el espacio de trabajo (salvo que se pida otra copia).
 *
 * Las de WhatsApp quedan en borrador con el texto y el mapeo, y además, si el negocio tiene un número oficial activo
 * (Meta Cloud), se envían a revisión de Meta con su nombre `igr_<clave>` y su categoría, y la plantilla queda enlazada
 * con la de Meta (`wa_template_id`). Si en ese número ya existe una con ese nombre e idioma, se enlaza esa en lugar de
 * enviar otra. Los flujos la usan cuando Meta la aprueba (`TemplateRef::usableWhatsapp`). Un rechazo de Meta no borra
 * la plantilla: vuelve con el motivo para corregirla en el editor.
 *
 * Sin número oficial pero con un WhatsApp que no usa plantillas de Meta (Imagina Whats, Zender: 0.28.0, revisión M1),
 * no hay revisión que esperar: la plantilla queda enlazada a una local de ese número, lista para enviar, y al enviar se
 * compone como texto (`WaTemplateText::degrade`), igual que una aprobada por Meta en un número no oficial.
 */
final class InstallLibraryTemplate
{
    public function __construct(
        private readonly MetaCloudDriver $meta,
        private readonly RecordAuditLog $audit,
        private readonly CurrentWorkspace $current,
        private readonly DriverRegistry $drivers,
    ) {}

    /**
     * @return array{template: Template, created: bool, whatsapp: array{status: string, message?: string, wa_template_id?: string, wa_status?: string}|null}
     */
    public function handle(Workspace $workspace, string $key, ?string $industry = null, ?string $userId = null, bool $copy = false, bool $submit = true, ?string $account = null): array
    {
        $entry = TemplateLibrary::entry($key) ?? throw new \InvalidArgumentException(__('La plantilla «:key» no existe en la biblioteca.', ['key' => $key]));
        $template = TemplateLibrary::install($workspace, $key, $industry, $userId, $copy);
        $created = $template->wasRecentlyCreated;
        if ($entry['channel'] !== 'whatsapp') {
            return ['template' => $template, 'created' => $created, 'whatsapp' => null];
        }

        return $this->current->run($workspace, fn () => ['template' => $template, 'created' => $created, 'whatsapp' => $this->whatsapp($workspace, $entry, $template, $submit, $account)]);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{status: string, message?: string, wa_template_id?: string, wa_status?: string}
     */
    private function whatsapp(Workspace $workspace, array $entry, Template $template, bool $submit, ?string $accountId): array
    {
        if ($template->wa_template_id !== null) {
            $linked = WaTemplate::query()->find($template->wa_template_id);
            if ($linked !== null) {
                return ['status' => 'linked', 'wa_template_id' => $linked->publicId(), 'wa_status' => $linked->status];
            }
        }
        $account = $accountId !== null ? ChannelAccount::findByPublicId($accountId) : null;
        if ($accountId !== null && ($account === null || $account->provider !== 'meta_cloud' || ! $account->isConnected())) {
            throw ValidationException::withMessages(['account' => __('Elige un número de WhatsApp oficial activo.')]);
        }
        $account ??= ChannelAccount::query()->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->first();
        $compiled = WhatsAppLibrary::compile($entry, (string) $template->body_text);
        $language = WhatsAppLibrary::language($workspace->country);
        if ($account === null) {
            $plain = $accountId === null ? $this->withoutMetaTemplates() : null;
            if ($plain !== null) {
                return $this->local($workspace, $template, $plain, $compiled, $language);
            }

            return ['status' => 'not_connected', 'message' => __('Conecta un número de WhatsApp oficial para enviarla a revisión de Meta.')];
        }
        $wa = WaTemplate::query()->where('channel_account_id', $account->id)->where('name', $compiled['name'])->where('language', $language)->first();
        if ($wa === null) {
            if (! $submit) {
                return ['status' => 'ready_to_submit'];
            }
            if ($account->credential('waba_id') === null || $account->credential('access_token') === null) {
                return ['status' => 'failed', 'message' => __('El número de WhatsApp oficial no tiene completa la conexión con Meta: vuelve a conectarlo para enviar la plantilla a revisión.')];
            }
            $wa = new WaTemplate([
                'workspace_id' => $workspace->id, 'channel_account_id' => $account->id, 'name' => $compiled['name'], 'language' => $language,
                'category' => $compiled['category'], 'status' => 'PENDING', 'components' => WhatsAppLibrary::components($compiled),
            ]);
            try {
                [$metaId, $status] = $this->meta->submitTemplate($account, $wa);
            } catch (RuntimeException $e) {
                return ['status' => 'failed', 'message' => __('Meta no aceptó la plantilla: :msg', ['msg' => mb_substr($e->getMessage(), 0, 300)])];
            }
            $wa->fill(['meta_template_id' => $metaId, 'status' => $status, 'synced_at' => now()])->save();
            $this->audit->handle('wa_template.submitted', $wa, ['name' => $wa->name, 'category' => $wa->category, 'source' => 'library'], $workspace->id);
        }
        $template->forceFill(['wa_template_id' => $wa->id, 'variables' => $compiled['variables']])->save();

        return ['status' => $wa->wasRecentlyCreated ? 'submitted' : 'linked', 'wa_template_id' => $wa->publicId(), 'wa_status' => $wa->status];
    }

    /** Un número de WhatsApp activo que no usa plantillas de Meta (Imagina Whats, Zender), o null. */
    private function withoutMetaTemplates(): ?ChannelAccount
    {
        $accounts = ChannelAccount::query()->where('channel', 'whatsapp')->whereIn('status', ChannelAccount::CONNECTED)->orderByDesc('is_default')->orderBy('created_at')->get();
        foreach ($accounts as $account) {
            try {
                if (! $this->drivers->capabilitiesOf($account)->templates) {
                    return $account;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * La plantilla local de un número sin plantillas de Meta: lista para enviar sin revisión (sale como texto).
     *
     * @param  array{name: string, category: string, body: string, examples: list<string>, footer: string|null, buttons: list<array<string, mixed>>, variables: array{body: array<int, string>, buttons: array<int, string>}}  $compiled
     * @return array{status: string, wa_template_id: string, wa_status: string}
     */
    private function local(Workspace $workspace, Template $template, ChannelAccount $account, array $compiled, string $language): array
    {
        $wa = WaTemplate::query()->firstOrNew(['channel_account_id' => $account->id, 'name' => $compiled['name'], 'language' => $language]);
        $created = ! $wa->exists;
        $wa->fill(['workspace_id' => $workspace->id, 'category' => $compiled['category'], 'status' => 'APPROVED',
            'components' => WhatsAppLibrary::components($compiled), 'synced_at' => now()])->save();
        $template->forceFill(['wa_template_id' => $wa->id, 'variables' => $compiled['variables']])->save();
        if ($created) {
            $this->audit->handle('wa_template.local', $wa, ['name' => $wa->name, 'category' => $wa->category, 'source' => 'library', 'provider' => $account->provider], $workspace->id);
        }

        return ['status' => 'linked', 'wa_template_id' => $wa->publicId(), 'wa_status' => $wa->status];
    }
}
