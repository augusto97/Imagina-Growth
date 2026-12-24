<?php

declare(strict_types=1);

namespace App\Domain\Templates\Actions;

use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\HeaderSampleFailed;
use App\Domain\Messaging\Support\WaTemplateBuilder;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * «Enviar a Meta» desde el editor de Plantillas (0.28.0, revisión M2): una sola pantalla para escribir una plantilla de
 * WhatsApp y mandarla a revisión. El texto con variables (`body_text`, Liquid) se compila como las de la biblioteca
 * (`WhatsAppLibrary::compile`: una `{{n}}` por expresión con su ejemplo) y el pie y los botones salen de `wa_compose`
 * (o, en una de la biblioteca que no se tocó, de su entrada en library.json).
 *
 * - Sin plantilla de Meta enlazada: se crea en el número oficial (el elegido o el principal) con el nombre `igr_…`
 *   (libre en ese número) y queda enlazada con su mapeo de variables.
 * - Enlazada y con el texto cambiado: se edita en Meta y vuelve a revisión (Meta no deja editar mientras revisa).
 * - Aprobada y con el texto cambiado (0.78.0): editarla la sacaría de servicio mientras Meta revisa, y las automatizaciones
 *   que la usan dejarían de escribir. El cambio va como otra plantilla y la reemplaza al aprobarse (`SwitchWaTemplate`).
 * - Aprobada en un número y pedida para otro de otra cuenta de Meta (0.77.0): se manda la misma allá, sin tocar la primera.
 * - Sin número oficial: si el negocio solo tiene WhatsApp no oficial (Imagina Whats, Zender) no hay nada que enviar:
 *   el texto queda listo para usar (`WhatsAppApproval::textOnly`). Si no hay ningún WhatsApp, se pide conectarlo.
 * - Llamadas de WhatsApp (0.36.0): el botón «Llamar por WhatsApp» (`VOICE_CALL`) y «Pedir permiso para llamar»
 *   (`call_permission`) de `wa_compose` van a Meta con las reglas de `WaTemplateBuilder` y solo por un número que recibe
 *   llamadas (`CallingAccount::guardTemplate`). Con WhatsApp no oficial no salen: el texto queda listo sin ellos.
 *
 * Nunca se envía ni se activa nada con una plantilla que Meta no aprobó: esto solo la manda a revisión.
 */
final class SubmitWhatsAppTemplate
{
    public function __construct(private readonly MetaCloudDriver $meta, private readonly RecordAuditLog $audit) {}

