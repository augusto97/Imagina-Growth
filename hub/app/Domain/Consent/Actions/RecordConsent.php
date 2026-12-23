<?php

declare(strict_types=1);

namespace App\Domain\Consent\Actions;

use App\Domain\Consent\Models\ConsentEvent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Registra un consentimiento o una revocación con su evidencia
 * (cumplimiento.md §2 y §3). Idempotente: repetir el mismo estado con la
 * misma versión no crea otra prueba. Una acción más vieja que la vigente no la
 * pisa (los eventos pueden llegar fuera de orden). Emite consent.granted o
 * consent.revoked después del commit.
 */
final class RecordConsent
{
    /** @var list<array{event: string, properties: array<string, mixed>, contact_id: string, at: CarbonInterface}>|null los eventos de `together`, mientras corre */
    private ?array $held = null;

    public function __construct(private readonly HubEvents $hubEvents) {}

    /**
     * Muchos permisos a la vez (una lista importada, el historial de una tienda, 0.84.0): cada uno queda con su prueba, y sus
     * eventos se escriben juntos al final y sin disparar automatizaciones ni webhooks (modulos.md M05: nadie entra a una
     * automatización por la importación). Uno por uno, cada permiso esperaba a la analítica: 7 personas por segundo.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function together(Workspace $workspace, Closure $work): mixed
    {
        $this->held = [];
        try {
            return $work();
        } finally {
            // También si se detuvo a la mitad: lo que ya quedó guardado lleva su evento.
            $events = $this->held ?? [];
            $this->held = null;
            $this->write($workspace, $events, false);
        }
    }

    /**
     * @param  'granted'|'revoked'  $action
     * @param  array<string, mixed>  $evidence  page_url, ip_hash, ua_hash, event_id, form_snapshot…
     * @param  bool  $authoritative  acción directa de la persona o del equipo (panel, baja): gana aunque
     *                               el reloj del sitio haya fechado la anterior unos segundos en el futuro
     * @param  bool  $publish  false: queda registrado con su fecha, pero no dispara automatizaciones ni webhooks (0.80.0: un
     *                         lead de anuncios recuperado, que ya es viejo para una bienvenida)
     * @return bool si cambió el estado vigente
     */
    public function handle(
        Workspace $workspace,
        string $contactId,
        string $channel,
        string $purpose,
        string $action,
        string $source,
        ?string $legalTextVersion,
        CarbonInterface $at,
        array $evidence = [],
        bool $authoritative = false,
        bool $publish = true,
    ): bool {
        if (! in_array($channel, ContactConsent::CHANNELS, true) || ! in_array($purpose, ['marketing', 'transactional'], true) || ! in_array($action, ['granted', 'revoked'], true)) {
            throw new InvalidArgumentException("Consentimiento inválido: {$channel}/{$purpose}/{$action}");
        }

        /** @var ContactConsent|null $current */
        $current = ContactConsent::query()->where('contact_id', $contactId)->where('channel', $channel)->where('purpose', $purpose)->first();
        if ($current !== null) {
            $same = $current->status === $action && ($action === 'revoked' || $current->legal_text_version === $legalTextVersion);
            $last = $current->lastActionAt();
            if ($same || (! $authoritative && $last !== null && $last->greaterThan($at))) {
                return false;
            }
            if ($authoritative && $last !== null && $last->greaterThanOrEqualTo($at)) {
                $at = CarbonImmutable::instance($last)->addSecond();
            }
        }

        $attributes = [
            'workspace_id' => $workspace->id,
            'contact_id' => $contactId,
            'channel' => $channel,
            'purpose' => $purpose,
            'status' => $action,
            'source' => mb_substr($source, 0, 64),
            'legal_text_version' => $action === 'granted' ? $legalTextVersion : ($current?->legal_text_version),
        ];
        $attributes[$action === 'granted' ? 'granted_at' : 'revoked_at'] = $at;
        if ($current === null) {
            ContactConsent::query()->create($attributes);
        } else {
            $current->forceFill($attributes)->save();
        }

        ConsentEvent::query()->create([
            'workspace_id' => $workspace->id,
            'contact_id' => $contactId,
            'channel' => $channel,
            'purpose' => $purpose,
            'action' => $action,
            'source' => mb_substr($source, 0, 64),
            'legal_text_version' => $legalTextVersion,
            'evidence' => $evidence === [] ? null : $evidence,
            'occurred_at' => $at,
        ]);

        // La revocación aplica de inmediato en todo el sistema (cumplimiento.md §9); el evento sale tras el commit.
        DB::afterCommit(function () use ($workspace, $action, $channel, $purpose, $source, $legalTextVersion, $contactId, $at, $publish): void {
            $event = ['event' => 'consent.'.$action, 'properties' => [
                'channel' => $channel,
                'purpose' => $purpose,
                'source' => mb_substr($source, 0, 64),
                'legal_text_version' => $legalTextVersion,
            ], 'contact_id' => $contactId, 'at' => $at];
            if ($this->held !== null) {
                $this->held[] = $event;

                return;
            }
            $this->write($workspace, [$event], $publish);
        });

        return true;
    }

    /** @param list<array{event: string, properties: array<string, mixed>, contact_id: string, at: CarbonInterface}> $events */
    private function write(Workspace $workspace, array $events, bool $publish): void
    {
        foreach (array_chunk($events, 1000) as $chunk) {
            try {
                $this->hubEvents->emitMany($workspace, $chunk, $publish);
            } catch (Throwable $e) {
                // El consentimiento ya quedó guardado; el evento analítico no debe deshacerlo.
                report($e);
            }
        }
    }

    /** Hash de la IP o el user agent para la evidencia (nunca en claro, CLAUDE.md §3.9). */
    public static function evidenceHash(?string $value): ?string
    {
        return $value === null || $value === '' ? null : hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
