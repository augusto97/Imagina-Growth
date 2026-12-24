<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Flows\Actions\FinishRun;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Triggers\FlowSignals;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Una automatización que empezó por una cotización mandada por el chat termina cuando esa cotización ya no espera respuesta (0.92.0): la
 * aceptó, dijo que no, venció, el negocio la retiró o el lead se cerró. Nadie quiere «¿pudiste ver tu cotización?» de una que ya aceptó.
 * Se mira en los mismos lugares que un pedido cancelado (`TriggerOrder`): al llegar el aviso (`stopRuns`), al retomar una espera, antes
 * de armar cada mensaje y antes de mandarlo.
 *
 * «Cotización sin respuesta» también termina si la persona escribe por cualquier canal: ya la atiende quien vende. Las demás no, porque
 * un «gracias» no cambia lo que el negocio quería contarle. Y es la única que entra una vez por cotización aunque diga «cada 30 días»:
 * quien recibe dos la misma semana necesita el seguimiento de las dos.
 */
final class TriggerQuote
{
    public const REASON = 'quote_closed';

    /** Lo que decía lo mismo siguió en el recorrido de la cotización que se mandó. */
    public const REPLACED = 'replaced';

    /** La automatización de la biblioteca que insiste hasta que contesten. */
    public const FOLLOWUP = 'quote_followup';

    /** Empezar por aquí supone que la persona todavía no contesta. */
    private const OPEN = ['quote.sent', 'quote.viewed'];

    /** Con esto la persona acaba de contestar: lo que sigue es de eso («gracias por aceptarla») y sale. */
    private const ANSWERED = ['quote.accepted', 'quote.declined', 'whatsapp.inbound', 'social.inbound', 'message.replied'];

    /** ¿La cotización por la que empezó este recorrido ya no espera respuesta? */
    public static function closed(FlowRun $run): bool
    {
        $id = self::idOf($run);
        if ($id === null || in_array(($run->context ?? [])['last_event']['event'] ?? null, self::ANSWERED, true)) {
            return false;
        }
        $quote = SalesQuote::findByPublicId($id);
        $since = $run->started_at;

        return $quote === null || ! $quote->waiting()
            || ($quote->lead_id !== null && Lead::query()->whereKey($quote->lead_id)->where(fn ($q) => $q->where('won_at', '>=', $since)->orWhere('lost_at', '>=', $since))->exists())
            || (self::insists($run) && Conversation::query()->where('contact_id', $run->contact_id)->where('last_inbound_at', '>', $since)->exists());
    }

    /** ¿Sigue esperando respuesta? Null si el recorrido no empezó por una cotización del chat. */
    public static function open(FlowRun $run): ?bool
    {
        return self::idOf($run) !== null ? ! self::closed($run) : null;
    }

    /** Quien la mandó, para dejarle la tarea si el lead no tiene vendedor o no hay lead. */
    public static function seller(FlowRun $run): ?string
    {
        $id = self::idOf($run);
        $quote = $id !== null ? SalesQuote::findByPublicId($id) : null;

        return $quote !== null ? $quote->owner_id ?? $quote->created_by : null;
    }

    /** ¿Este mensaje, que esperaba en la fila, es de una automatización de una cotización que ya no espera respuesta? */
    public static function silencesMessage(Message $message): bool
    {
        $run = PurchaseSinceTrigger::run($message);

        return $run !== null && self::closed($run);
    }

    /** ¿En esta automatización cada cotización tiene su recorrido, sin contar los días desde el anterior? */
    public static function oneEach(Flow $flow, ?RunSubject $subject): bool
    {
        return $subject?->type === 'quote' && $flow->template_key === self::FOLLOWUP && ($flow->reentry_policy['mode'] ?? 'once') !== 'once';
    }