    /**
     * @return array{status: string, message: string, wa_template_id?: string, wa_status?: string}
     */
    public function handle(Workspace $workspace, Template $template, ?string $accountId = null, bool $acknowledgeCategory = false): array
    {
        if ($template->channel !== 'whatsapp') {
            throw new \InvalidArgumentException('Solo las plantillas de WhatsApp se envían a Meta.');
        }
        $text = trim((string) $template->body_text);
        $linked = $template->wa_template_id !== null ? WaTemplate::query()->find($template->wa_template_id) : null;
        if ($text === '' && $accountId !== null && $linked !== null && $linked->isApproved() && ($account = $this->account($accountId)) !== null) {
            return $this->copyTo($workspace, $template, $linked, $account);
        }
        if ($text === '') {
            throw ValidationException::withMessages(['body_text' => __('Escribe el texto del mensaje antes de enviarlo a Meta.')]);
        }
        if (($missing = TemplateChecks::missing($template)) !== null) {
            throw ValidationException::withMessages(['body_text' => $missing]);
        }
        if (str_contains($text, '{%')) {
            throw ValidationException::withMessages(['body_text' => __('Meta no acepta listas en una plantilla (como los productos del carrito): usa datos sueltos, como el total o el enlace del carrito.')]);
        }
        $compiled = WhatsAppLibrary::compile($this->entry($template), $text);
        $problems = WhatsAppTemplateRules::check($compiled['body']);
        if ($problems !== []) {
            throw ValidationException::withMessages(['body_text' => implode(' ', array_map(fn (string $p) => self::inWords($p), $problems))]);
        }
        $components = WhatsAppLibrary::components($compiled);
        $words = WaTemplateBuilder::marketingWords($compiled['category'], $components);
        if ($words !== [] && ! $acknowledgeCategory) {
            throw ValidationException::withMessages(['category' => __('Esta plantilla parece de marketing (:words). Disfrazar marketing de utilidad está prohibido por Meta y puede bloquear el número. Confirma que es una plantilla de utilidad o cámbiala a marketing.', ['words' => implode(', ', $words)])]);
        }

        // El mensaje propio de una campaña no: su campaña espera la aprobación del texto nuevo (0.28.0).
        $home = $linked !== null && ! $template->isCampaignMessage() && ($linked->isApproved() || $template->wa_next_template_id !== null) ? $this->home($linked) : null;
        $account = $accountId === null && $home !== null ? $home : $this->account($accountId);
        if ($account === null) {
            if (! WhatsAppApproval::textOnly($workspace->id)) {
                return ['status' => 'not_connected', 'message' => __('Conecta un número de WhatsApp oficial para enviarla a revisión de Meta.')];
            }
            // Sin Meta de por medio queda lista: las automatizaciones la toman por su clave (`TemplateRef::usableWhatsapp`).
            if ($template->status === 'draft') {
                $template->forceFill(['status' => 'ready'])->save();
            }

            return ['status' => 'text_only', 'message' => WaTemplateBuilder::usesCalling($components)
                ? __('Tu WhatsApp no es el oficial de Meta: no hace falta aprobación. El texto ya está listo para usar, sin el botón de llamar ni el permiso para llamar: esos van solo con un número oficial que tenga las llamadas activas.')
                : __('Tu WhatsApp no es el oficial de Meta: no hace falta aprobación. El texto ya está listo para usar.')];
        }
        CallingAccount::guardTemplate($account, $components, 'wa_compose');

        if ($home !== null) {
            // Desde el número de otra cuenta de Meta se pide la que sale hoy; el cambio va primero por donde ya se usa.
            return $home->id === $account->id || $home->credential('waba_id') === $account->credential('waba_id')
                ? $this->change($workspace, $template, $home, $linked, $compiled, $components)
                : $this->copyTo($workspace, $template, $linked, $account);
        }

        // Una aprobada que también usa otra plantilla (la copia de una campaña, 0.62.0) no se edita: con otro texto se
        // crea una nueva para esta, y la otra sigue con la suya.
        $shared = $linked !== null && $linked->components !== $components
            && Template::query()->where('wa_template_id', $linked->id)->whereKeyNot($template->id)->exists();
        if ($linked !== null && $linked->channel_account_id === $account->id && ! $shared) {
            return $this->resubmit($workspace, $template, $account, $linked, $components, $compiled['variables']);
        }
        if ($accountId !== null && $linked !== null && $linked->isApproved() && WhatsAppSender::content($linked->components) === WhatsAppSender::content($components)) {
            return $this->copyTo($workspace, $template, $linked, $account);
        }

        $wa = $this->submitNew($workspace, $account, $compiled, $components);
        if (is_string($wa)) {
            return ['status' => 'failed', 'message' => $wa];
        }
        $template->forceFill(['wa_template_id' => $wa->id, 'variables' => $compiled['variables']])->save();
        $this->audit->handle('wa_template.submitted', $wa, ['name' => $wa->name, 'category' => $wa->category, 'source' => 'editor'], $workspace->id);

        return ['status' => 'submitted', 'message' => __('Enviada a Meta. Suele revisarla en minutos; te avisamos aquí cuando la apruebe.'), 'wa_template_id' => $wa->publicId(), 'wa_status' => $wa->status];
    }

