<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\WithoutCoupon;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WithoutCoupon;
use Illuminate\Validation\ValidationException;

/**
 * El mensaje de quienes compran sin descuento (0.94.0): el de la campaña sin el código, sin «descuento» y sin la fecha del cupón
 * (`Templates\Support\WithoutCoupon`, sin IA), propuesto para que la persona lo revise y lo cambie como cualquier otra versión.
 *
 * En WhatsApp es otra plantilla y Meta la tiene que aprobar. Si el negocio ya tiene una aprobada que dice exactamente lo mismo (la campaña
 * del mes pasado), se usa esa y no hay nada que esperar.
 */
final class PlainMessage
{
    public function __construct(private readonly SubmitWhatsAppTemplate $templates) {}

    /** Crea el mensaje desde la primera versión de la campaña. No lo pone en ella: eso es de quien llama, con la fila bloqueada. */
    public function propose(Campaign $campaign, ?string $userId): Template
    {
        $id = $campaign->variantList()[0]['template_id'];
        $source = $id !== null ? Template::query()->find($id) : null;
        if ($source === null) {
            throw ValidationException::withMessages(['template_id' => __('Primero escribe el mensaje de la campaña.')]);
        }
        $message = CampaignMessages::create($campaign, CouponNeed::PLAIN, WithoutCoupon::message($source, ($campaign->coupon['kind'] ?? null) === 'free_shipping') + ['status' => 'draft'], $userId);
        if ($campaign->channel === 'whatsapp') {
            $this->reuse($campaign, $message);
        }

        return $message;
    }

    /** La plantilla que Meta ya aprobó (o está revisando) con este mismo texto, si la hay: queda enlazada y no se manda otra. */
    private function reuse(Campaign $campaign, Template $message): void
    {
        try {
            $wanted = $this->templates->compiled($message);
        } catch (ValidationException) {
            return; // el texto todavía no cumple lo que pide Meta: se corrige en el editor
        }
        $text = WhatsAppSender::content($wanted['components']);
        $same = WaTemplate::query()->where('category', 'MARKETING')->whereIn('status', ['APPROVED', 'PENDING', 'IN_APPEAL'])
            ->orderByRaw("status = 'APPROVED' DESC")->orderByDesc('created_at')->get()
            ->filter(fn (WaTemplate $wa): bool => WhatsAppSender::content($wa->components) === $text);
        $wa = $same->firstWhere('channel_account_id', $campaign->channel_account_id) ?? $same->first();
        if ($wa !== null) {
            $message->forceFill(['wa_template_id' => $wa->id, 'variables' => $wanted['variables'], 'status' => $wa->isApproved() ? 'ready' : 'draft'])->save();
        }
    }
}
