<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Ingest\Events\EventIngested;
use Illuminate\Console\Scheduling\Schedule;

/*
 * Todo lo que se entera de que una persona o un lead se creó o cambió, y por qué traer un embudo de otro programa (0.92.0) no lo
 * despierta: ni un aviso, ni una bienvenida, ni una automatización, ni un webhook, ni una conversión, ni un punto, ni una encuesta.
 *
 * Si esta prueba falla, agregaste a alguien que escucha. Decide qué hace con mil personas que llegan de golpe con ventas de hace un
 * año, escríbelo aquí y, si despierta algo, dilo en `SilentImportTest.php`, que lo prueba trayendo un archivo de verdad.
 */

/** Lo que se dispara con un evento del negocio. La importación no emite ninguno: ni `lead.created`, ni `contact.created`. */
const CON_UN_EVENTO = [
    'App\Domain\Commerce\Listeners\ClosePrepayOnPaid', 'App\Domain\Commerce\Listeners\ProjectShipments', 'App\Domain\Flows\Listeners\RouteFlowTriggers',
    'App\Domain\Loyalty\Listeners\LoyaltyEventListener', 'App\Domain\Measurement\Audiences\Listeners\RemoveOnAdsConsentRevoked', 'App\Domain\Measurement\Listeners\AttributionListener',
    'App\Domain\Measurement\Listeners\ConversionRouter', 'App\Domain\Measurement\Listeners\ReportChatLead', 'App\Domain\Notices\Listeners\AppointmentTeamListener',
    'App\Domain\Recommendations\Listeners\QueueWatchNotifications', 'App\Domain\Referrals\Listeners\ReferralOrderListener', 'App\Domain\Reviews\Listeners\ReviewEventsListener',
    'App\Domain\Segments\Listeners\QueueSegmentEvaluation', 'App\Domain\Services\Leads\Listeners\LeadSignalsListener', 'App\Domain\Services\Leads\Listeners\OrderWinsLead',
    'App\Domain\Webhooks\Listeners\FanOutWebhooks',
];

/**
 * Lo que corre al guardar una persona o un lead: llena columnas de esa misma fila o avisa a la hoja de Google del negocio, si tiene una
 * (`ExportEvents`). La hoja es el espejo de sus datos, no un aviso: cada quien entra con la fecha en que llegó, y lo vendido antes no suma.
 */
const AL_GUARDAR = [
    'Contact creating app/Domain/Contacts/Models/Contact.php', 'Contact creating app/Support/Tenancy/BelongsToWorkspace.php', 'Contact updating app/Domain/Contacts/Models/Contact.php',
    'ContactIdentity creating app/Support/Tenancy/BelongsToWorkspace.php', 'Lead creating app/Domain/Services/Leads/Models/Lead.php', 'Lead creating app/Support/Tenancy/BelongsToWorkspace.php',
    'Lead updating app/Domain/Services/Leads/Models/Lead.php', 'LeadActivity creating app/Support/Tenancy/BelongsToWorkspace.php', 'LeadPipeline creating app/Support/Tenancy/BelongsToWorkspace.php',
    'LeadTask creating app/Support/Tenancy/BelongsToWorkspace.php',
    'Contact saved app/Domain/Sheets/Exports/ExportEvents.php', 'Lead saved app/Domain/Sheets/Exports/ExportEvents.php', 'Lead deleted app/Domain/Sheets/Exports/ExportEvents.php',
    'LeadPipeline updated app/Domain/Sheets/Exports/ExportEvents.php',
];

