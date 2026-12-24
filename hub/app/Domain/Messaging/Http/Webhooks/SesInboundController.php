<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Email\Reception\AmazonInbox;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Support\SnsMessageVerifier;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Amazon avisa que llegó un correo (0.96.0, docs/diseno/correo-que-entra.md §6): `POST /webhooks/ses/inbound`. Con la firma de SNS y solo del
 * tema que preparó la app (`ReceivingSetup`). El correo no viene en el aviso: se trae de su sitio (`AmazonInbox`), que tampoco se toma de aquí.
 *
 * Solo responde bien cuando el correo ya quedó guardado. Si algo falla, 503: Amazon insiste durante casi una hora.
 */
final class SesInboundController
{
    private const RETRY_AFTER = 60;

    public function __invoke(Request $request, SnsMessageVerifier $verifier, AmazonInbox $inbox): Response
    {
        $message = json_decode($request->getContent(), true);
        $check = is_array($message) ? $verifier->check($message, array_values(array_filter([Reception::topic()]))) : SnsMessageVerifier::INVALID;
        if ($check === SnsMessageVerifier::UNAVAILABLE) {
            return $this->later();
        }
        if (! is_array($message) || $check !== SnsMessageVerifier::VALID) {
            return WebhookGuard::reject($request, 'ses_inbound', 403);
        }
        $type = (string) ($message['Type'] ?? '');
        if ($type === 'SubscriptionConfirmation') {
            $url = (string) ($message['SubscribeURL'] ?? '');
            if (preg_match('#^https://sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?/#', $url) === 1) {
                Http::timeout(10)->get($url);
            }

            return response('', 200);
        }
        $notice = $type === 'Notification' ? json_decode((string) ($message['Message'] ?? ''), true) : null;
        $mail = is_array($notice) && ($notice['notificationType'] ?? null) === 'Received' ? (array) ($notice['mail'] ?? []) : [];
        $id = (string) ($mail['messageId'] ?? '');
        if (preg_match('/^[A-Za-z0-9._-]{8,200}$/', $id) !== 1) {
            return response('', 200); // un aviso de otra cosa (el de prueba al crear la regla): no hay nada que traer
        }
        $receipt = (array) ($notice['receipt'] ?? []);
        $failed = fn (string $verdict): bool => ($receipt[$verdict]['status'] ?? null) === 'FAIL';
        try {
            $inbox->take($id, self::addresses([...(array) ($receipt['recipients'] ?? []), ...(array) ($mail['destination'] ?? [])]), $failed('spamVerdict'), $failed('virusVerdict'), self::headers((array) ($mail['commonHeaders'] ?? [])));
        } catch (Throwable $e) {
            report($e);

            return $this->later();
        }

        return response('', 200);
    }

    private function later(): Response
    {
        return response('', 503)->header('Retry-After', (string) self::RETRY_AFTER);
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<string>
     */
    private static function addresses(array $raw): array
    {
        return array_slice(array_values(array_unique(array_map(strtolower(...), array_filter($raw, fn (mixed $r): bool => is_string($r) && str_contains($r, '@'))))), 0, 100);
    }

    /** @param array<mixed> $common */
    private static function headers(array $common): string
    {
        $line = fn (string $name, mixed $value): string => is_string($value) && $value !== '' ? $name.': '.preg_replace('/[\r\n]+/', ' ', $value)."\r\n" : '';

        return $line('From', ((array) ($common['from'] ?? []))[0] ?? null).$line('Subject', $common['subject'] ?? null).$line('Message-ID', $common['messageId'] ?? null);
    }
}
