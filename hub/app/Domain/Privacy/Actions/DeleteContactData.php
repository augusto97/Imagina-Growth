<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Actions;

use App\Domain\BankNotices\Support\BankNoticePrivacy;
use App\Domain\Bookings\Holds\HoldTeamNotice;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Jobs\RemoveCalendarEvent;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Bookings\Packages\PackageTeamNotice;
use App\Domain\Cases\Support\CasePrivacy;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\ScheduledMessages;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Sheets\ForgetSheetRows;
use App\Domain\Measurement\Audiences\RemoveContactFromAudiences;
use App\Domain\Messaging\Comments\Support\ContactComments;
use App\Domain\Messaging\Email\Mailbox\ForgetMail;
use App\Domain\Messaging\Email\Mailbox\MailSenders;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\WebChat\Verify\CheckRecords;
use App\Domain\Payments\Actions\CancelLinksAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Jobs\EraseActivity;
use App\Domain\Privacy\Jobs\EraseSiteLocalData;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\SalesQuotes\Support\QuotePrivacy;
use App\Domain\Services\Leads\Close\LeadFiles;
use App\Domain\Services\Leads\Import\ImportPrivacy;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Supresión de punta a punta (cumplimiento.md §9): bloquea envíos, borra en
 * MariaDB en la misma petición y deja el resto (su actividad en ClickHouse por
 * contact_id y sus anonymous_id) en un trabajo que se repite hasta terminar
 * (`EraseActivity`, 0.84.0): la solicitud queda en `erasing` y solo pasa a
 * `completed` cuando no falta nada. Queda solo la evidencia mínima: las revocaciones en consent_events y el índice ciego del
 * correo y el teléfono en suppressions, para no volver a hacerle marketing si sus
 * datos regresan en una importación (si es ella quien vuelve a escribir o a
 * comprar, sí se le responde, 0.78.0) [validar con abogado]. Los pedidos se
 * conservan sin el vínculo a la persona (registro contable del negocio).
 * Fase 5: leads con su historia, citas y cotizaciones se borran (son de la persona,
 * no un registro contable), y también los registros de webhooks salientes de sus
 * eventos, que guardan el cuerpo enviado (cifrado) durante 30 días.
 */
final class DeleteContactData
{
    public function __construct(private readonly RecordAuditLog $audit, private readonly CancelLinksAtGateway $cancelLinks) {}