    /**
     * Pasaron el lead a «Propuesta», o la persona sacó un estimado en el cotizador, y después el negocio le mandó la cotización: es lo
     * mismo, ahora con su enlace y su fecha.
     */
    public static function takesOver(?RunSubject $subject, FlowRun $live): bool
    {
        return $subject?->type === 'quote' && (($live->context ?? [])['trigger'] ?? null) === 'quote.sent' && RunSubject::ofRun($live) === null;
    }

    /** El de la etapa o el del cotizador termina aquí: sigue este. Como al unir dos perfiles, no se anuncia (la persona no salió de nada). */
    public static function takeOver(Flow $flow, FlowRun $by, RunSubject $subject): void
    {
        foreach (FlowRun::query()->where('flow_id', $flow->id)->where('contact_id', $by->contact_id)->whereKeyNot($by->id)->whereIn('status', FlowRun::LIVE)->get() as $run) {
            if (self::takesOver($subject, $run)) {
                self::locked($run, fn (FlowRun $run) => $run->isLive() ? $run->forceFill(['status' => FlowRun::EXITED, 'exit_reason' => self::REPLACED, 'ended_at' => now(), 'next_run_at' => null, 'waiting_for' => null])->save() : null);
                LiveRunHint::forget($run->workspace_id, $run->flow_id, $run->contact_id);
            }
        }
    }

    /**
     * Pasó algo con la cotización. Terminan sus recorridos que estaban esperando; el que espera justo ese aviso lo despierta `FlowSignals`,
     * y los que van corriendo se miran al escribir.
     *
     * Que la acepte cumple la meta de «ganar la venta», también si no tiene lead o si el recorrido terminó hace unos días (los de la
     * atribución, como en `FlowSignals`). Si después el lead se gana, no se cuenta otra vez.
     */
    public static function moved(Workspace $workspace, SalesQuote $quote, string $event): void
    {
        $since = CarbonImmutable::now()->subDays(MoneyGenerated::clickDays($workspace));
        $runs = FlowRun::query()->where('contact_id', $quote->contact_id)->where(fn ($q) => $q->whereIn('status', FlowRun::LIVE)->orWhere('ended_at', '>=', $since))
            ->orderBy('started_at')->orderBy('id')->get()->filter(fn (FlowRun $run): bool => self::idOf($run) === $quote->publicId());
        $flows = Flow::query()->whereKey($runs->pluck('flow_id')->unique()->all())->get()->keyBy('id');
        foreach ($runs as $run) {
            if ($run->status === FlowRun::WAITING && $run->waiting_for === $event) {
                continue;
            }
            if ($event === 'quote.accepted' && $flows->get($run->flow_id)?->goalEvent() === 'lead.won') {
                app(FlowSignals::class)->goal($run, $event, $quote->publicId(), [], CarbonImmutable::now(), null);
            } elseif ($run->status === FlowRun::WAITING && self::closed($run)) {
                self::locked($run, fn (FlowRun $run) => $run->status === FlowRun::WAITING ? app(FinishRun::class)->handle($run, FlowRun::EXITED, self::REASON) : null);
            }
        }
    }

    private static function locked(FlowRun $run, callable $do): void
    {
        $lock = Cache::lock(FlowEngine::lockKey($run->id), 30);
        $lock->block(10);
        try {
            $do($run->refresh());
        } finally {
            $lock->release();
        }
    }

    /** La cotización del chat (`sqt_…`) por la que empezó, si todavía se espera la respuesta. Las del cotizador y las de una etapa, no. */
    private static function idOf(FlowRun $run): ?string
    {
        $context = (array) ($run->context ?? []);
        $id = ((array) ($context['props'] ?? []))['quote_id'] ?? null;

        return ! $run->isTest() && in_array($context['trigger'] ?? null, self::OPEN, true) && is_string($id) && str_starts_with($id, SalesQuote::ID_PREFIX.'_') ? $id : null;
    }

    private static function insists(FlowRun $run): bool
    {
        return Flow::query()->whereKey($run->flow_id)->where('template_key', self::FOLLOWUP)->exists();
    }
}
