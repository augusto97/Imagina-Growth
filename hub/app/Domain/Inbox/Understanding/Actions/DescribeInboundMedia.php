<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Actions;

use App\Domain\Inbox\Actions\RecordPaymentReceipt;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Understanding\MediaNotUnderstood;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Inbox\Understanding\Vision\ImageForVision;
use App\Domain\Inbox\Understanding\Vision\MediaVision;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Storage;

/**
 * Describe la foto o el PDF que mandó el cliente con la visión de Claude (0.16.0, función `media_vision`) y lo guarda
 * cifrado en `payload.vision`. Antes revisa los topes (`igr-ai.media`): la foto se achica a 1568 px de lado (lo que
 * aprovecha el modelo) y un PDF de más páginas o más pesado no se manda. Si es un comprobante de pago, deja la nota y el
 * aviso al equipo (`RecordPaymentReceipt`): la IA nunca lo confirma.
 *
 * Lanza `MediaNotUnderstood` con el motivo; quien llama decide si se reintenta.
 */
final class DescribeInboundMedia
{
    public function __construct(private readonly MediaVision $vision, private readonly RecordPaymentReceipt $receipts) {}

    public function handle(Message $message, MessageAttachment $attachment): void
    {
        if (! MediaUnderstanding::visionEnabled($message->workspace_id)) {
            throw new MediaNotUnderstood('off');
        }
        $path = $attachment->getAttribute('disk_path');
        $bytes = is_string($path) ? Storage::disk(InboxMedia::DISK)->get($path) : null;
        if (! is_string($bytes) || $bytes === '') {
            throw new MediaNotUnderstood('download');
        }
        $mime = InboxMedia::bare($attachment->mime);
        if ($mime === 'application/pdf') {
            if (strlen($bytes) > (int) config('igr-ai.media.max_pdf_bytes', 10 * 1024 * 1024) || self::pdfPages($bytes) > (int) config('igr-ai.media.max_pdf_pages', 10)) {
                throw new MediaNotUnderstood('too_large');
            }
        } elseif (in_array($mime, MediaUnderstanding::VISION_IMAGES, true)) {
            [$bytes, $mime] = ImageForVision::prepare($bytes, $mime, (int) config('igr-ai.media.max_image_bytes', 5 * 1024 * 1024))
                ?? throw new MediaNotUnderstood('too_large');
        } else {
            throw new MediaNotUnderstood('unsupported');
        }

        try {
            $seen = $this->vision->describe($message->workspace_id, $bytes, $mime, $attachment->caption);
        } catch (AiUnavailable $e) {
            throw new MediaNotUnderstood(in_array($e->reason, ['disabled', 'budget', 'own_budget'], true) ? 'unavailable' : 'provider', '', $e->reason === 'provider', $e);
        }
        if ($seen === null) {
            throw new MediaNotUnderstood('empty');
        }
        MediaUnderstanding::record($message, MediaUnderstanding::VISION, ['status' => 'done', ...$seen]);
        if ($seen['kind'] === 'payment_receipt') {
            $this->receipts->handle($message);
        }
    }

    /** Páginas de un PDF contadas por sus objetos `/Type /Page` (sin abrirlo con un lector; basta para el tope). */
    public static function pdfPages(string $bytes): int
    {
        return (int) preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $bytes);
    }
}