    /**
     * La solicitud guarda lo que se borró (`evidence.deleted`) y, mientras falte su actividad en ClickHouse, qué falta
     * (`erasing`). Sin solicitud se crea una: ningún borrado se queda sin constancia.
     *
     * @return array<string, int> conteos de lo borrado hasta ahora
     */
    public function handle(Workspace $workspace, Contact $contact, ?string $userId = null, ?DataRequest $request = null): array
    {
        $request ??= DataRequest::query()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'kind' => 'delete', 'status' => DataRequest::PENDING, 'evidence' => ['origin' => 'panel'], 'created_by' => $userId]);
        $ids = ExportContactData::contactIds($contact);
        $identities = ContactIdentity::query()->whereIn('contact_id', $ids)->get(['type', 'value']);
        $anonymous = [];
        $customerRefs = [];
        foreach ($identities as $identity) {
            if ($identity->type === 'anonymous_id') {
                $anonymous[] = (string) $identity->value;
            }
            // `{sitio}:wc:123`: la cuenta de la persona en cada sitio (para el borrado local, 0.45.0).
            if ($identity->type === 'customer_ref' && str_contains((string) $identity->value, ':')) {
                [$siteId, $ref] = explode(':', (string) $identity->value, 2);
                $customerRefs[$siteId][] = $ref;
            }
        }
        $local = $this->localData($ids);
        $bidx = Contact::query()->whereIn('id', $ids)->get(['email_bidx', 'phone_bidx']);
        $addresses = ForgetMail::addresses($workspace->id, $ids);

        // Paso 4 de la supresión (cumplimiento.md §9): fuera de las audiencias de anuncios
        // con los identificadores que se enviaron. Si una plataforma falla, la fila queda y la
        // próxima sincronización lo saca (las audiencias guardan esos hashes cifrados).
        $audiences = 0;
        foreach ($ids as $id) {
            $audiences += app(RemoveContactFromAudiences::class)->handle($id);
        }

        // Cobros (0.69.9): los enlaces pendientes se desactivan también en la pasarela, antes de soltarlos; si no responde,
        // el borrado sigue igual.
        $this->cancelLinks->forContacts($workspace->id, $ids);
        $exports = DataRequest::query()->where('kind', 'access')->whereIn('contact_id', $ids)->get()->filter(fn (DataRequest $r) => isset($r->evidence['export']));
        // Sus citas por venir se quitan del calendario de quien atiende cuando ya se borraron (0.78.0), y también las que ya
        // pasaron: el evento lleva su nombre, su teléfono y su correo (0.80.0).
        $events = DB::table('appointments')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)
            ->whereNotNull('staff_id')->whereNotNull('external_calendar_event_id')->get(['staff_id', 'external_calendar_event_id']);
        // Lo que pagó por una cita y el negocio todavía le debe (0.79.0): sin su ficha nadie lo vería en la agenda. También lo del
        // saldo (0.82.0): el de una cita por devolver y lo que pagó de más.
        $refunds = fn (string $column) => DB::table('appointments')->select($column)->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->where('payment_status', 'refund_due');
        $owed = DB::table('payment_links')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->where('status', 'paid')
            ->where(fn ($q) => $q->whereIn('id', DB::table('booking_holds')->select('payment_link_id')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->where('status', 'unplaced'))
                ->orWhereIn('id', $refunds('payment_link_id'))
                ->orWhere(fn ($q) => $q->whereNotNull('counts_in')->whereIn('balance_for', $refunds('id')))
                // Pagó de más el saldo, o una cotización que ya estaba pagada (0.92.0).
                ->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('balance_for')->orWhereNotNull('sales_quote_id'))->where('review_reason', 'duplicate')))
            ->pluck('id')->all();
        // Si al cancelar se acordó devolverle solo una parte (0.85.0), cuánto de cada pago.
        $parts = RefundPolicy::agreedByPayment(Appointment::query()->whereIn('contact_id', $ids));
        $owed = array_values(array_filter($owed, fn (string $id) => ($parts[$id] ?? null) !== '0.00'));
        // Los paquetes de sesiones que pagó y no terminó (0.83.0): cuánto queda por devolverle, antes de borrarlos.
        $unused = PackagePurchase::query()->whereIn('contact_id', $ids)->where('status', 'active')->where('remaining', '>', 0)->whereNotNull('payment_link_id')->get()
            ->mapWithKeys(fn (PackagePurchase $p) => [(string) $p->payment_link_id => PackagePrices::refund($p)])->filter(fn (string $amount) => (float) $amount > 0)->all();
        $erased = DB::transaction(function () use ($workspace, $request, $ids, $bidx, $addresses, $anonymous, $exports, $events, $audiences, $local, $customerRefs, $userId): bool {
            // Dos personas del equipo pueden tocar «Borrar» a la vez: la segunda no pisa lo que la primera dejó por borrar.
            if (DataRequest::query()->whereKey($request->id)->lockForUpdate()->first()?->status !== DataRequest::PENDING) {
                return false;
            }
            $counts = [];
            foreach ($bidx as $row) {
                foreach (['email' => $row->getAttribute('email_bidx'), 'whatsapp' => $row->getAttribute('phone_bidx'), 'sms' => $row->getAttribute('phone_bidx')] as $channel => $value) {
                    if (is_string($value) && $value !== '') {
                        DB::table('suppressions')->insertOrIgnore(['workspace_id' => $workspace->id, 'channel' => $channel, 'value_bidx' => $value, 'reason' => Suppression::ERASED, 'created_at' => now()]);
                    }
                }
            }
            $counts['orders_unlinked'] = Order::query()->whereIn('contact_id', $ids)->update(['contact_id' => null, 'projected_at' => now()]);
            // Sus filas en las hojas de Google del negocio (0.90.0): se vacían; un pedido o un cobro se quedan allá con sus cifras y sin la persona.
            $counts['sheet_rows'] = ExportQueue::forgetPerson($workspace->id, $ids);
            $counts['identities'] = ContactIdentity::query()->whereIn('contact_id', $ids)->delete();
            $counts['consents'] = DB::table('contact_consents')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->delete();
            $counts['consent_evidence'] = DB::table('consent_events')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->where('action', '!=', 'revoked')->delete();
            $counts['notes'] = DB::table('contact_notes')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->delete();
            $counts['surveys'] = DB::table('survey_responses')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->delete();
            $counts['segment_memberships'] = DB::table('segment_memberships')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->delete();
            DB::table('contact_merges')->where('workspace_id', $workspace->id)->where(fn ($q) => $q->whereIn('winner_id', $ids)->orWhereIn('loser_id', $ids))->delete();
            DB::table('contact_not_duplicates')->where('workspace_id', $workspace->id)->where(fn ($q) => $q->whereIn('contact_id', $ids)->orWhereIn('other_id', $ids))->delete();
            DB::table('data_requests')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->update(['contact_id' => null]);
            // Fases 2 y 3: mensajes, conversaciones, flujos, preferencias, fidelización,
            // referidos, solicitudes, avisos y capturas se borran; lo que sirve a las cifras del
            // negocio (carritos, cupones, reseñas publicadas, afiliados) se desvincula.
            $ws = fn (string $table) => DB::table($table)->where('workspace_id', $workspace->id);
            // Los archivos de la bandeja (fotos, audios, documentos, 0.9.0) salen del disco con sus filas.
            $counts['message_attachments'] = 0;
            $ws('messages')->whereIn('contact_id', $ids)->select('id')->orderBy('id')->chunk(500, function ($rows) use ($workspace, $ws, &$counts): void {
                $messageIds = array_values(array_map(fn ($r) => (string) $r->id, $rows->all()));
                $counts['message_attachments'] += InboxMedia::purge($workspace->id, $messageIds);
                $ws('message_condition_reads')->whereIn('message_id', $messageIds)->delete(); // qué ideas del negocio dijo en cada uno (0.93.0)
            });
            // Los correos que escribió (0.96.0), también los que quedaron en «Otros correos», con el correo entero.
            $counts['inbound_emails'] = ForgetMail::ofPerson($workspace->id, $ids, $addresses);
            // Los pagos que avisó el banco (0.96.0): queda el valor, sin quién pagó.
            $counts['bank_payments'] = BankNoticePrivacy::forget($workspace->id, $ids);
            // Y lo que alguien del equipo dijo de los de su dirección («No es un chat»).
            $counts['inbound_mail_senders'] = MailSenders::ofPerson($workspace->id, $addresses)->delete();
            // Agente con IA (0.12.0): lo que recordaba de la persona se borra; sus turnos (con la sugerencia escrita) también,
            // y las lecciones que aprendió de sus chats se quedan (son reglas sin datos suyos) pero pierden el ejemplo.
            $conversationIds = $ws('conversations')->whereIn('contact_id', $ids)->pluck('id')->all();
            $counts['ai_memories'] = $ws('ai_contact_memories')->whereIn('contact_id', $ids)->delete();
            $counts['ai_agent_turns'] = 0;
            $turnIds = [];
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                array_push($turnIds, ...$ws('ai_agent_turns')->whereIn('conversation_id', $chunk)->pluck('id')->map(fn ($v) => (string) $v)->all());
                $counts['ai_agent_turns'] += $ws('ai_agent_turns')->whereIn('conversation_id', $chunk)->delete();
                $ws('ai_agent_lessons')->whereIn('conversation_id', $chunk)->update(['example' => null, 'conversation_id' => null, 'turn_id' => null]);
                // «Entrenar» (0.38.0): la respuesta que se corrigió (lo que escribió la persona, sin datos personales) se va.
                $ws('ai_agent_trainings')->whereIn('conversation_id', $chunk)->update(['context' => null, 'conversation_id' => null]);
                // Preguntas de la ficha (0.56.0): la pregunta es del producto y se queda; pierde de qué chat y mensaje salió.
                $ws('product_questions')->whereIn('conversation_id', $chunk)->update(['conversation_id' => null, 'message_id' => null]);
            }
            // Calidad medible (0.18.0): la nota de sus chats se borra, y los casos de prueba que salieron de sus chats también
            // (llevan sus palabras, aunque sin datos de contacto), con sus resultados.
            $counts['ai_conversation_scores'] = $ws('ai_conversation_scores')->where(fn ($q) => $q->whereIn('contact_id', $ids)->orWhereIn('conversation_id', $conversationIds))->delete();
            $counts['ai_agent_test_cases'] = 0;
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $caseIds = $ws('ai_agent_test_cases')->whereIn('source_conversation_id', $chunk)->pluck('id')->all();
                if ($caseIds !== []) {
                    $ws('ai_agent_test_results')->whereIn('case_id', $caseIds)->delete();
                    $counts['ai_agent_test_cases'] += $ws('ai_agent_test_cases')->whereIn('id', $caseIds)->delete();
                }
            }
            // Acciones propias del agente (0.22.0): lo que se mandó a los sistemas del negocio por sus chats (con sus datos) se va.
            $counts['ai_agent_action_runs'] = $ws('ai_agent_action_runs')->whereIn('contact_id', $ids)->delete();
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $counts['ai_agent_action_runs'] += $ws('ai_agent_action_runs')->whereIn('conversation_id', $chunk)->delete();
            }
            // Lo que la IA le preguntó al equipo en sus chats (0.87.0): la pregunta, la respuesta y lo que quedó por decirle.
            $counts['ai_team_questions'] = $ws('ai_team_questions')->whereIn('contact_id', $ids)->delete();
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $counts['ai_team_questions'] += $ws('ai_team_questions')->whereIn('conversation_id', $chunk)->delete();
            }
            // Los pedidos de los que la IA quedó de avisarle (0.87.0): ya no le escribe.
            $counts['ai_order_checks'] = $ws('ai_order_checks')->whereIn('contact_id', $ids)->delete();
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $counts['ai_order_checks'] += $ws('ai_order_checks')->whereIn('conversation_id', $chunk)->delete();
            }
            // Lo que el agente anotó de la persona en las hojas del negocio (0.90.0): aquí se olvida y allá se vacía por su código.
            $sheetRows = ForgetSheetRows::codes($workspace->id, $ids, array_map(strval(...), array_values($conversationIds)));
            // Con qué comprobó quién es en el chat de la web (0.90.0): desde ya, su navegador no abre nada.
            $counts['web_chat_checks'] = CheckRecords::erase($workspace->id, $ids);
            // Las preguntas del agente al dueño (0.13.0) que salieron de sus chats pierden cómo lo preguntó y lo que le respondieron.
            $counts['ai_agent_questions'] = AgentQuestion::forgetTurns($workspace->id, $turnIds);
            // Las notas de sus chats (también la del comprobante y las instrucciones para la IA, 0.16.0), su historia y los
            // avisos al equipo sobre esos chats se van con ellos.
            $counts['conversation_notes'] = 0;
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $counts['conversation_notes'] += $ws('conversation_notes')->whereIn('conversation_id', $chunk)->delete();
                $ws('conversation_mentions')->whereIn('conversation_id', $chunk)->delete(); // a quién nombraban esas notas (0.88.0)
                // «Recuérdame» y «Enviar más tarde» (0.32.0): lo pendiente de sus chats se va (el texto programado es suyo).
                $ws('inbox_reminders')->whereIn('conversation_id', $chunk)->delete();
                ScheduledMessages::purge($workspace->id, $chunk);
                HeldSends::purge($workspace->id, $chunk); // lo que el equipo le escribió y todavía podía deshacer (0.88.0)
                $ws('conversation_events')->whereIn('conversation_id', $chunk)->delete();
                $ws('notices')->where('subject_type', 'conversation')->whereIn('subject_id', $chunk)->delete();
            }
            $counts['ad_chat_arrivals'] = $ws('ad_chat_arrivals')->whereIn('contact_id', $ids)->delete();
            // Llamadas de WhatsApp (0.35.0): las suyas y las de sus chats se van (fecha, duración y quién atendió).
            $counts['calls'] = $ws('calls')->whereIn('contact_id', $ids)->delete();
            foreach (array_chunk($conversationIds, 500) as $chunk) {
                $counts['calls'] += $ws('calls')->whereIn('conversation_id', $chunk)->delete();
            }
            // Permiso para llamar y lo que se le pidió (0.36.0).
            $counts['call_permissions'] = $ws('call_permissions')->whereIn('contact_id', $ids)->delete();
            $counts['call_permission_requests'] = $ws('call_permission_requests')->whereIn('contact_id', $ids)->delete();
            // Pedidos desde el chat (0.48.0): las preguntas y respuestas (la dirección nueva va cifrada).
            $counts['order_actions'] = $ws('order_actions')->whereIn('contact_id', $ids)->delete();
            // Envíos (0.49.0): la guía, la historia (con la ciudad de cada paso) y los avisos.
            $counts['order_shipments'] = $ws('order_shipments')->whereIn('contact_id', $ids)->delete();
            // Sus suscripciones de la tienda (0.93.0): qué paga, cuánto y cuándo se renueva.
            $counts['store_subscriptions'] = $ws('store_subscriptions')->whereIn('contact_id', $ids)->delete();
            // Ventas que se quedaron en los chats (0.50.0): los mensajes para recuperarlas.
            $counts['chat_recoveries'] = $ws('chat_recoveries')->whereIn('contact_id', $ids)->delete();
            // Formularios de WhatsApp (0.52.0): lo que se le mandó (con los horarios que vio, cifrados).
            $counts['chat_form_sends'] = $ws('chat_form_sends')->whereIn('contact_id', $ids)->delete();
            // Comentarios de Instagram y Facebook (0.53.0): los ligados a la persona y los demás que dejó en esas cuentas.
            $counts['social_comments'] = ContactComments::query($workspace->id, $ids)->delete();
            // Cobros (0.51.0): lo pagado queda como venta sin la persona (como los pedidos); el concepto se borra y los
            // enlaces pendientes se anulan.
            $counts['payment_links_unlinked'] = $ws('payment_links')->whereIn('contact_id', $ids)->update([
                'status' => DB::raw("CASE WHEN status = 'pending' THEN 'cancelled' ELSE status END"),
                'contact_id' => null, 'conversation_id' => null, 'lead_id' => null, 'message_id' => null, 'url' => null,
                'concept' => '—', 'note' => null, 'updated_at' => now(),
            ]);
            // Tableros (0.43.0): sus tarjetas (en qué columna estaba); el tablero queda.
            $counts['board_cards'] = $ws('contact_board_cards')->whereIn('contact_id', $ids)->delete();
            $counts['messages'] = $ws('messages')->whereIn('contact_id', $ids)->delete();
            // Con el chat se va también el último traspaso entre agentes (`ai_transfer`, 0.23.0: motivo y resumen cifrados).
            $counts['conversations'] = $ws('conversations')->whereIn('contact_id', $ids)->delete();
            $runs = $ws('flow_runs')->whereIn('contact_id', $ids)->pluck('id')->all();
            foreach (array_chunk($runs, 500) as $chunk) {
                DB::table('flow_run_steps')->whereIn('run_id', $chunk)->delete();
            }
            $counts['flow_runs'] = $ws('flow_runs')->whereIn('contact_id', $ids)->delete();
            $ws('flow_threshold_skips')->whereIn('contact_id', $ids)->delete();
            $counts['campaign_recipients'] = $ws('campaign_recipients')->whereIn('contact_id', $ids)->delete();
            $ws('contact_preferences')->whereIn('contact_id', $ids)->delete();
            $counts['carts_unlinked'] = $ws('carts')->whereIn('contact_id', $ids)->update(['contact_id' => null, 'anonymous_id' => null]);
            $counts['coupons_unlinked'] = $ws('coupons_issued')->whereIn('contact_id', $ids)->update(['contact_id' => null]);
            $counts['loyalty_ledger'] = $ws('loyalty_ledger')->whereIn('contact_id', $ids)->delete();
            $counts['referrals'] = $ws('referrals')->where(fn ($q) => $q->whereIn('referrer_contact_id', $ids)->orWhereIn('friend_contact_id', $ids))->delete();
            $ws('referral_fingerprints')->whereIn('contact_id', $ids)->delete();
            $ws('affiliates')->whereIn('contact_id', $ids)->update(['contact_id' => null]);
            $counts['reviews_anonymized'] = $ws('reviews')->whereIn('contact_id', $ids)->update(['contact_id' => null, 'author_name' => null]);
            $counts['review_requests'] = $ws('review_requests')->whereIn('contact_id', $ids)->delete();
            $counts['survey_requests'] = $ws('survey_requests')->whereIn('contact_id', $ids)->delete();
            // Avisos del navegador (0.57.0): las suscripciones de la persona y las de sus navegadores, y los «avísame» que
            // iban por ellas.
            $push = $ws('shopper_push_subscriptions')->where(function ($q) use ($ids, $anonymous): void {
                $q->whereIn('contact_id', $ids);
                if ($anonymous !== []) {
                    $q->orWhereIn('anonymous_id', $anonymous);
                }
            })->pluck('id')->all();
            $counts['product_watches'] = $ws('product_watches')->where(function ($q) use ($ids, $push): void {
                $q->whereIn('contact_id', $ids);
                if ($push !== []) {
                    $q->orWhereIn('push_subscription_id', $push);
                }
            })->delete();
            $counts['push_subscriptions'] = $push === [] ? 0 : $ws('shopper_push_subscriptions')->whereIn('id', $push)->delete();
            $counts['widget_captures'] = $ws('widget_captures')->whereIn('contact_id', $ids)->delete();
            // Captación sin tienda: envíos de las páginas de captura (con lo que escribió, cifrado) y chats del QR.
            $counts['form_submissions'] = $ws('form_submissions')->whereIn('contact_id', $ids)->delete();
            $counts['landing_submissions'] = $ws('landing_submissions')->whereIn('contact_id', $ids)->delete();
            $counts['whatsapp_link_hits'] = $ws('whatsapp_link_hits')->whereIn('contact_id', $ids)->delete();
            // «Recíbelo por WhatsApp» (0.30.0): sus toques, también los que aún no escribió (por su navegador).
            $counts['widget_wa_claims'] = $ws('widget_wa_claims')->where(function ($q) use ($ids, $anonymous): void {
                $q->whereIn('contact_id', $ids);
                if ($anonymous !== []) {
                    $q->orWhereIn('anonymous_id', $anonymous);
                }
            })->delete();
            // Leads de anuncios (Meta y Google): lo que respondió en el formulario.
            $counts['lead_ad_leads'] = $ws('lead_ad_leads')->whereIn('contact_id', $ids)->delete();
            $ws('tracked_links')->whereIn('contact_id', $ids)->delete();
            // Lo que vino de ella en un embudo de otro programa (0.92.0): queda la huella de la venta, para no volver a traerla.
            $counts['lead_import_rows'] = ImportPrivacy::forget($workspace->id, $ids);
            // Fase 5: leads (con su historia y notas), citas y cotizaciones; entregas de webhooks.
            $leads = $ws('leads')->whereIn('contact_id', $ids)->pluck('id')->all();
            foreach (array_chunk($leads, 500) as $chunk) {
                $ws('lead_activities')->whereIn('lead_id', $chunk)->delete();
                $ws('lead_assistant_marks')->whereIn('lead_id', $chunk)->delete();
                $ws('lead_tasks')->whereIn('lead_id', $chunk)->delete();
            }
            $counts['lead_tasks'] = $ws('lead_tasks')->whereIn('contact_id', $ids)->delete();
            // Los archivos de sus ventas (0.92.0), con lo que hay en el disco.
            $counts['lead_files'] = LeadFiles::purge($workspace->id, 'contact_id', $ids);
            // Imagina Base (0.64.0): se olvida qué registro de Base era la persona y cada lead suyo (las huellas de lo que se
            // mandó). El registro en la lista de Base es del negocio y se queda allá; sus pedidos, ya sin la persona,
            // vuelven a pasar sin su nombre ni sus datos.
            $counts['base_records'] = 0;
            foreach ([['contacts', $ids], ['leads', $leads]] as [$source, $sourceIds]) {
                $syncs = $ws('base_syncs')->where('source', $source)->pluck('id')->all();
                foreach (array_chunk($sourceIds, 500) as $chunk) {
                    $counts['base_records'] += $syncs === [] ? 0 : $ws('base_records')->whereIn('sync_id', $syncs)->whereIn('source_id', $chunk)->delete();
                }
            }
            // Avisos (lote 0.4.0): los del centro de avisos y el registro de lo que se avisó por sus leads y citas
            // (llevan su nombre o su correo enmascarado), y los de sus pagos sin chat (0.77.0: «Ana Gómez pagó …»).
            $appointments = $ws('appointments')->whereIn('contact_id', $ids)->pluck('id')->all();
            foreach (array_chunk(array_merge($leads, $appointments, $ids), 500) as $chunk) {
                $ws('notices')->whereIn('subject_id', $chunk)->delete();
                $ws('notice_log')->whereIn('subject_id', $chunk)->delete();
            }
            $counts['leads'] = $ws('leads')->whereIn('contact_id', $ids)->delete();
            $counts['appointments'] = $ws('appointments')->whereIn('contact_id', $ids)->delete();
            // Horas apartadas, acciones del chat (con lo que respondió, cifrado) y enlaces personales (0.79.0).
            foreach (['booking_holds', 'chat_tasks', 'booking_access_links'] as $table) {
                $counts[$table] = $ws($table)->whereIn('contact_id', $ids)->delete();
            }
            // Sus paquetes de sesiones con su historia (0.83.0); el cobro queda sin sus datos.
            $ws('package_movements')->whereIn('purchase_id', $ws('package_purchases')->select('id')->whereIn('contact_id', $ids))->delete();
            $counts['package_purchases'] = $ws('package_purchases')->whereIn('contact_id', $ids)->delete();
            // Sus casos (0.91.0): quedan el número, de qué era y las fechas, sin ella. Uno abierto se anula.
            $counts['support_cases'] = CasePrivacy::forget($workspace->id, $ids);
            $counts['quotes'] = $ws('quotes')->where(function ($q) use ($ids, $anonymous): void {
                $q->whereIn('contact_id', $ids);
                if ($anonymous !== []) {
                    $q->orWhereIn('anonymous_id', $anonymous);
                }
            })->delete();
            // Las cotizaciones con renglones (0.92.0): quedan el número, las fechas y el total, sin ella.
            $counts['sales_quotes'] = QuotePrivacy::forget($workspace->id, $ids);
            // Por la persona (0.80.0: los avisos de chats y cobros no están en ClickHouse); los que solo se encuentran por su
            // evento los borra `FinishErasure`.
            $counts['webhook_deliveries'] = $ws('webhook_deliveries')->whereIn('contact_id', $ids)->delete();
            $counts['contacts'] = Contact::query()->withTrashed()->whereIn('id', $ids)->forceDelete();
            // Las copias de sus datos que se le entregaron antes (0.78.0): pierden a la persona ya, y el archivo se va con lo demás.
            $files = [];
            foreach ($exports as $export) {
                $evidence = $export->evidence ?? [];
                $files[] = (string) ($evidence['export'] ?? '');
                unset($evidence['export']);
                $export->forceFill(['contact_id' => null, 'requester' => null, 'evidence' => $evidence])->save();
            }
            $counts['calendar_events'] = $events->count();
            $counts['audiences'] = $audiences;
            $counts['sites_erase_queued'] = $this->eraseOnSites($workspace, $local, $customerRefs);
            // Junto con el borrado y no después (0.84.0): si algo falla de aquí en adelante, queda escrito qué falta.
            $request->refresh()->forceFill([
                'status' => DataRequest::ERASING, 'contact_id' => null, 'evidence' => ['deleted' => $counts] + ($request->evidence ?? []),
                'erase_pending' => ['contacts' => $ids, 'anonymous' => $anonymous, 'files' => array_values(array_filter($files))] + ($sheetRows === [] ? [] : ['sheets' => $sheetRows]),
            ])->save();
            $this->audit->handle('contact.deleted', null, ['contact' => 'ct_'.$ids[0], 'counts' => $counts], $workspace->id, null, $userId);

            return true;
        });
        if (! $erased) {
            return $request->refresh()->evidence['deleted'] ?? [];
        }
        // Su navegador deja de llevar a su perfil desde ya: lo que haga ahora es de un visitante sin nombre.
        foreach ($anonymous as $anon) {
            Cache::forget(RedisKey::for($workspace->id, 'anon:'.$anon));
        }

        $context = ['workspace' => $workspace->id, 'request' => $request->id];
        KeepGoing::run('privacy.erase_calendar', function () use ($workspace, $events): void {
            foreach ($events as $event) {
                RemoveCalendarEvent::dispatch($workspace->id, (string) $event->staff_id, (string) $event->external_calendar_event_id);
            }
        }, $context);
        KeepGoing::run('privacy.erase_money', function () use ($workspace, $owed, $parts, $unused): void {
            foreach (PaymentLink::query()->whereIn('id', $owed)->get() as $link) {
                HoldTeamNotice::orphan($workspace, $link, $parts[$link->id] ?? null);
            }
            foreach (PaymentLink::query()->whereIn('id', array_map('strval', array_keys($unused)))->get() as $link) {
                PackageTeamNotice::orphan($workspace, $link, $unused[$link->id]);
            }
        }, $context);
        // Su actividad en ClickHouse, aparte y con reintentos: puede tardar o no responder. Si ni encolarlo se puede, lo hace
        // `igr:privacy:finish` en la próxima hora.
        KeepGoing::run('privacy.erase_activity', fn () => EraseActivity::dispatch($workspace->id, $request->id), $context);

        return $request->refresh()->evidence['deleted'] ?? [];
    }

    /**
     * El correo y el teléfono de la persona (y de los contactos que absorbió), leídos antes de borrar, para el borrado
     * local en los sitios. Nunca salen de la memoria del proceso salvo en el job cifrado.
     *
     * @param  list<string>  $ids
     * @return array{emails: list<string>, phones: list<string>}
     */
    private function localData(array $ids): array
    {
        $emails = [];
        $phones = [];
        foreach (Contact::query()->withTrashed()->whereIn('id', $ids)->get(['id', 'email', 'phone']) as $c) {
            $email = strtolower(trim((string) $c->getAttribute('email')));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[] = $email;
            }
            $phone = (string) $c->getAttribute('phone');
            if (preg_match('/^\+[1-9]\d{6,14}$/', $phone) === 1) {
                $phones[] = $phone;
            }
        }

        return ['emails' => array_values(array_unique($emails)), 'phones' => array_values(array_unique($phones))];
    }

    /**
     * Pide a cada sitio activo con el plugin 0.1.15 o más nuevo que borre lo que guarda de la persona
     * (`privacy.erase_local`), después de que el hub ya la borró. Devuelve cuántos sitios quedaron en la cola.
     *
     * @param  array{emails: list<string>, phones: list<string>}  $local
     * @param  array<string, list<string>>  $customerRefs  por ID de sitio
     */
    private function eraseOnSites(Workspace $workspace, array $local, array $customerRefs): int
    {
        $queued = 0;
        foreach (Site::query()->where('workspace_id', $workspace->id)->get() as $site) {
            $refs = array_values(array_unique(array_filter($customerRefs[$site->id] ?? [], fn (string $r) => preg_match('/^wc:[1-9]\d{0,19}$/', $r) === 1)));
            if (! EraseSiteLocalData::supports($site) || ($local['emails'] === [] && $local['phones'] === [] && $refs === [])) {
                continue;
            }
            EraseSiteLocalData::dispatch($workspace->id, $site->id, $local['emails'], $local['phones'], $refs)->afterCommit();
            $queued++;
        }

        return $queued;
    }
}