    /**
     * Lo que se mandaría a Meta con el texto de ahora: para saber si ya hay una aprobada que dice lo mismo (0.94.0, `PlainMessage`).
     *
     * @return array{components: list<array<string, mixed>>, variables: array{body: array<int, string>, buttons: array<int, string>}}
     */
    public function compiled(Template $template): array
    {
        $compiled = WhatsAppLibrary::compile($this->entry($template), trim((string) $template->body_text));

        return ['components' => WhatsAppLibrary::components($compiled), 'variables' => $compiled['variables']];
    }

    /**
     * El cambio de una aprobada (0.78.0): la enlazada sigue saliendo y el texto nuevo espera la aprobación aparte. Si Meta
     * rechazó el cambio anterior, se corrige ese mismo; si el texto volvió a ser el de la aprobada, el cambio se descarta.
     *
     * @param  array{name: string, category: string, body: string, examples: list<string>, footer: string|null, buttons: list<array<string, mixed>>, variables: array{body: array<int, string>, buttons: array<int, string>}, ...}  $compiled
     * @param  list<array<string, mixed>>  $components
     * @return array{status: string, message: string, wa_template_id?: string, wa_status?: string}
     */
    private function change(Workspace $workspace, Template $template, ChannelAccount $account, WaTemplate $linked, array $compiled, array $components): array
    {
        $same = fn (WaTemplate $wa): bool => WhatsAppSender::content($wa->components) === WhatsAppSender::content($components);
        if ($same($linked)) {
            $template->forceFill(['variables' => $compiled['variables'], 'wa_next_template_id' => null, 'wa_next_variables' => null])->save();

            return ['status' => 'unchanged', 'message' => __('Meta ya tiene este mismo texto.'), 'wa_template_id' => $linked->publicId(), 'wa_status' => $linked->status];
        }
        $next = $template->wa_next_template_id !== null ? WaTemplate::query()->find($template->wa_next_template_id) : null;
        $status = strtoupper((string) $next?->status);
        if ($next !== null && in_array($status, ['PENDING', 'IN_APPEAL'], true)) {
            if (! $same($next)) {
                throw ValidationException::withMessages(['body_text' => __('Meta todavía está revisando la versión anterior: espera su respuesta para cambiarla.')]);
            }
            $template->forceFill(['wa_next_variables' => $compiled['variables']])->save();

            return ['status' => 'unchanged', 'message' => __('Meta ya está revisando este texto.'), 'wa_template_id' => $next->publicId(), 'wa_status' => $next->status];
        }
        if ($next !== null && $status === 'REJECTED' && $next->channel_account_id === $account->id) {
            $result = $this->resubmit($workspace, $template, $account, $next, $components, $compiled['variables'], 'wa_next_variables');

            return $result['status'] === 'resubmitted' ? ['status' => 'change_submitted', 'message' => self::changeSent()] + $result : $result;
        }

        $wa = $this->submitNew($workspace, $account, $compiled, $components);
        if (is_string($wa)) {
            return ['status' => 'failed', 'message' => $wa];
        }
        // A veces Meta la aprueba en la misma respuesta: no hay nada que esperar.
        $template->forceFill($wa->isApproved()
            ? ['wa_template_id' => $wa->id, 'variables' => $compiled['variables']]
            : ['wa_next_template_id' => $wa->id, 'wa_next_variables' => $compiled['variables']])->save();
        $this->audit->handle('wa_template.submitted', $wa, ['name' => $wa->name, 'category' => $wa->category, 'source' => 'change'], $workspace->id);

        return ['status' => 'change_submitted', 'message' => self::changeSent(), 'wa_template_id' => $wa->publicId(), 'wa_status' => $wa->status];
    }