/** A quién llama a mano quien crea, mueve o puntúa un lead (los `use` de esas clases, sin modelos ni soporte). La importación no llama a ninguna. */
const A_MANO = [
    'Actions/CaptureLead.php' => ['Billing\Contracts\Entitlements', 'Services\Contracts\LeadIntake', 'Services\Data\LeadIntakeInput', 'Services\Leads\Jobs\QualifyLeadWithAi', 'Services\Leads\Jobs\RescoreLeadHistory',
        'Services\Leads\Support\LeadDefaults', 'Services\Leads\Support\LeadEvents', 'Services\Leads\Support\LeadScorer', 'Services\Leads\Support\LeadWriter', 'Services\Leads\Support\Pipelines'],
    'Actions/ChangeLeadStage.php' => ['Services\Leads\Close\LostReasons', 'Services\Leads\Close\StageFill', 'Services\Leads\Close\StageGate', 'Services\Leads\Jobs\SendLeadConversion', 'Services\Leads\Jobs\SendQualifiedLead', 'Services\Leads\Support\LeadDefaults', 'Services\Leads\Support\LeadEvents',
        'Services\Leads\Support\LeadScorer', 'Services\Leads\Support\PastSale', 'Services\Leads\Support\Pipelines', 'Services\Leads\Support\StageRules'],
    'Support/LeadWriter.php' => ['Services\Leads\Actions\AlertSeller'],
];

/** Lo que corre por reloj y llega a personas o a leads, con lo que hace con los que se trajeron. */
const POR_RELOJ = [
    'igr:segments:recompute' => 'entrar a un grupo dispara automatizaciones: los grupos se calculan sin avisar al terminar de traer, y mientras tanto quien acaba de llegar no avisa (`JustBrought`)',
    'igr:flows:date-triggers' => 'cumpleaños, renovación y puntaje: el archivo no llena ninguna de esas fechas y el puntaje entra en cero',
    'igr:mail:pending' => 'correos que llegaron y no se alcanzaron a leer: la importación no recibe correos',
    'igr:mail:silence' => 'direcciones a las que dejaron de llegarles correos: la importación no recibe ninguno',
    'igr:flows:watch' => 'lo que espera a que algo no pase: la importación no crea chats, citas, cobros, pedidos ni casos, y un lead traído empieza a contar en su etapa cuando alguien lo mueve aquí (`BroughtLeads::movedHere`)',
    'igr:inbox:incidents' => 'cuenta lo que la gente escribió en la última hora y le avisa al equipo: la importación no crea mensajes',
    'igr:flows:tick' => 'sigue a quien ya está dentro de una automatización: nadie entra por el archivo',
    'igr:leads:decay' => 'baja el puntaje de los abiertos: entran en cero y fríos',
    'igr:leads:morning-digest' => 'lo que toca hoy (`TodayList`): entran respondidos, y quietos solo desde que alguien los atiende aquí',
    'igr:home:daily-summary' => 'los puntos de «Para hoy»: los mismos de `TodayList`',
    'igr:agent:follow-ups' => 'retoma un chat: la importación no crea ninguno',
    'igr:agent:order-checks' => 'pedidos preguntados en un chat',
    'igr:agent:organize' => 'lo que sabe el agente',
    'igr:agent:frictions' => 'por qué el agente pasa los chats: la importación no crea ninguno',
    'igr:agent:reviews' => 'respuestas de la IA por revisar en un chat',
    'igr:agent:score' => 'conversaciones terminadas',
    'igr:agent:team-questions' => 'preguntas al equipo de un chat',
    'igr:agent:actions-expire' => 'acciones pedidas en un chat',
    'igr:audiences:sync' => 'sube personas a los anuncios solo con su permiso: nadie lo trae',
    'igr:campaigns:tick' => 'una campaña sale solo a quien dio permiso: nadie lo trae',
    'igr:approvals:tick' => 'le recuerda a quien aprueba una campaña que se la pidieron: no mira contactos ni leads',
    'igr:base:sync' => 'copia personas y leads a Imagina Base si está conectada: es el espejo de los datos, no un aviso',
    'igr:sheets:write' => 'lo mismo, a la hoja de Google si el negocio tiene una; lo vendido antes de llegar no entra en la de ventas',
    'igr:billing:usage' => 'cobra a quien estuvo activo en el mes: entran sin «última vez vista»',
    'igr:billing:status' => 'lo mismo: los contactos activos del mes',
    'igr:agency:monthly-reports' => 'el informe del mes: sus cifras pasan por `BroughtLeads`',
    'igr:report:weekly' => 'el informe de la semana: sus cifras pasan por `BroughtLeads`',
    'igr:attribution:backfill' => 'pedidos de la tienda',
    'igr:bookings:holds' => 'horas apartadas en la agenda',
    'igr:bookings:packages' => 'paquetes de sesiones',
    'igr:bookings:tick' => 'recordatorios de citas',
    'igr:cases:marks' => 'quién tiene un reclamo abierto: la importación no crea ninguno',
    'igr:cases:tick' => 'casos de soporte abiertos',
    'igr:contacts:repair-merges' => 'personas unidas antes',
    'igr:fx:fill-missing' => 'pasa a la moneda del negocio lo que no tenía tasa',
    'igr:imagina-whats:names' => 'nombres que faltan en chats de Imagina Whats',
    'igr:imagina-whats:sync-replies' => 'mensajes de Imagina Whats',
    'igr:inbox:finish-inbound' => 'mensajes que llegaron',
    'igr:inbox:held' => 'mensajes que alguien del equipo ya mandó y esperan unos segundos',
    'igr:inbox:idle' => 'chats sin movimiento',
    'igr:inbox:later' => 'chats pospuestos y mensajes programados',
    'igr:inbox:tasks' => 'acciones en curso en un chat',
    'igr:loyalty:nightly' => 'cumpleaños y niveles de quien ya compró aquí o tiene puntos',
    'igr:loyalty:settle' => 'puntos de pedidos de la tienda',
    'igr:messages:recover-inbound' => 'mensajes que llegaron',
    'igr:messages:requeue' => 'mensajes que ya estaban en la cola',
    'igr:messages:stuck' => 'mensajes que ya estaban en la cola',
    'igr:messenger:echoes' => 'páginas de Messenger conectadas',
    'igr:nightly' => 'calcula RFM con los pedidos de la tienda',
    'igr:onsite:ab-winners' => 'pruebas A/B de los widgets',
    'igr:orders:actions' => 'pedidos de la tienda',
    'igr:orders:recover-paid' => 'pedidos de la tienda',
    'igr:predictions:train' => 'aprende de los pedidos y de los mensajes',
    'igr:quality:people' => 'conversaciones terminadas de cada asesor',
    'igr:privacy:finish' => 'borrados de datos que quedaron a medias',
    'igr:privacy:remind' => 'solicitudes de datos personales por vencer',
    'igr:reviews:project-store' => 'reseñas de la tienda',
    'igr:reviews:send' => 'solicitudes de reseña y encuestas ya pedidas: la importación no pide ninguna',
    'igr:sales-quotes:tick' => 'cotizaciones mandadas desde la app',
    'igr:watches:notify' => 'avisos de stock que la persona pidió',
    'igr:flows:waiting' => 'plantillas por aprobar en Meta',
    'igr:whatsapp:costs' => 'lo que cobra Meta',
    'igr:whatsapp:numbers' => 'el estado de los números',
    'igr:whatsapp:templates' => 'el estado de las plantillas',
];

