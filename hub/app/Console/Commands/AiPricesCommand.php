<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use Illuminate\Console\Command;

/**
 * La lista pública de precios de los modelos de IA (0.71.0): la trae de `igr-ai.prices.url` y la guarda en
 * `ai_model_prices`. Con ella se estima lo que gasta un negocio con su clave de OpenAI o Gemini y funciona la
 * calculadora de Ajustes → IA. Corre una vez al día; si falla, rige la última lista guardada.
 */
final class AiPricesCommand extends Command
{
    protected $signature = 'igr:ai:prices';

    protected $description = 'Trae la lista pública de precios de los modelos de IA';

    public function handle(SyncAiModelPrices $sync): int
    {
        $status = $sync->handle();
        if (! $status['ok']) {
            $this->warn((string) $status['error']);

            return self::FAILURE;
        }
        $this->info(__(':count precios de modelos guardados.', ['count' => $status['count']]));

        return self::SUCCESS;
    }
}