    /** ¿Meta ya tiene este mismo texto, aprobado o en revisión? (0.94.0) */
    public function sent(Template $template): bool
    {
        $id = $template->wa_next_template_id ?? $template->wa_template_id;
        $wa = $id === null ? null : WaTemplate::query()->find($id);
        $text = trim((string) $template->body_text);

        return $wa !== null && ($text === '' || WhatsAppSender::content($wa->components) === WhatsAppSender::content(WhatsAppLibrary::components(WhatsAppLibrary::compile($this->entry($template), $text))));
    }

    private static function changeSent(): string
    {
        return __('Enviamos el cambio a Meta. Mientras lo revisa sigue saliendo el mensaje de antes; cuando lo apruebe, se cambia solo.');
    }

    /**
     * La crea en Meta y aquí, o el motivo en palabras si Meta no la aceptó.
     *
     * @param  array{name: string, category: string, ...}  $compiled
     * @param  list<array<string, mixed>>  $components
     */
    private function submitNew(Workspace $workspace, ChannelAccount $account, array $compiled, array $components): WaTemplate|string
    {
        $language = WhatsAppLibrary::language($workspace->country);
        $wa = new WaTemplate([
            'workspace_id' => $workspace->id, 'channel_account_id' => $account->id, 'name' => $this->freeName($account, $compiled['name'], $language),
            'language' => $language, 'category' => $compiled['category'], 'status' => 'PENDING', 'components' => $components,
        ]);
        try {
            [$metaId, $status] = $this->meta->submitTemplate($account, $wa);
        } catch (HeaderSampleFailed|RuntimeException $e) {
            return __('Meta no aceptó la plantilla: :msg', ['msg' => mb_substr($e->getMessage(), 0, 300)]);
        }
        $wa->fill(['meta_template_id' => $metaId, 'status' => $status, 'synced_at' => now()])->save();

        return $wa;
    }

    /**
     * La aprobada, sin cambios, a revisión en la cuenta de otro número (0.77.0). La plantilla sigue enlazada con la que ya
     * tenía, así lo que sale por el primer número no se detiene; `WhatsAppSender::version` encuentra la nueva por su texto.
     *
     * @return array{status: string, message: string, wa_template_id?: string, wa_status?: string}
     */
    private function copyTo(Workspace $workspace, Template $template, WaTemplate $linked, ChannelAccount $account): array
    {
        $there = (new WhatsAppSender($workspace->id))->version($account, $template->id);
        if ($there !== null && in_array(strtoupper($there->status), ['APPROVED', 'PENDING', 'IN_APPEAL'], true)) {
            return ['status' => 'unchanged', 'message' => __('Meta ya tiene este mismo texto.'), 'wa_template_id' => $there->publicId(), 'wa_status' => $there->status];
        }
        CallingAccount::guardTemplate($account, $linked->components, 'wa_compose');
        $wa = new WaTemplate(['workspace_id' => $workspace->id, 'channel_account_id' => $account->id, 'name' => $this->freeName($account, $linked->name, $linked->language),
            'language' => $linked->language, 'category' => $linked->category, 'status' => 'PENDING', 'components' => $linked->components]);
        try {
            [$metaId, $status] = $this->meta->submitTemplate($account, $wa);
        } catch (HeaderSampleFailed|RuntimeException $e) {
            return ['status' => 'failed', 'message' => __('Meta no aceptó la plantilla: :msg', ['msg' => mb_substr($e->getMessage(), 0, 300)])];
        }
        $wa->fill(['meta_template_id' => $metaId, 'status' => $status, 'synced_at' => now()])->save();
        $this->audit->handle('wa_template.submitted', $wa, ['name' => $wa->name, 'category' => $wa->category, 'source' => 'other_number'], $workspace->id);

        return ['status' => 'submitted', 'message' => __('Enviada a Meta. Suele revisarla en minutos; te avisamos aquí cuando la apruebe.'), 'wa_template_id' => $wa->publicId(), 'wa_status' => $wa->status];
    }