/** Lo que corre por reloj y no mira personas ni leads. */
const SIN_PERSONAS = [
    'growth:updates:check', 'igr:ad-spend:import', 'igr:ads:chat-arrivals', 'igr:agency:alerts', 'igr:agency:charges', 'igr:agency:rollouts', 'igr:agent:apps-check', 'igr:agent:questions', 'igr:ai:prices', 'igr:billing:subscriptions', 'igr:bookings:calendar-changes',
    'igr:calls:sync-hours', 'igr:carts:abandon', 'igr:cases:sweep-uploads', 'igr:channels:repair-splits', 'igr:connections:check', 'igr:connections:pending-alerts', 'igr:flows:health', 'igr:flows:suggest', 'igr:fx:update',
    'igr:imagina-whats:check', 'igr:inbox:queue-watch', 'igr:inbox:recover-media', 'igr:inbox:settle', 'igr:knowledge:embed', 'igr:knowledge:refresh-web', 'igr:lead-ads:linkedin', 'igr:lead-ads:recover', 'igr:linkedin:comments',
    'igr:mail:setup', 'igr:mail:sweep', 'igr:mcp:prune-clients', 'igr:payments:check', 'igr:products:refresh', 'igr:queue:sweep', 'igr:reco:build', 'igr:referrals:qualify', 'igr:retention:purge', 'igr:reviews:summaries', 'igr:ses:setup', 'igr:sessions:build',
    'igr:sites:health', 'igr:sites:purge-held', 'igr:sites:push-config', 'igr:sites:settle-addresses', 'igr:sites:web-line', 'igr:sms:balances', 'igr:subscriptions:fill', 'igr:wa-rates', 'igr:webhooks:prune', 'igr:webhooks:retry', 'igr:workspaces:purge-closed',
];

