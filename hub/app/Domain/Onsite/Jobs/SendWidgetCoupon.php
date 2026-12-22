<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Jobs;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Graph\Filters;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Onsite\Actions\ConfirmDoubleOptIn;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Reviews\Support\ChannelCascade;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El cupón de un formulario del sitio por el canal que la persona dejó (0.78.0, modulos.md M12): ya lo vio en la pantalla
 * y le queda guardado en su correo o su WhatsApp.
 *
 * - Es marketing (cumplimiento.md §4.1): sale por el despachador, solo con consentimiento de ese canal, en el horario
 *   legal y dentro de la frecuencia; si la política lo aplaza se vuelve a intentar entonces, mientras el cupón sirva.
 * - Lleva las plantillas de bienvenida de la biblioteca (por WhatsApp, solo si Meta ya la aprobó), que hablan de la
 *   primera compra: a quien ya compró no se le escribe.
 * - Si la persona entra a un flujo que entrega el cupón (la bienvenida, que reutiliza este mismo), lo manda el flujo.
 */
final class SendWidgetCoupon implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que se espera a que la persona entre al flujo que reparte el cupón. */
    private const FLOW_WAIT_MINUTES = 10;

    private const MAX_ROUNDS = 8;

    public int $tries = 3;

    /** @param  list<string>  $channels  whatsapp y email, en el orden en que se intentan */
    public function __construct(public string $workspaceIdValue, public string $widgetId, public string $contactId, public array $channels, public int $round = 0)
    {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CurrentWorkspace $current, ChannelCascade $cascade, TriggerIndex $triggers): void
    {
        $workspace = $current->get();
        $widget = OnsiteWidget::query()->find($this->widgetId);
        $contact = ConfirmDoubleOptIn::canonical($this->contactId);
        $capture = $widget !== null && $contact !== null ? WidgetCoupons::capture($widget, $contact) : null;
        $coupon = WidgetCoupons::usable($capture);
        if ($widget === null || $contact === null || $capture === null || $coupon === null || $this->round >= self::MAX_ROUNDS || WidgetCoupons::hasBought($contact)) {
            return;
        }
        if ($this->round === 0 && $this->flowMayDeliver($triggers, $widget)) {
            $this->again(CarbonImmutable::now()->addMinutes(self::FLOW_WAIT_MINUTES));

            return;
        }
        if ($this->flowDelivers($widget, $contact, $capture)) {
            return;
        }
        $result = $cascade->send(
            $workspace, $contact->id, $this->channels, ['whatsapp' => TemplateRef::resolve($workspace->id, 'whatsapp', null, 'wa_welcome_coupon')], 'welcome_1',
            MessageKind::Marketing, $widget->publicId(), ['cupon' => array_filter([
                'codigo' => $coupon->code,
                'descuento' => CampaignCoupon::discount($coupon->kind, $coupon->amount, (string) ($workspace->currency ?: 'COP')),
                'vence' => $coupon->expires_at?->copy()->setTimezone($workspace->timezone ?: 'America/Bogota')->toDateString(),
            ])], 'widget-coupon:'.$coupon->id, CarbonImmutable::now(),
        );
        if ($result['status'] === 'deferred') {
            $this->again($result['until']);
        }
    }

    private function again(CarbonImmutable $at): void
    {
        self::dispatch($this->workspaceIdValue, $this->widgetId, $this->contactId, $this->channels, $this->round + 1)->delay($at);
    }

    /** ¿Hay un flujo activo que arranca con el consentimiento de este formulario? */
    private function flowMayDeliver(TriggerIndex $triggers, OnsiteWidget $widget): bool
    {
        foreach ($triggers->lookup($this->workspaceIdValue, 'consent.granted')['triggers'] as $trigger) {
            foreach ($this->channels as $channel) {
                if (Filters::matches($trigger['filters'], ['source' => 'widget:'.$widget->publicId(), 'purpose' => 'marketing', 'channel' => $channel])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** ¿La persona ya entró, por este formulario, a un flujo con un paso «Cupón»? (también en el grupo de control). */
    private function flowDelivers(OnsiteWidget $widget, Contact $contact, WidgetCapture $capture): bool
    {
        $runs = FlowRun::query()->whereIn('contact_id', ExportContactData::contactIds($contact))
            ->where('started_at', '>=', $capture->captured_at->copy()->subMinutes(5))->get()
            ->filter(fn (FlowRun $run) => ! $run->isTest() && WidgetCoupons::widgetOf((array) (($run->context ?? [])['props'] ?? []))?->id === $widget->id);

        return FlowVersion::query()->whereKey($runs->pluck('flow_version_id')->unique()->values()->all())->get()
            ->contains(fn (FlowVersion $version) => $version->parsed()->nodesOfType(NodeTypes::COUPON) !== []);
    }
}