    /**
     * @param  list<array<string, mixed>>  $components
     * @param  array{body: array<int, string>, buttons: array<int, string>}  $variables
     * @param  string  $column  `wa_next_variables` si es el cambio de una aprobada (0.78.0)
     * @return array{status: string, message: string, wa_template_id: string, wa_status: string}
     */
    private function resubmit(Workspace $workspace, Template $template, ChannelAccount $account, WaTemplate $linked, array $components, array $variables, string $column = 'variables'): array
    {
        if ($linked->components === $components) {
            $template->forceFill([$column => $variables])->save();

            return ['status' => 'unchanged', 'message' => __('Meta ya tiene este mismo texto.'), 'wa_template_id' => $linked->publicId(), 'wa_status' => $linked->status];
        }
        if (in_array(strtoupper($linked->status), ['PENDING', 'IN_APPEAL'], true)) {
            throw ValidationException::withMessages(['body_text' => __('Meta todavía está revisando la versión anterior: espera su respuesta para cambiarla.')]);
        }
        try {
            $this->meta->editTemplate($account, $linked, $components);
        } catch (HeaderSampleFailed|RuntimeException $e) {
            return ['status' => 'failed', 'message' => __('Meta no aceptó el cambio: :msg', ['msg' => mb_substr($e->getMessage(), 0, 300)]), 'wa_template_id' => $linked->publicId(), 'wa_status' => $linked->status];
        }
        $linked->forceFill(['components' => $components, 'status' => 'PENDING', 'rejected_reason' => null, 'synced_at' => now()])->save();
        $template->forceFill([$column => $variables])->save();
        $this->audit->handle('wa_template.edited', $linked, ['name' => $linked->name, 'source' => 'editor'], $workspace->id);

        return ['status' => 'resubmitted', 'message' => __('Enviamos el cambio a Meta: la revisa de nuevo y te avisamos aquí cuando la apruebe.'), 'wa_template_id' => $linked->publicId(), 'wa_status' => 'PENDING'];
    }

