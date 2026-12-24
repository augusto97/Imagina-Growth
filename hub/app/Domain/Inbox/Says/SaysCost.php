<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto gasta «Si el cliente dice…» de la IA del negocio (0.93.0), con sus propias cifras y antes de prenderlo: los mensajes que recibe al mes y lo
 * que cuesta leer cada uno. Con suficientes lecturas, es lo que de verdad han costado (`ai_usage`); antes, una cuenta con el largo de sus mensajes.
 *
 * Es una sola pregunta por mensaje con todas las ideas: la segunda no cuesta el doble.
 */
final class SaysCost
{
    public const DAYS = 30;

    /** Con menos lecturas que estas, lo que han costado no dice nada. */
    private const ENOUGH = 50;

    private const SAMPLE = 200;

    /** Letras por token en español, para lo que todavía no se ha preguntado. */
    private const LETTERS = 3.6;

    /** Lo que casi siempre contesta («ninguna») y el margen de las que sí. */
    private const ANSWER_TOKENS = 45;

    public function __construct(private readonly AiRouter $router, private readonly ExchangeRates $rates) {}

    /**
     * @return array{messages: int, monthly: float|null, per_thousand: float|null, currency: string, own_key: bool} los montos, en la moneda del
     *                                                                                                              negocio (o en USD si no hay
     *                                                                                                              tasa); null si no se sabe el
     *                                                                                                              precio de su modelo
     */
    public function of(Workspace $workspace, int $ideas): array
    {
        /** @var array{messages: int, monthly: float|null, per_thousand: float|null, currency: string, own_key: bool} */
        return Cache::remember(RedisKey::for($workspace->id, 'says:cost:'.min($ideas, PhraseList::MAX)), 3600, fn (): array => $this->calculate($workspace, max(1, $ideas)));
    }

    /** Lo que gasta una prueba con esos mensajes seguidos (`Trials\RunTrial`), en la moneda del negocio. */
    public function trial(Workspace $workspace, int $groups, int $batch): ?float
    {
        $calls = (int) ceil($groups / max(1, $batch));
        $usd = $this->estimate($workspace->id, $calls * mb_strlen(AskSays::system()) + $groups * 160) + $this->answer($workspace->id, $calls * 3);

        return $usd > 0 ? $this->money($workspace, $usd)[0] : null;
    }

    /** @return array{messages: int, monthly: float|null, per_thousand: float|null, currency: string, own_key: bool} */
    private function calculate(Workspace $workspace, int $ideas): array
    {
        $since = now()->subDays(self::DAYS);
        $inbound = fn () => Message::query()->where('direction', 'in')->where('created_at', '>=', $since)->whereNotNull('conversation_id');
        $messages = $inbound()->count();
        // De los últimos: cuántos dicen algo y qué tan largos son. Un saludo o un «ok» no se pregunta.
        $sample = $messages === 0 ? collect() : $inbound()->orderByDesc('created_at')->limit(self::SAMPLE)->get()->map(fn (Message $m): string => SaidText::of($m));
        $worth = $sample->filter(fn (string $text): bool => Worth::says($text));
        $share = $sample->isEmpty() ? 1.0 : $worth->count() / $sample->count();
        $length = $worth->isEmpty() ? 80 : (int) $worth->avg(fn (string $text): int => mb_strlen($text));

        $each = $this->spent($workspace->id) ?? $this->estimate($workspace->id, mb_strlen(AskSays::system()) + $ideas * 45 + $length + 300) + $this->answer($workspace->id, 1);
        [$month, $currency] = $this->money($workspace, $each * $messages * $share);
        [$thousand] = $this->money($workspace, $each * 1000);

        return ['messages' => $messages, 'monthly' => $each > 0 && $messages > 0 ? $month : null, 'per_thousand' => $each > 0 ? $thousand : null, 'currency' => $currency,
            'own_key' => $this->router->route($workspace->id, AskSays::FEATURE)?->own === true];
    }

    /** Lo que ha costado leer cada mensaje, en USD; null si todavía hay pocos. */
    private function spent(string $workspaceId): ?float
    {
        $row = DB::table('ai_usage')->where('workspace_id', $workspaceId)->where('feature', AskSays::FEATURE)->where('date', '>=', now()->subDays(self::DAYS)->toDateString())
            ->selectRaw('SUM(requests) AS requests, SUM(cost_usd) AS cost')->first();
        $requests = (int) ($row->requests ?? 0);
        $cost = (float) ($row->cost ?? 0);

        return $requests >= self::ENOUGH && $cost > 0 ? $cost / $requests : null;
    }

    private function estimate(string $workspaceId, int $letters): float
    {
        return AiMeter::cost($this->model($workspaceId), (int) ceil($letters / self::LETTERS), 0);
    }

    private function answer(string $workspaceId, int $answers): float
    {
        return AiMeter::cost($this->model($workspaceId), 0, $answers * self::ANSWER_TOKENS);
    }

    private function model(string $workspaceId): string
    {
        return $this->router->route($workspaceId, AskSays::FEATURE)->model ?? (string) AiModels::resolve(AskSays::FEATURE)['model'];
    }

    /** @return array{0: float, 1: string} el monto y su moneda: la del negocio o, sin tasa de cambio, USD */
    private function money(Workspace $workspace, float $usd): array
    {
        $currency = strtoupper((string) ($workspace->currency ?: 'USD'));
        $amount = $this->rates->convert($usd, 'USD', $currency, now());

        return $amount === null ? [round($usd, 4), 'USD'] : [round($amount, 4), $currency];
    }
}
