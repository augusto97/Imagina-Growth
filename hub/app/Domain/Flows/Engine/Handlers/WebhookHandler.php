<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Support\FlowSecrets;
use App\Domain\Flows\Support\WebhookDown;
use App\Support\Hmac\Signature;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;

/**
 * Webhook saliente firmado (`X-IGR-Signature: t=…,v1=…`, como api-connector.md
 * §2) con los datos del run, sin datos personales del contacto. `X-IGR-Delivery`
 * es la clave de idempotencia: el receptor puede descartar repetidos.
 *
 * Si el otro sistema se cae un rato, espera y vuelve a intentar con la misma clave (0.84.0, revisión M13). Si se agotan los
 * intentos o la dirección no sirve, sigue por «falló» y el equipo se entera (`WebhookDown`).
 */
final class WebhookHandler implements NodeHandler
{
    /** Minutos de espera antes de cada nuevo intento: cubre una caída de unas horas. */
    public const RETRY_MINUTES = [5, 15, 60, 240];

    /** Respuestas que se arreglan solas: demasiadas a la vez, tardó, todavía no. Las 5xx también. */
    private const TEMPORARY = [408, 425, 429];

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout() || $state->isTest()) {
            return Outcome::next(record: $state->isHoldout() ? 'skipped_holdout' : 'continue', details: ['skipped' => true]);
        }
        $body = (string) json_encode([
            'flow_id' => $state->flow->publicId(),
            'run_id' => $state->run->publicId(),
            'node_id' => $node['id'],
            'contact_id' => $state->contact?->publicId(),
            'trigger' => $state->run->context['trigger'] ?? null,
            'data' => $state->run->context['props'] ?? (object) [],
            'sent_at' => $state->now->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $url = (string) ($node['config']['url'] ?? '');
        try {
            // Solo HTTPS públicas, con el DNS resuelto al enviar y sin redirecciones (S5).
            $request = SafeHttp::for($url);
        } catch (UnsafeUrl $e) {
            return $this->failed($state, $node, false, __('la dirección no se puede usar'), ['reason' => $e->reason]);
        }
        try {
            $response = $request->timeout(5)->withHeaders([
                'Content-Type' => 'application/json',
                'X-IGR-Signature' => Signature::sign(FlowSecrets::webhookSecret($state->flow), $body),
                'X-IGR-Delivery' => $state->idempotencyKey($node['id']),
            ])->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException $e) {
            return $this->failed($state, $node, true, __('no contestó'), ['reason' => 'connection', 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
        $status = $response->status();
        if (! $response->successful()) {
            return $this->failed($state, $node, $status >= 500 || in_array($status, self::TEMPORARY, true), __('respondió con el error :status', ['status' => $status]), ['reason' => 'http', 'status' => $status]);
        }
        WebhookDown::clear($state->workspace->id, $state->flow->id);

        return Outcome::next(details: ['status' => $status]);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  bool  $temporary  puede arreglarse solo: se vuelve a intentar
     * @param  array<string, mixed>  $details
     */
    private function failed(RunState $state, array $node, bool $temporary, string $answer, array $details): Outcome
    {
        $tries = (int) ($state->stepDetails()['tries'] ?? 0);
        if ($temporary && isset(self::RETRY_MINUTES[$tries])) {
            return Outcome::deferred($state->now->addMinutes(self::RETRY_MINUTES[$tries]), 'webhook_failed', $details + ['tries' => $tries + 1]);
        }
        $host = parse_url((string) ($node['config']['url'] ?? ''), PHP_URL_HOST);
        WebhookDown::mark($state->workspace, $state->flow, (string) $node['id'], is_string($host) ? $host : __('otro sistema'), $answer);

        return Outcome::next('failed', 'failed', $details, fallback: true);
    }
}
