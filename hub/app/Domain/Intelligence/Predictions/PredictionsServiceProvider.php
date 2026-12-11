<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions;

use App\Domain\Intelligence\Predictions\Console\PredictionsCommand;
use App\Domain\Intelligence\Predictions\Support\PredictionSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/** Predicciones (M17, Fase 4): comando y horarios (hub/CLAUDE.md §15). */
final class PredictionsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->commands([PredictionsCommand::class]);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Cada noche, después de igr:nightly (RFM a las 02:30); el reentrenamiento, los domingos. La pantalla dice
            // cuándo estará lista cada predicción con las mismas horas (PredictionSchedule, R12).
            $schedule->command('igr:predictions:train --nightly --queue')->dailyAt(PredictionSchedule::NIGHTLY_AT)->onOneServer();
            $schedule->command('igr:predictions:train --queue')->weeklyOn(PredictionSchedule::TRAINING_DAY, PredictionSchedule::TRAINING_AT)->onOneServer();
        });
    }
}