    /**
     * La «entrada» que compila: la de la biblioteca (nombre `igr_<clave>`, pie y botones de library.json) si es una de la
     * biblioteca que no se tocó; si no, el nombre sale del de la plantilla y el pie y los botones de `wa_compose`.
     *
     * @return array<string, mixed>
     */
    private function entry(Template $template): array
    {
        $library = $template->library_key !== null ? TemplateLibrary::entry($template->library_key) : null;
        $category = in_array($template->category, ['utility', 'transactional'], true) ? 'utility' : 'marketing';
        if ($library !== null && $library['channel'] === 'whatsapp' && $template->wa_compose === null) {
            return ['category' => $category] + $library;
        }
        $compose = self::compose($template);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::ascii(mb_strtolower($template->name))), '_');

        return [
            'key' => 'wa_'.($slug !== '' ? mb_substr($slug, 0, 40) : 'mensaje'),
            'category' => $category,
            'whatsapp' => [
                'name' => 'igr_'.($slug !== '' ? mb_substr($slug, 0, 40) : 'mensaje'),
                'footer' => $compose['footer'],
                'buttons' => array_map(fn (array $b) => array_filter([
                    'type' => $b['type'], 'text' => $b['text'],
                    'value' => $b['type'] === 'URL' ? ($b['url'] ?? null) : null,
                    'payload' => $b['type'] === 'QUICK_REPLY' ? ($b['payload'] ?? null) : null,
                    'ttl_days' => $b['type'] === 'VOICE_CALL' ? ($b['ttl_days'] ?? null) : null,
                ], fn ($v) => $v !== null), $compose['buttons']),
                'call_permission' => $compose['call_permission'],
            ],
        ];
    }

    /**
     * Pie y botones de una de WhatsApp (los del editor o, si nunca se tocaron, los de su entrada de la biblioteca). Desde la
     * 0.36.0 también el botón «Llamar por WhatsApp» (`VOICE_CALL`, con `ttl_days` opcional) y `call_permission`.
     *
     * @return array{footer: string|null, buttons: list<array{type: string, text: string, url?: string, payload?: string, ttl_days?: int}>, call_permission: bool}
     */
    public static function compose(Template $template): array
    {
        $raw = $template->wa_compose;
        if ($raw === null && $template->library_key !== null && ($entry = TemplateLibrary::entry($template->library_key)) !== null && $entry['channel'] === 'whatsapp') {
            $spec = (array) ($entry['whatsapp'] ?? []);
            $raw = ['footer' => $spec['footer'] ?? null, 'buttons' => array_map(fn ($b) => array_filter([
                'type' => strtoupper((string) (((array) $b)['type'] ?? 'QUICK_REPLY')), 'text' => (string) (((array) $b)['text'] ?? ''),
                'url' => is_string(((array) $b)['value'] ?? null) ? ((array) $b)['value'] : null,
                'payload' => is_string(((array) $b)['payload'] ?? null) ? ((array) $b)['payload'] : null,
            ], fn ($v) => $v !== null), (array) ($spec['buttons'] ?? []))];
        }
        $buttons = [];
        foreach (array_slice((array) ($raw['buttons'] ?? []), 0, 3) as $b) {
            $b = (array) $b;
            $type = match (strtoupper((string) ($b['type'] ?? ''))) {
                'URL' => 'URL',
                'VOICE_CALL' => 'VOICE_CALL',
                default => 'QUICK_REPLY',
            };
            $text = mb_substr(trim((string) ($b['text'] ?? '')), 0, $type === 'VOICE_CALL' ? WaTemplateBuilder::VOICE_CALL_TEXT_MAX : 25);
            if ($text === '') {
                continue;
            }
            $buttons[] = array_filter(['type' => $type, 'text' => $text, 'url' => $type === 'URL' ? trim((string) ($b['url'] ?? '')) : null,
                'payload' => $type === 'QUICK_REPLY' && is_string($b['payload'] ?? null) ? $b['payload'] : null,
                'ttl_days' => $type === 'VOICE_CALL' && is_numeric($b['ttl_days'] ?? null) ? (int) $b['ttl_days'] : null], fn ($v) => $v !== null);
        }
        $footer = trim((string) ($raw['footer'] ?? ''));

        return ['footer' => $footer !== '' ? mb_substr($footer, 0, 60) : null, 'buttons' => $buttons, 'call_permission' => ($raw['call_permission'] ?? false) === true];
    }

    private function account(?string $accountId): ?ChannelAccount
    {
        if ($accountId !== null) {
            $account = ChannelAccount::findByPublicId($accountId);
            if ($account === null || $account->provider !== 'meta_cloud' || ! $account->isConnected()) {
                throw ValidationException::withMessages(['account' => __('Elige un número de WhatsApp oficial activo.')]);
            }

            return $account;
        }

        return ChannelAccount::query()->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)
            ->orderByDesc('is_default')->orderBy('created_at')->first();
    }

    /** El número oficial de la cuenta donde está la enlazada, si sigue conectado. */
    private function home(WaTemplate $linked): ?ChannelAccount
    {
        return ChannelAccount::query()->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)->find($linked->channel_account_id);
    }

    /** Un nombre libre en ese número (Meta no deja dos con el mismo nombre e idioma). */
    private function freeName(ChannelAccount $account, string $name, string $language): string
    {
        $base = mb_substr($name, 0, 480);
        $candidate = $base;
        for ($i = 2; WaTemplate::query()->where('channel_account_id', $account->id)->where('name', $candidate)->where('language', $language)->exists(); $i++) {
            $candidate = $base.'_'.$i;
        }

        return $candidate;
    }

    /** Las reglas de Meta hablan de `{{1}}`; en el editor las variables son datos con nombre. */
    private static function inWords(string $problem): string
    {
        return str_replace(['{{1}}', 'variables numeradas, como'], [__('un dato'), __('datos del selector, como')], $problem);
    }
}
