<?php

use App\Domain\Services\Leads\Support\BroughtLeads;

/*
 * Toda consulta que cuenta o suma leads, con lo que hace con los que vinieron en un archivo de otro programa (0.92.0, «Traer mi
 * embudo»). Lo que pasó antes de llegar no puede sumar en una cifra del negocio: ni en sus ventas, ni en lo que generó la app, ni en
 * los leads nuevos, ganados o perdidos de un periodo.
 *
 * Si esta prueba falla, agregaste o quitaste una lectura de leads. Decide:
 *   - ¿Es una cifra de un periodo (cuántos llegaron, se ganaron o se perdieron, o cuánto dinero)? Pásala por `BroughtLeads`
 *     (`newHere`, `wonHere`, `lostHere`) o por `LeadMoney::entries`, y pon el archivo con `REGLA`.
 *   - ¿Dice lo que hay ahora, o busca un lead para trabajarlo? Pon el archivo con el motivo.
 * El número es cuántas lecturas tiene el archivo (sin contar comentarios): si cambia, se revisa otra vez.
 */

/** El archivo pasa sus cifras de periodo por la regla. */
const REGLA = 'regla';

/** Cuántas lecturas de leads tiene cada archivo de `app/` y por qué está bien. */
const LECTURAS = [
    // --- Cifras de un periodo: pasan por la regla
    'Analytics/Semantic/ActivityMetrics.php' => [5, REGLA],
    'Analytics/Semantic/HistoryStart.php' => [1, REGLA],
    'Domain/Agency/Queries/MoneyGenerated.php' => [12, REGLA],
    'Domain/Agency/Reports/MonthlyReportFacts.php' => [10, REGLA],
    'Domain/Home/Queries/HomeConversations.php' => [1, REGLA],
    'Domain/Home/Queries/SectionSummary.php' => [5, REGLA],
    'Domain/Intelligence/Ai/Features/Assistant/AssistantContext.php' => [3, REGLA],
    'Domain/Intelligence/Insights/Detectors/LeadSourceCloseDetector.php' => [2, REGLA],
    'Domain/Intelligence/Insights/Detectors/LeadStats.php' => [6, REGLA],
    'Domain/Intelligence/Insights/Detectors/LeadsUnansweredDetector.php' => [3, REGLA],
    'Domain/Reports/WeeklyReport.php' => [2, REGLA],
    'Domain/Services/Leads/Close/IdleLeads.php' => [6, REGLA],
    'Domain/Services/Leads/Close/LostReport.php' => [3, REGLA],
    'Domain/Services/Leads/Http/LeadController.php' => [11, REGLA],
    'Domain/Services/Leads/Queries/LeadFunnel.php' => [9, REGLA],
    'Domain/Services/Leads/Queries/LeadKpis.php' => [16, REGLA],
    'Domain/Services/Leads/Queries/SalesPace.php' => [9, REGLA],
    'Domain/Services/Leads/Queries/SalesTeamReport.php' => [8, REGLA],
    'Domain/Services/Leads/Support/BroughtLeads.php' => [4, 'es la regla'],
    'Domain/Services/Leads/Support/HandWonLead.php' => [4, REGLA],
    'Domain/Services/Leads/Support/LeadMoney.php' => [8, REGLA],
    'Domain/Services/Queries/ServicesKpis.php' => [9, REGLA],
    'Domain/Services/Queries/ServicesResults.php' => [14, REGLA],

    // --- Suman por medio de una que ya la usa
    'Analytics/Semantic/MetricQueryRunner.php' => [3, 'suma lo de MoneyGenerated (cobros y clientes ganados)'],
    'Domain/Sheets/Exports/Sources/SalesSource.php' => [10, 'la hoja de ventas usa MoneyGenerated: lo que se vendió antes de llegar no entra'],

    // --- Cifras que por su filtro nunca ven uno traído
    'Domain/Strategies/Support/StrategyResults.php' => [2, 'cuenta leads de formulario y de chat; el origen de uno traído es «import»'],
    'Domain/Workspaces/Queries/GettingStarted.php' => [9, 'la primera venta que captó la plataforma: solo sus orígenes'],

    // --- Dicen lo que hay ahora, no lo que se logró en un periodo
    'Domain/Home/Brief/Sources/MoneySource.php' => [3, '¿hay algún lead abierto? Lo que toca hoy sale de TodayList'],
    'Domain/Onboarding/Queries/OnboardingState.php' => [2, 'lo que ya hay en la app, por origen'],
    'Domain/Services/Leads/Assistant/TodayList.php' => [5, 'lo que toca hoy: uno traído sale quieto solo desde que alguien lo atiende aquí'],
    'Domain/Services/Leads/Watches/LeadInStage.php' => [11, 'los abiertos que llevan días en su etapa: uno traído cuenta desde que alguien lo mueve aquí'],
    'Domain/Services/Leads/Http/LeadBulkController.php' => [5, 'exporta y cambia los leads elegidos, cada uno con lo suyo'],
    'Domain/Services/Leads/Http/LeadPresenter.php' => [7, 'la ficha de un lead, con su historia'],
    'Domain/Services/Leads/Http/LeadImportPresenter.php' => [4, 'en qué embudo quedó lo que se trajo y cuáles se quedaron al deshacer'],
    'Domain/Services/Http/ContactServicesController.php' => [8, 'los leads de una persona, con su historia'],
    'Domain/Strategies/Support/StrategyPotential.php' => [9, 'los abiertos y los perdidos que se pueden recuperar; los sin responder y los de chat nunca son traídos'],
    'Domain/Workspaces/Queries/WorkspaceFeatures.php' => [1, '¿el negocio usa leads?'],
    'Domain/Contacts/Queries/ContactList.php' => [6, 'la etapa del lead de cada persona en la lista'],
    'Domain/Mcp/Tools/GetContactSummaryTool.php' => [1, 'el lead de una persona'],
    'Domain/Flows/Support/TriggerQuote.php' => [3, '¿ya se decidió la venta de esa cotización?: uno solo, por su código'],
    'Domain/SalesQuotes/Support/QuoteLead.php' => [2, 'el lead de una cotización toma el valor que se aceptó'],
    'Domain/SalesQuotes/Panel/QuotePresenter.php' => [1, '¿el lead de esa cotización es de quien la mira?: para enlazarlo o no'],
    'Domain/Payments/Watches/PaymentLinkUnpaid.php' => [3, '¿la venta de ese cobro ya se decidió?: el lead de un enlace, después de creado'],
    'Domain/BankNotices/Matching/ExpectedPayments.php' => [3, 'el lead abierto de quien mandó un comprobante, para proponerle el pago que avisó el banco'],
    'Domain/BankNotices/Matching/PaymentTargets.php' => [6, 'los leads abiertos de una persona, para decir de cuál es un pago'],
    'Domain/Payments/Queries/ChargeList.php' => [2, 'los cobros, con el nombre de su lead'],
    'Domain/Api/Http/V1/Presenters.php' => [4, 'un lead por la API, con sus fechas'],
    'Domain/Sheets/Exports/ExportEvents.php' => [4, 'avisa a la hoja que un lead cambió; si entra lo dice cada tema'],
    'Domain/Sheets/Exports/Sources/LeadsSource.php' => [13, 'la hoja de los clientes interesados: es el espejo de lo que hay, cada uno con la fecha en que llegó'],
    'Domain/Mcp/Leads/LeadCards.php' => [7, 'un lead para Claude o ChatGPT, con sus fechas'],
    'Domain/Mcp/Tools/ListLeadsTool.php' => [5, 'los abiertos, los ganados y los perdidos que hay, para verlos uno por uno'],
    'Domain/Measurement/AdVisits/AdTouches.php' => [1, 'el clic del enlace con el que llegó cada persona; uno traído no tiene clic (su canal es «import»)'],
    'Domain/Measurement/AdVisits/AdNames.php' => [1, 'cómo se llamaba la campaña de un formulario de anuncios'],
    'Domain/ImaginaBase/Support/GrowthFields.php' => [1, 'los campos que se copian a Imagina Base'],
    'Domain/ImaginaBase/Support/RecordValues.php' => [4, 'la copia de cada lead en Imagina Base'],
    'Domain/Inbox/Premium/ContactHighlights.php' => [6, 'los destacados del perfil: lo que esa persona ha comprado, aquí o antes'],
    'Domain/Segments/Compiler/SegmentCompiler.php' => [5, 'a quién incluye un grupo: también quien compró o se perdió antes de llegar'],
    'Domain/Segments/Definition/Fields.php' => [4, 'los campos de un grupo'],
    'Domain/Segments/Library/SegmentLibrary.php' => [2, 'los grupos listos: «compraron este año» incluye a quien compró antes de llegar'],
    'Domain/Segments/OneByOne/OneByOneSource.php' => [3, 'los de una etapa, para escribirles uno por uno'],
    'Domain/Flows/Library/FlowLibrary.php' => [1, 'el nombre de un campo en una automatización'],

    // --- Buscan un lead para trabajarlo o cambiarlo
    'Domain/Bookings/Balance/BalanceBook.php' => [3, 'el lead de una cita que paga lo que falta'],
    'Domain/Bookings/Holds/HoldSlot.php' => [1, 'el lead de una hora apartada'],
    'Domain/Bookings/Holds/ReviewHold.php' => [1, 'el lead de una hora apartada'],
    'Domain/Commerce/Actions/FillMissingRates.php' => [2, 'pasa el valor del lead a la moneda del negocio'],
    'Domain/Commerce/Support/CurrencyChange.php' => [2, 'pasa el valor del lead a la moneda del negocio'],
    'Domain/Contacts/Actions/SetContactRelationship.php' => [3, 'cierra el lead abierto de quien no es cliente'],
    'Domain/ImaginaProposals/Actions/ApplyProposalEvent.php' => [5, 'el lead de una propuesta firmada o rechazada'],
    'Domain/Inbox/Erase/FileTraces.php' => [1, 'borra de los leads de esa persona lo que decía un archivo que se quitó'],
    'Domain/Inbox/Data/ClassificationContext.php' => [1, 'lo que la IA sabe del lead al leer el chat'],
    'Domain/Inbox/LostSales/LostSales.php' => [7, 'saca de «ventas que se enfriaron» a quien ya compró, y usa el valor de su lead abierto'],
    'Domain/Intelligence/Ai/Agent/Actions/ApplyChatOrganizing.php' => [3, 'mueve el lead abierto de ese chat'],
    'Domain/Intelligence/Ai/Agent/Actions/ScoreConversation.php' => [1, '¿esa conversación terminó en un lead?'],
    'Domain/Intelligence/Ai/Agent/FollowUp/FollowUpPlan.php' => [3, 'no insiste a quien ya compró o ya dijo que no'],
    'Domain/Intelligence/Ai/Agent/Support/LeadStagePlace.php' => [3, 'en qué etapa va la persona del chat'],
    'Domain/Mcp/Tools/CreateLeadTool.php' => [1, '¿esa persona ya tenía un lead?'],
    'Domain/Mcp/Tools/UpdateLeadTool.php' => [2, 'cambia un lead'],
    'Domain/Messaging/WebChat/Verify/HandOver.php' => [1, 'pasa a la persona de verdad el lead que nació en este chat'],
    'Domain/Messaging/Forms/Listeners/ApplyChatFormReply.php' => [1, 'el lead abierto de quien contestó un formulario'],
    'Domain/Payments/Actions/CreatePaymentLink.php' => [2, 'el lead abierto al que se le cobra'],
    'Domain/Payments/Actions/ReportDuplicatePayment.php' => [1, 'el lead de un cobro'],
    'Domain/Payments/Actions/ReversePaymentLink.php' => [3, 'devuelve a abierto el lead que ganó un cobro que se devolvió'],
    'Domain/Payments/Actions/SettlePaymentLink.php' => [4, 'gana el lead que se pagó'],
    'Domain/Privacy/Actions/ExportContactData.php' => [7, 'los datos de una persona'],
    'Domain/Services/Leads/Actions/AddLead.php' => [8, '¿esa persona ya tenía un lead abierto o perdido hace poco?'],
    'Domain/Services/Leads/Actions/EditLead.php' => [1, 'cambia un lead'],
    'Domain/Services/Leads/Actions/MoveLead.php' => [1, 'mueve un lead'],
    'Domain/Services/Leads/Actions/CaptureLead.php' => [12, 'actualiza el lead abierto o reabre el perdido hace poco'],
    'Domain/Services/Leads/Actions/ChangeLeadStage.php' => [8, 'mueve un lead y pone la fecha en que se ganó o se perdió'],
    'Domain/Services/Leads/Brief/UpdateLeadBrief.php' => [5, 'la ficha del lead abierto de ese chat'],
    'Domain/Services/Leads/Close/AskedData.php' => [1, 'lo que falta en un lead abierto para su etapa'],
    'Domain/Services/Leads/Close/LeadFiles.php' => [1, 'el lead donde se guarda un archivo'],
    'Domain/Services/Leads/Close/LostGroups.php' => [4, 'pone un motivo de la lista a los textos viejos, también a los que vinieron en un archivo'],
    'Domain/Services/Leads/Close/LostReasons.php' => [1, 'cuántos leads tienen cada motivo, para no borrar uno que se usa'],
    'Domain/Services/Leads/Close/Outcomes.php' => [1, 'el lead de la llamada o la cita que terminó'],
    'Domain/Services/Leads/Close/StageGate.php' => [2, 'los datos que pide la etapa a la que pasa un lead'],
    'Domain/Services/Leads/Http/LeadFileController.php' => [2, 'el lead de un archivo'],
    'Domain/Services/Leads/Http/LeadLostController.php' => [1, 'cambia el motivo de un lead; las cifras son de LostReport'],
    'Domain/Services/Leads/Console/DecayLeadScoresCommand.php' => [6, 'baja el puntaje de los abiertos; uno traído entra en cero'],
    'Domain/Services/Leads/Http/LeadReviewController.php' => [6, 'los que salieron de un chat, por confirmar'],
    'Domain/Services/Leads/Http/LeadSettingsController.php' => [5, 'cuántos leads quedan en una etapa o en un embudo que se quita'],
    'Domain/Services/Leads/Http/TodayController.php' => [2, 'el lead al que se le escribe'],
    'Domain/Services/Leads/Jobs/SendLeadConversion.php' => [3, 'avisa a los anuncios que un lead se ganó; la importación no lo llama'],
    'Domain/Services/Leads/Jobs/SendQualifiedLead.php' => [1, 'avisa a los anuncios que un lead se calificó; la importación no lo llama'],
    'Domain/Services/Leads/Jobs/WinLeadFromOrder.php' => [5, 'gana el lead abierto de quien pagó un pedido'],
    'Domain/Services/Leads/Listeners/ChatLeadListener.php' => [3, 'el lead de quien escribe'],
    'Domain/Services/Leads/Listeners/FirstResponseListener.php' => [3, 'marca la primera respuesta del lead abierto'],
    'Domain/Services/Leads/Listeners/LeadSignalsListener.php' => [6, 'suma puntaje al lead abierto por lo que hace en el sitio'],
    'Domain/Services/Leads/Listeners/OrderWinsLead.php' => [3, '¿hay un lead abierto que gane este pedido?'],
    'Domain/Services/Leads/Models/Lead.php' => [6, 'el modelo'],
    'Domain/Services/Leads/Qualification/QualificationAgentTools.php' => [1, 'el lead abierto que se califica en el chat'],
    'Domain/Services/Leads/Support/LeadEvents.php' => [4, 'los avisos de un lead; la importación no los llama'],
    'Domain/Services/Leads/Support/PastSale.php' => [1, 'corrige una venta ganada'],
    'Domain/Services/Verticals/ApplyVerticalDefaults.php' => [1, '¿ya hay leads? Si los hay, no cambia el embudo'],
    'Domain/Surveys/Actions/ScheduleSurveyRequests.php' => [1, 'la encuesta de quien acaba de comprar; la importación no la llama'],
    'Domain/Surveys/Support/SurveySubject.php' => [3, 'sobre qué se pregunta en una encuesta'],
    'Domain/Workspaces/Jobs/HandOverMemberWork.php' => [3, 'pasa los leads abiertos de quien se va del equipo'],
];

