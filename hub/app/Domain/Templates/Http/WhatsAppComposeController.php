<?php

declare(strict_types=1);

namespace App\Domain\Templates\Http;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Phone\Phone;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * El WhatsApp en una sola pantalla (0.28.0, revisión M2 y M9): «Enviar a Meta» desde el editor de Plantillas y
 * «Enviarme una prueba» al WhatsApp de quien la pide. Ver routes/api/templates.php.
 */
final class WhatsAppComposeController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * POST templates/{template}/whatsapp/submit {account?, acknowledge_category_warning?}: manda el texto del editor a
     * revisión de Meta (o lo deja listo con un WhatsApp no oficial). Responde la plantilla y `whatsapp_submission`
     * (`status` y `message` en palabras).
     */
    public function submit(Request $request, string $template, SubmitWhatsAppTemplate $submit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'account' => ['nullable', 'string', 'max:40'],
            'acknowledge_category_warning' => ['sometimes', 'boolean'],
        ]);
        $model = $this->find($template);
        if ($model->channel !== 'whatsapp') {
            throw ValidationException::withMessages(['channel' => __('Solo las plantillas de WhatsApp se envían a Meta.')]);
        }
        $workspace = $this->current->get();
        $result = $submit->handle($workspace, $model, $data['account'] ?? null, (bool) ($data['acknowledge_category_warning'] ?? false));
        $model->refresh();

        return response()->json(TemplatePresenter::full($model, TemplateChecks::run($model, $workspace)) + ['whatsapp_submission' => $result]);
    }

    /**
     * GET templates/{template}/whatsapp/numbers: los números entre los que se puede elegir y en qué va la plantilla en cada
     * uno (0.77.0): `APPROVED`, `PENDING`… o null si en la cuenta de Meta de ese número no está.
     */
    public function numbers(string $template): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($template);
        $sender = new WhatsAppSender($this->current->id());
        $data = [];
        foreach ($sender->numbers() as $i => $account) {
            if (WhatsAppSender::official($account)) {
                $version = $sender->version($account, $model->id);
                $data[] = ['id' => $account->publicId(), 'name' => $account->display_name, 'phone' => $account->identity, 'is_default' => $i === 0,
                    'status' => $version !== null ? strtoupper($version->status) : null];
            }
        }

        return response()->json(['data' => $data]);
    }

    /**
     * POST templates/{template}/test-whatsapp {to}: la plantilla con datos de ejemplo al WhatsApp de quien la pide, por
     * `MessageDispatcher` como prueba (`isTest`, transaccional: no cuenta como marketing ni gasta cupos de frecuencia;
     * queda registrada en los mensajes como prueba). Con un número oficial solo sale si Meta ya la aprobó.
     */
    public function test(Request $request, string $template, MessageDispatcher $dispatcher, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['to' => ['required', 'string', 'max:30']]);
        $workspace = $this->current->get();
        $country = strtoupper((string) ($workspace->getAttribute('country') ?? 'CO'));
        $to = Phone::toE164((string) $data['to'], $country !== '' ? $country : 'CO');
        if ($to === null) {
            throw ValidationException::withMessages(['to' => __('Escribe un número de WhatsApp válido, con el indicativo del país si no es de :country.', ['country' => $country])]);
        }
        $model = $this->find($template);
        if ($model->channel !== 'whatsapp') {
            throw ValidationException::withMessages(['channel' => __('Esta prueba es solo para plantillas de WhatsApp.')]);
        }
        $issue = WhatsAppApproval::issue($workspace->id, (string) $model->id);
        if ($issue !== null) {
            return response()->json(['sent' => false, 'to' => Pii::maskString($to), 'message' => self::notYet($issue['code'], $issue['message'])]);
        }
        $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
        $result = $dispatcher->dispatch(new OutboundMessage(
            $workspace->id, null, Channel::WhatsApp, MessageKind::Transactional, 'system',
            templateId: (string) $model->id,
            context: $sample,
            to: $to, isTest: true,
        ));
        $sent = $result->status === DispatchResult::QUEUED;
        if ($sent) {
            $audit->handle('template.whatsapp_test_sent', $model, ['to' => Pii::maskString($to)], $workspace->id);
        }

        return response()->json(['sent' => $sent, 'to' => Pii::maskString($to), 'message' => $sent
            ? __('Llega en uno o dos minutos a tu WhatsApp. Los datos son de ejemplo y la prueba no cuenta como mensaje de marketing.')
            : self::problem((string) $result->reason)]);
    }

    /** Por qué no sale todavía la prueba, en palabras. */
    private static function notYet(string $code, string $message): string
    {
        return match ($code) {
            WhatsAppApproval::NOT_LINKED => __('Primero envíala a Meta: la prueba sale cuando Meta la apruebe.'),
            WhatsAppApproval::PENDING => __('Meta la está revisando: la prueba sale cuando la apruebe (suele tardar minutos, a veces hasta 24 horas).'),
            default => $message,
        };
    }

    private static function problem(string $reason): string
    {
        return match ($reason) {
            PolicyDecision::CHANNEL_UNAVAILABLE => __('No hay un WhatsApp conectado para enviar. Conéctalo en Configuración → Conexiones → WhatsApp.'),
            'template_error' => __('La plantilla tiene un error y no se pudo armar el mensaje. Revisa el texto y los datos.'),
            default => __('No se pudo enviar la prueba (:reason). Intenta de nuevo en unos minutos.', ['reason' => $reason !== '' ? $reason : '—']),
        };
    }

    private function find(string $publicId): Template
    {
        return Template::findByPublicId($publicId) ?? abort(404);
    }
}