/** Lo que nunca puede usar el código de la importación: avisa, le escribe a alguien, llama afuera o dispara algo. */
const PROHIBIDO = [
    'LeadEvents', 'HubEvents', 'EventIngested', 'PublishWebhookEvent', 'CrmSync', 'LeadWriter', 'AlertSeller', 'AssignLead', 'LeadTeamNotices', 'QualifyLeadWithAi', 'RescoreLeadHistory', 'ExtractLeadBrief',
    'SendLeadConversion', 'SendQualifiedLead', 'ScheduleSurveyRequests', 'CaptureLead', 'LeadIntake', 'ChangeLeadStage', 'CaptureContact', 'GrantConsent', 'EnterFlow', 'QueueSegmentEvaluation', 'Notification', 'Mail', 'Http',
];

it('sabe quién escucha cada evento del negocio', function () {
    $raw = app('events')->getRawListeners()[EventIngested::class] ?? [];

    expect($raw)->toEqualCanonicalizing(CON_UN_EVENTO);
});

it('guardar una persona o un lead no despierta a nadie', function () {
    $models = [Contact::class, ContactIdentity::class, Lead::class, LeadActivity::class, LeadPipeline::class, LeadTask::class];
    array_map(fn (string $class) => new $class, $models); // sus escuchas se registran al usarlos por primera vez
    $found = [];
    foreach (app('events')->getRawListeners() as $event => $listeners) {
        if (preg_match('~^eloquent\.(\w+): (.+)$~', (string) $event, $m) !== 1 || ! in_array($m[2], $models, true)) {
            continue;
        }
        foreach ($listeners as $listener) {
            $where = $listener instanceof Closure ? str_replace(base_path().'/', '', (string) (new ReflectionFunction($listener))->getFileName()) : (is_string($listener) ? $listener : 'otro');
            $found[] = class_basename($m[2]).' '.$m[1].' '.$where;
        }
    }

    expect($found)->toEqualCanonicalizing(AL_GUARDAR);
});

it('sabe a quién llama quien crea o mueve un lead', function () {
    foreach (A_MANO as $file => $calls) {
        preg_match_all('~^use App\\\\Domain\\\\([\w\\\\]+);~m', (string) file_get_contents(app_path('Domain/Services/Leads/'.$file)), $m);
        expect(array_values(array_filter($m[1], fn (string $class) => ! str_contains($class, '\\Models\\'))))->toEqualCanonicalizing($calls, $file);
    }
});

it('sabe qué corre por reloj y llega a personas o a leads', function () {
    $names = [];
    foreach (app(Schedule::class)->events() as $event) {
        if (preg_match('~artisan\'?\s+\'?([a-z0-9:\-_]+)~i', (string) $event->command, $m) === 1) {
            $names[$m[1]] = true;
        }
    }

    expect(array_keys($names))->toEqualCanonicalizing([...array_keys(POR_RELOJ), ...SIN_PERSONAS]);
});

it('el código de la importación no usa nada que avise, escriba, llame afuera o dispare algo', function () {
    $files = glob(app_path('Domain/Services/Leads/Import/*.php')) ?: [];
    $files = [...$files, ...(glob(app_path('Domain/Services/Leads/Import/*/*.php')) ?: [])];
    expect($files)->not->toBe([]);
    foreach ($files as $path) {
        $code = implode('', array_map(fn (PhpToken $t) => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, PhpToken::tokenize((string) file_get_contents($path))));
        $used = array_values(array_filter(PROHIBIDO, fn (string $class) => preg_match('~(?<![\w])'.$class.'(?:::|;|\s+\$|\()~', $code) === 1));
        expect($used)->toBe([], basename($path));
        expect(preg_match('~(?<![\w>:$])(?:event|broadcast|notify)\(~', $code))->toBe(0, basename($path));
    }
});