/** Lee la tabla de leads o el dinero de los leads. */
const LEE = '~table\(\'leads\'|\'leads as |\b(?:from|join) leads\b|[jJ]oin\(\'leads|from\(\'leads|\$count\(\'leads\'|(?<![\w\\\\])Lead::(?:query|withoutGlobalScopes|where\w*|on)\(|\b(?:won_at|lost_at)\b|LeadMoney::(?:entries|SOLD)|(?:::|->)(?:wonLeads|linkCharges)\(~i';

/** Cuenta, suma o mira una fecha. */
const SUMA = '~\b(?:won_at|lost_at|created_at|first_response_at)\b|->(?:count|sum|avg|min|max)\(|\b(?:COUNT|SUM|AVG|MIN|MAX)\(~';

/** El código de un archivo sin sus comentarios. */
function pastCode(string $path): string
{
    return implode('', array_map(fn (PhpToken $t) => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, PhpToken::tokenize((string) file_get_contents($path))));
}

/** @return array<string, int> cada archivo de `app/` que cuenta, suma o fecha leads, con cuántas lecturas tiene */
function pastReaders(): array
{
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
        // Los datos de ejemplo no son cifras de nadie, y la importación tiene sus propias pruebas.
        if ($file->getExtension() !== 'php' || str_starts_with($path, 'Support/Demo/') || str_starts_with($path, 'Domain/Services/Leads/Import/')) {
            continue;
        }
        $code = pastCode($file->getPathname());
        $n = (int) preg_match_all(LEE, $code);
        if ($n > 0 && preg_match(SUMA, $code) === 1) {
            $found[$path] = $n;
        }
    }
    ksort($found);

    return $found;
}

it('cada lectura de leads dice qué hace con los que vinieron de otro programa', function () {
    $expected = array_map(fn (array $v) => $v[0], LECTURAS);
    ksort($expected);

    expect(pastReaders())->toBe($expected);
});

it('las cifras de un periodo pasan por la regla', function () {
    foreach (LECTURAS as $path => [, $why]) {
        if ($why !== REGLA) {
            continue;
        }
        expect(pastCode(app_path($path)))->toContain(class_basename(BroughtLeads::class).'::');
    }
});
