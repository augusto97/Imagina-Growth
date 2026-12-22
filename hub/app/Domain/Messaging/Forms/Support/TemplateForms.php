<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Support;

use App\Domain\Messaging\Forms\Actions\PublishChatForm;
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El botón «Abrir un formulario» de una plantilla de WhatsApp (0.81.0, modulos.md M11): cotizar o calificar también con la
 * ventana de 24 h cerrada, desde una campaña o una automatización.
 *
 * - Al crear la plantilla se publica el formulario en ese número (`PublishChatForm`) y la plantilla guarda qué abre
 *   (`wa_templates.form`): la respuesta se lee con las preguntas de ese momento aunque después cambien.
 * - Al enviar, cada persona recibe su propio `flow_token` (el ID público del `ChatFormSend`): así su respuesta cotiza o
 *   califica igual que un formulario mandado desde el chat.
 *
 * Agendar no va en una plantilla: los horarios quedarían fijos desde el envío y la persona la puede abrir días después.
 * Para eso está el enlace personal de la agenda (0.79.0).
 *
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/flows/guides/flows-templates
 */
final class TemplateForms
{
    public const KINDS = ['quote', 'qualify'];

    public function __construct(private readonly ChatForms $forms, private readonly PublishChatForm $publish) {}

    /**
     * Publica el formulario del botón y le pone su `flow_id`.
     *
     * @param  array<string, mixed>  $data  lo que llegó del editor (`buttons.*.form` = {kind, source})
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null} los datos con el `flow_id` y lo que guarda la plantilla
     *
     * @throws ChatFormFailed
     */
    public function prepare(Workspace $workspace, ChannelAccount $account, array $data): array
    {
        $form = null;
        foreach ((array) ($data['buttons'] ?? []) as $i => $button) {
            if (strtoupper((string) ($button['type'] ?? '')) !== 'FLOW') {
                continue;
            }
            if ($form !== null) {
                throw new ChatFormFailed(__('Solo un formulario por plantilla.'), 'many');
            }
            $kind = (string) ($button['form']['kind'] ?? '');
            $source = (string) ($button['form']['source'] ?? '');
            if (! in_array($kind, self::KINDS, true) || $source === '') {
                throw new ChatFormFailed(__('Elige el formulario que abre el botón.'), 'source');
            }
            if (! $this->forms->accountReady($account)) {
                throw new ChatFormFailed(__('Los formularios solo salen por un número oficial de WhatsApp conectado.'), 'channel');
            }
            if (! $this->forms->allowed($workspace, $kind)) {
                throw new ChatFormFailed(__('Tu plan no incluye este formulario.'), 'plan');
            }
            $built = ChatForms::built($workspace, $kind, $source);
            $published = $this->publish->handle($account, $kind, $built['source_id'], $built['json']);
            $data['buttons'][$i]['flow_id'] = (string) $published->meta_flow_id;
            $form = ['flow_id' => (string) $published->meta_flow_id, 'wa_form_id' => $published->id, 'kind' => $kind, 'source_id' => $built['source_id']] + $built['data'];
        }

        return [$data, $form];
    }

    /** ¿Alguna plantilla abre ese formulario? Entonces no se retira en Meta: uno retirado ya no se puede enviar. */
    public static function uses(string $flowId): bool
    {
        return WaTemplate::query()->where('form->flow_id', $flowId)->where('status', '!=', 'DELETED')->exists();
    }

    /**
     * Le pone al botón del formulario el `flow_token` de esta persona y deja el envío registrado. Sin formulario propio (lo
     * crearon en Meta) queda el `unused` de siempre y su respuesta solo se ve en el chat.
     *
     * @param  list<array<string, mixed>>  $components  los de la Cloud API, ya armados
     * @return list<array<string, mixed>>
     */
    public static function attach(array $components, ChannelAccount $account, string $name, string $language, string $contactId, string $messageId): array
    {
        foreach ($components as $i => $component) {
            if (($component['sub_type'] ?? null) !== 'flow') {
                continue;
            }
            $template = WaTemplate::query()->where('channel_account_id', $account->id)->where('name', $name)->where('language', $language)->first();
            // Otro número de la misma cuenta de Meta comparte la plantilla: el formulario es el mismo.
            $form = $template === null ? null : ($template->form ?? ($template->meta_template_id !== null
                ? WaTemplate::query()->where('meta_template_id', $template->meta_template_id)->whereNotNull('form')->first()?->form : null));
            if (! is_array($form) || ! is_string($form['wa_form_id'] ?? null)) {
                continue;
            }
            $send = ChatFormSend::query()->create([
                'workspace_id' => $account->workspace_id, 'conversation_id' => null, 'contact_id' => $contactId, 'wa_form_id' => $form['wa_form_id'],
                'kind' => (string) $form['kind'], 'source_id' => $form['source_id'] ?? null, 'message_id' => $messageId,
                'data' => ['title' => $form['title'] ?? '', 'fields' => $form['fields'] ?? []], 'status' => ChatFormSend::SENT, 'actor' => 'auto',
            ]);
            $components[$i]['parameters'] = [['type' => 'action', 'action' => ['flow_token' => $send->publicId()]]];
        }

        return $components;
    }
}
