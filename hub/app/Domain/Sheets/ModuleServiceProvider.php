<?php

declare(strict_types=1);

namespace App\Domain\Sheets;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Google\GoogleSheetsApi;
use Illuminate\Support\ServiceProvider;

/**
 * Hojas de cálculo de Google (0.90.0, docs/diseno/conexiones-abiertas.md §2). Las pruebas usan `FakeSheets::install()`.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SheetsApi::class, GoogleSheetsApi::class);
    }
}
