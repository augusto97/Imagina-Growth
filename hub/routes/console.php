<?php

use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Messaging\Support\SesClientFactory;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Purga por retención (R14): registros viejos que ya no sirven y pueden llevar datos personales; los mensajes pasan
// antes al archivo agregado.
Schedule::command('igr:retention:purge')->dailyAt('03:25')->withoutOverlapping()->onOneServer();

// «Cerrar este negocio» (0.34.0, A14; cumplimiento.md §10): a los 60 días del cierre se borra todo.
Schedule::command('igr:workspaces:purge-closed')->dailyAt('03:53')->withoutOverlapping()->onOneServer();
// Clientes de OAuth del MCP registrados y nunca usados (0.67.0, auditoría de seguridad B23): se borran a los 7 días.
Schedule::command('igr:mcp:prune-clients')->dailyAt('04:13')->withoutOverlapping()->onOneServer();

// Tasas de cambio del día (F11): la fuente se actualiza una vez al día cerca de las 00:00 UTC; la segunda corrida
// recoge el día si la primera falló.
Schedule::command('igr:fx:update')->twiceDailyAt(1, 13, 17)->withoutOverlapping()->onOneServer();
// Precios de los modelos de IA (0.71.0): la lista pública con la que se estima lo de la clave del negocio en OpenAI y Gemini.
Schedule::command('igr:ai:prices')->dailyAt('05:17')->withoutOverlapping()->onOneServer();
// F5: el configuration set de SES de la plataforma y su destino de eventos, cada noche y solo si hay credenciales de
// SES (idempotente; así no hace falta correr igr:ses:setup a mano después de configurar SES o de una actualización).
Schedule::command('igr:ses:setup')->dailyAt('03:47')->when(fn (): bool => app(SesClientFactory::class)->configured())->withoutOverlapping()->onOneServer();
// Búsqueda por significado (0.7.0): los vectores que quedaron pendientes (el servicio de ML no respondía o el modelo cargaba).
Schedule::command('igr:knowledge:embed')->everyTenMinutes()->when(fn (): bool => app(TextEmbedder::class)->enabled())->withoutOverlapping()->onOneServer();
// Reparto justo de las colas entre negocios (0.72.0, docs/rendimiento.md §9): suelta los cupos que se perdieron con el
// servidor y hace entrar a los trabajos que esperan su turno.
Schedule::command('igr:queue:sweep')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Lo que las uniones de perfiles de antes de la 0.75.0 dejaron en el perfil absorbido (chat, leads, citas): por tandas hasta
// terminar; después solo mira las recién hechas.
Schedule::command('igr:contacts:repair-merges')->hourlyAt(23)->withoutOverlapping()->onOneServer();
// Solicitudes de datos personales a las que les quedan tres días de plazo (0.78.0, cumplimiento.md §9): 8:07 en Bogotá.
Schedule::command('igr:privacy:remind')->dailyAt('13:07')->withoutOverlapping()->onOneServer();
// Borrados de datos personales a medias (0.84.0, cumplimiento.md §9): vuelve a intentar los que esperan a ClickHouse y
// termina, una sola vez, los que las versiones anteriores dieron por atendidos sin serlo.
Schedule::command('igr:privacy:finish')->hourlyAt(37)->withoutOverlapping()->onOneServer();
