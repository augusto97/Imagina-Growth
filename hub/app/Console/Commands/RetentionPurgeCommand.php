<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Agency\Alerts\AgencyAlerts;
use App\Domain\BankNotices\Support\BankNoticePrivacy;
use App\Domain\Cases\Support\CasePrivacy;
use App\Domain\Contacts\Support\ImportIssues;
use App\Domain\Flows\Watches\WatchList;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Messaging\Actions\ArchiveOldMessages;
use App\Domain\Messaging\Email\Mailbox\ForgetMail;
use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\WebChat\Verify\CheckRecords;
use App\Domain\Services\Leads\Import\ImportPrivacy;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Purga por retención (R14), cada noche. Borra por lotes (sin bloquear las tablas) lo que ya no sirve y puede llevar
 * datos personales o crecer sin fin. Los plazos van en `config/igr.php` (`retention`, en días):
 *
 * | Qué | Plazo |
 * |---|---|
 * | `ingest_rejections` (muestras de eventos rechazados) | 7 (`igr.ingest.rejection_retention_days`) |
 * | `failed_jobs` (trabajos fallidos, cifrados si llevan datos personales) | 30 |
 * | `job_batches` terminados | 7 |
 * | `site_connect_codes` vencidos o usados | 7 |
 * | `workspace_invitations` sin aceptar, después de vencer | 30 |
 * | `password_reset_tokens` (vencen a los 60 minutos) | 1 |
 * | `flow_run_steps` de recorridos terminados (cumplimiento.md §10: pasos de flujos, 6 meses) | 180 |
 * | `ai_agent_turns` (registro del agente de ventas, con textos) | 180 |
 * | `notices` (centro de avisos de la app, lote 0.4.0) y `notice_log` (qué se avisó por cada cita o lead) | 180 |
 * | el ejemplo de cada lección del agente (`ai_agent_lessons.example`, con lo que escribió el cliente; la lección queda) | 180 |
 * | el contexto y la respuesta sugerida de cada pregunta del agente al dueño (`ai_agent_questions`, 0.13.0: cómo lo preguntaron los clientes y lo que respondió el equipo; la pregunta y la respuesta del dueño quedan) | 180 |
 * | las propuestas ya resueltas del agente para ordenar lo que sabe (`ai_agent_proposals` aplicadas, descartadas o que ya no aplican, 0.14.0) | 180 |
 * | `ai_contact_memories` que no se tocan hace tanto como dura un mensaje (lo que la IA recuerda de cada persona) | 730 |
 * | el motivo de la nota de cada chat (`ai_conversation_scores.reason`, 0.18.0; la nota, el tema y el resultado quedan para las cifras) | 180 |
 * | el comentario que se le dejó a quien atendió, lo que contestó y por qué pidió revisar la nota (`ai_conversation_scores.comment`, `reply` y `recheck_note`, 0.88.0), desde que se escribieron | 180 |
 * | las corridas de los casos de prueba del agente (`ai_agent_test_runs` y `ai_agent_test_results`, con la conversación simulada) y los casos sueltos que prueban una respuesta de «Lo que más te frena» (`ai_agent_test_cases` con estado `trial`, 0.89.0) | 180 |
 * | lo que hicieron las acciones propias del agente (`ai_agent_action_runs`, 0.22.0: lo que se mandó y lo que volvió) | 180 |
 * | lo que la IA le preguntó al equipo desde un chat (`ai_team_questions`, 0.87.0: la pregunta y lo que contestaron) | 180 |
 * | los pedidos de los que la IA quedó de avisar (`ai_order_checks`, 0.87.0) | 180 |
 * | qué filas anotó el agente en las hojas del negocio (`ai_agent_sheet_rows`, 0.90.0: el código y de quién es, sin lo que dice; con eso se vacían si la persona pide borrar sus datos), igual que los mensajes | 730 |
 * | las comprobaciones de quién es la persona en el chat de la web que nadie terminó (`web_chat_checks`, 0.90.0: el código, en huella, ya venció) | 31 (`CheckRecords::UNFINISHED_DAYS`) |
 * | las que sí terminó (cuándo y con qué correo o WhatsApp, tapado), igual que los mensajes | 730 |
 * | las conversaciones de «Entrenar» sin actividad (`ai_agent_trainings` y sus `ai_agent_training_messages`, 0.38.0; lo que se aplicó queda en lo que sabe) | 180 |
 * | `ai_conversation_scores` (la calificación de cada chat), igual que los mensajes | 730 |
 * | `send_deferral_days` (cuántos mensajes se aplazaron por día y motivo, 0.34.0; la pantalla mira dos semanas) | 180 |
 * | `calls` (las llamadas de WhatsApp, 0.35.0: fecha, duración y quién atendió; sin audio ni texto), igual que los mensajes | 730 |
 * | `call_permission_requests` (cuándo se pidió permiso para llamar y qué respondió, 0.36.0), igual que los mensajes | 730 |
 * | `social_comments` (los comentarios de Instagram y Facebook de «Comentarios», 0.53.0), igual que los mensajes | 730 |
 * | `shopper_push_subscriptions` vencidas o de baja (avisos del navegador, 0.57.0: el endpoint cifrado ya no sirve), desde `ended_at` | 30 |
 * | `inbox_presence_sessions` (las horas conectadas de cada persona en la bandeja, 0.47.0; las métricas miran 90 días) | 400 |
 * | `inbox_transfers` (qué chats se pasaron de una persona a otra desde «Ahora», 0.88.0; se deshacen en los primeros minutos y la historia de cada chat queda) | 30 |
 * | `inbox_bulk_sends` (las respuestas rápidas enviadas a varios chats, 0.88.0: qué pasó con cada uno; los mensajes quedan en su chat) | 30 |
 * | el archivo con las filas para corregir de cada importación de contactos (0.78.0, cifrado en disco) | 7 (`ImportIssues::DAYS`) |
 * | el embudo de otro programa (`lead_imports`, 0.92.0): los archivos, lo que se leyó y lo que se guardó para deshacerlo; las cuentas y qué ventas ya se trajeron quedan | 7 (`LeadImport::DAYS`) |
 * | `booking_access_links` (los enlaces personales para agendar, 0.79.0), después de vencer | 90 (`igr.retention.booking_access_links`) |
 * | lo que respondió la persona en cada acción del chat (`chat_tasks.data`, 0.79.0; la nota del chat queda), desde que terminó | 90 (`igr.retention.chat_task_data`) |
 * | `agency_alerts` (lo que se le cayó a los clientes de una agencia, 0.87.0), desde que terminó | 90 (`AgencyAlerts::KEEP_DAYS`) |
 * | `home_dismissals` (lo que cada persona quitó de «Para hoy» o de una sección), después de vencer | 7 |
 * | `home_brief_states` (qué puntos de «Para hoy» vio cada persona y de cuáles se le avisó, 0.89.0) y `home_brief_fixes` (el arreglo que se preparó y qué quedó hecho), desde la última vez que se tocaron | 180 (`igr.retention.home_brief`) |
 * | `help_feedback` (lo que buscaron y no encontraron en la página de ayuda y si cada respuesta sirvió, 0.91.0; sumado por día y sin nada de la persona) | 180 |
 * | `flow_watch_hits` (con qué espera entró cada chat o cita a una automatización «Cuando algo no pasa», 0.93.0), desde que entró. Nunca menos de los 30 días que esas reglas miran hacia atrás, o lo viejo volvería a entrar | 90 (`igr.retention.flow_watch_hits`) |
 * | `message_condition_reads` (qué ideas de «Si el cliente dice…» se leyeron en cada mensaje, 0.93.0: cuáles y en qué parte, sin el texto), desde que se leyó | 90 (`igr.retention.message_condition_reads`) |
 * | `chat_incidents` (por qué problema escribieron varias personas y qué chats fueron, 0.93.0: sin mensajes), desde que empezó | 180 (`igr.retention.chat_incidents`) |
 * | `agent_moments` (los avisos del momento del agente, 0.93.0), después de vencer | 90 (`igr.retention.agent_moments`) |
 * | el correo o el WhatsApp de quien aprueba una campaña con un enlace (`approval_requests.approver_contact`, 0.94.0; el nombre queda con la prueba), desde que vence el enlace | 90 (`igr.retention.approval_contacts`) |
 * | la prueba de cada aprobación (`approval_items` y su `approval_requests`, 0.94.0: quién, cuándo y qué vio), igual que los mensajes | 730 |
 * | los correos que no fueron un chat (`inbound_emails` en «Otros correos», 0.96.0: quién, el asunto y el correo entero); los que sí, con su mensaje | 30 (`InboundEmail::KEEP_DAYS`) |
 * | los pagos que avisó el banco (`bank_payments`, 0.96.0): los que nadie enseñó a leer o no se pudieron comprobar, a los 30 días; los que no son de nadie, al año; el correo de los demás, a los 30 días de resueltos, y quién pagó, con los mensajes | 365 (`BankPayment::KEEP_DAYS`) |
 * | lo que dicen los casos cerrados (`support_cases`, 0.91.0: textos, historia, archivos y de quién era; el número, el tipo y las fechas quedan), igual que los mensajes y nunca menos de un año | 730 |
 *
 * | `messages` (cumplimiento.md §10: 24 meses), con sus `tracked_links` y `message_attachments`, después de sumarlos al
 *   archivo agregado `message_archive_daily` (ArchiveOldMessages; nunca menos de lo que protege la atribución) | 730 |
 *
 * Además: `webhook_deliveries` a los 30 días (`igr:webhooks:prune`), `conversion_deliveries` de ClickHouse a los
 * 90 días (TTL de la tabla, `database/clickhouse/0305_conversion_deliveries_ttl.sql`) y `inbox_held_sends` (lo que esperaba por si
 * lo deshacían, 0.88.0) al día siguiente de salir o deshacerse, o a la semana si no pudo salir (`igr:inbox:held`). La auditoría y la
 * evidencia de consentimiento no se purgan aquí.
 */
final class RetentionPurgeCommand extends Command
{
    protected $signature = 'igr:retention:purge {--dry-run : Solo cuenta lo que borraría}';

    protected $description = 'Borra los registros viejos según los plazos de retención';

    private const BATCH = 5000;

    public function handle(ArchiveOldMessages $messages): int
    {
        $days = fn (string $key, int $default): int => max(1, (int) config("igr.retention.{$key}", $default));
        $now = now();
        $results = [
            'ingest_rejections' => $this->purge(DB::table('ingest_rejections')->where('created_at', '<', $now->copy()->subDays(max(1, (int) config('igr.ingest.rejection_retention_days', 7))))),
            'failed_jobs' => $this->purge(DB::table((string) config('queue.failed.table', 'failed_jobs'))->where('failed_at', '<', $now->copy()->subDays($days('failed_jobs', 30)))),
            'job_batches' => $this->purge(DB::table('job_batches')->whereNotNull('finished_at')->where('finished_at', '<', $now->copy()->subDays($days('job_batches', 7))->getTimestamp())),
            'site_connect_codes' => $this->purge(DB::table('site_connect_codes')->where(fn ($q) => $q->where('expires_at', '<', $now->copy()->subDays($days('connect_codes', 7)))
                ->orWhere('used_at', '<', $now->copy()->subDays($days('connect_codes', 7))))),
            'workspace_invitations' => $this->purge(DB::table('workspace_invitations')->whereNull('accepted_at')->where('expires_at', '<', $now->copy()->subDays($days('invitations', 30)))),
            'password_reset_tokens' => $this->purge(DB::table('password_reset_tokens')->where('created_at', '<', $now->copy()->subDays($days('password_resets', 1))), 'email'),
            'flow_run_steps' => $this->purge(DB::table('flow_run_steps')->where('executed_at', '<', $now->copy()->subDays($days('flow_run_steps', 180)))
                ->whereIn('run_id', DB::table('flow_runs')->select('id')->whereIn('status', ['completed', 'exited', 'failed']))),
            'ai_agent_turns' => $this->purge(DB::table('ai_agent_turns')->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            'notices' => $this->purge(DB::table('notices')->where('created_at', '<', $now->copy()->subDays($days('notices', 180)))),
            'notice_log' => $this->purge(DB::table('notice_log')->where('created_at', '<', $now->copy()->subDays($days('notices', 180)))),
            'ai_agent_lesson_examples' => $this->clear(DB::table('ai_agent_lessons')->whereNotNull('example')
                ->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))), ['example' => null]),
            'ai_agent_question_context' => $this->clear(DB::table('ai_agent_questions')->whereNotNull('context')
                ->where('updated_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))), ['context' => null, 'proposed_answer' => null]),
            'ai_agent_proposals' => $this->purge(DB::table('ai_agent_proposals')->whereIn('status', ['applied', 'dismissed', 'stale'])
                ->where('updated_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            'ai_contact_memories' => $this->purge(DB::table('ai_contact_memories')->where('updated_at', '<', $now->copy()->subDays($days('messages', 730)))),
            // Calidad medible (0.18.0): el motivo de la nota y las conversaciones simuladas son textos; las cifras se quedan.
            'ai_conversation_score_reasons' => $this->clear(DB::table('ai_conversation_scores')->whereNotNull('reason')
                ->where('scored_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))), ['reason' => null]),
            // Calidad por asesor (0.88.0): lo que se dijeron quien administra y quien atendió.
            'ai_conversation_score_comments' => $this->clear(DB::table('ai_conversation_scores')->whereNotNull('comment')
                ->where('commented_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))), ['comment' => null, 'reply' => null]),
            'ai_conversation_score_rechecks' => $this->clear(DB::table('ai_conversation_scores')->whereNotNull('recheck_note')
                ->where('recheck_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))), ['recheck_note' => null]),
            'ai_conversation_scores' => $this->purge(DB::table('ai_conversation_scores')->where('scored_at', '<', $now->copy()->subDays($days('messages', 730)))),
            'ai_agent_test_results' => $this->purge(DB::table('ai_agent_test_results')->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            'ai_agent_test_runs' => $this->purge(DB::table('ai_agent_test_runs')->whereIn('status', ['done', 'failed'])
                ->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            // «¿La probamos con 3 de esos chats?» (0.89.0): un día después que sus resultados, que se borran por el caso si la persona pide borrar sus datos.
            'ai_agent_trial_cases' => $this->purge(DB::table('ai_agent_test_cases')->where('status', AgentTestCase::TRIAL)
                ->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180) + 1))),
            // Acciones propias (0.22.0): lo que se mandó a los sistemas del negocio y lo que volvió, como los turnos.
            'ai_agent_action_runs' => $this->purge(DB::table('ai_agent_action_runs')->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            // Lo que la IA le preguntó al equipo (0.87.0): con textos de sus chats, como los turnos.
            'ai_team_questions' => $this->purge(DB::table('ai_team_questions')->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            'ai_order_checks' => $this->purge(DB::table('ai_order_checks')->where('created_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            // Las filas que anotó el agente (0.90.0): sin su código no se podrían vaciar si la persona pide borrar sus datos.
            'ai_agent_sheet_rows' => $this->purge(DB::table('ai_agent_sheet_rows')->where('created_at', '<', $now->copy()->subDays($days('messages', 730)))),
            // Comprobar quién es (0.90.0): los códigos viejos. Las que sí lo comprobaron dicen de quién es ese chat: duran lo que sus mensajes.
            'web_chat_checks' => $this->purge(DB::table('web_chat_checks')->whereNull('verified_at')
                ->where('created_at', '<', $now->copy()->subDays($days('web_chat_checks', CheckRecords::UNFINISHED_DAYS)))),
            'web_chat_checks_verified' => $this->purge(DB::table('web_chat_checks')->whereNotNull('verified_at')
                ->where('created_at', '<', $now->copy()->subDays($days('messages', 730)))),
            // «Entrenar» (0.38.0): las conversaciones sin actividad, primero sus mensajes; lo que se aplicó ya está en lo que sabe.
            'ai_agent_training_messages' => $this->purge(DB::table('ai_agent_training_messages')->whereIn('training_id', DB::table('ai_agent_trainings')
                ->select('id')->where('updated_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180))))),
            'ai_agent_trainings' => $this->purge(DB::table('ai_agent_trainings')->where('updated_at', '<', $now->copy()->subDays($days('ai_agent_turns', 180)))),
            // Reglas de envío (0.34.0, M10): el conteo de aplazamientos por día; «Reglas de envío» mira esta semana y la anterior.
            'send_deferral_days' => $this->purge(DB::table('send_deferral_days')->where('day', '<', $now->copy()->subDays($days('send_deferral_days', 180))->toDateString())),
            // Llamadas de WhatsApp (0.35.0): 24 meses, como los mensajes (nunca las que siguen sonando o en curso).
            'calls' => $this->purge(DB::table('calls')->where('started_at', '<', $now->copy()->subDays($days('messages', 730)))
                ->whereNotIn('status', ['ringing', 'answered'])),
            // Permiso para llamar (0.36.0): los pedidos viejos (los topes de Meta miran 7 días); el permiso vigente queda.
            'call_permission_requests' => $this->purge(DB::table('call_permission_requests')->where('sent_at', '<', $now->copy()->subDays($days('messages', 730)))),
            'social_comments' => $this->purge(DB::table('social_comments')->where('commented_at', '<', $now->copy()->subDays($days('messages', 730)))),
            'shopper_push_subscriptions' => $this->purge(DB::table('shopper_push_subscriptions')->whereIn('status', ['expired', 'unsubscribed'])
                ->where('ended_at', '<', $now->copy()->subDays($days('push_subscriptions', ShopperPush::RETENTION_DAYS)))),
            // Atención medible (0.47.0): los tramos conectados de cada persona; las métricas de la bandeja miran 90 días.
            'inbox_presence_sessions' => $this->purge(DB::table('inbox_presence_sessions')->where('last_seen_at', '<', $now->copy()->subDays($days('presence_sessions', 400)))),
            // El equipo en orden (0.88.0): las listas de chats que se pasaron; deshacer dura minutos.
            'inbox_transfers' => $this->purge(DB::table('inbox_transfers')->where('created_at', '<', $now->copy()->subDays($days('inbox_transfers', 30)))),
            'inbox_bulk_sends' => $this->purge(DB::table('inbox_bulk_sends')->where('created_at', '<', $now->copy()->subDays($days('inbox_bulk_sends', 30)))),
            // Citas con reglas y acciones en el chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §10).
            'booking_access_links' => $this->purge(DB::table('booking_access_links')->where('expires_at', '<', $now->copy()->subDays($days('booking_access_links', 90)))),
            'chat_task_data' => $this->clear(DB::table('chat_tasks')->whereNotNull('data')->whereNotNull('ended_at')
                ->where('ended_at', '<', $now->copy()->subDays($days('chat_task_data', 90))), ['data' => null]),
            // Agencias (0.87.0): lo que se le cayó a un cliente y ya terminó; lo que sigue caído hace falta para saber cuándo vuelve.
            'agency_alerts' => $this->purge(DB::table('agency_alerts')->whereNotNull('closed_at')->where('closed_at', '<', $now->copy()->subDays($days('agency_alerts', AgencyAlerts::KEEP_DAYS)))),
            // «Para hoy» (0.89.0): un descarte vencido ya no dice nada; lo guardado de un punto que nadie toca en meses, tampoco.
            'home_dismissals' => $this->trim(DB::table('home_dismissals')->where('until', '<', $now->copy()->subDays(7))),
            'home_brief_states' => $this->trim(DB::table('home_brief_states')->where('updated_at', '<', $now->copy()->subDays($days('home_brief', 180)))),
            'home_brief_fixes' => $this->purge(DB::table('home_brief_fixes')->where('updated_at', '<', $now->copy()->subDays($days('home_brief', 180)))),
            // «Cuando algo no pasa» (0.93.0): más días de los que la revisión mira hacia atrás.
            'flow_watch_hits' => $this->trim(DB::table('flow_watch_hits')->where('entered_at', '<', $now->copy()->subDays(max(2 * WatchList::LOOK_BACK_DAYS, $days('flow_watch_hits', 90))))),
            // «Si el cliente dice…» (0.93.0): lo que se leyó de cada mensaje; las cifras de cada idea quedan en `message_conditions`.
            'message_condition_reads' => $this->purge(DB::table('message_condition_reads')->where('created_at', '<', $now->copy()->subDays($days('message_condition_reads', 90))), 'message_id'),
            // «Muchos escriben por lo mismo» (0.93.0; los chats se van en cascada) y los avisos del momento que ya vencieron.
            'chat_incidents' => $this->purge(DB::table('chat_incidents')->where('started_at', '<', $now->copy()->subDays($days('chat_incidents', 180)))),
            'agent_moments' => $this->purge(DB::table('agent_moments')->where('ends_at', '<', $now->copy()->subDays($days('agent_moments', 90)))),
            // Importaciones (0.78.0): el archivo cifrado con las filas para corregir.
            'contact_import_issues' => ImportIssues::purge((bool) $this->option('dry-run')),
            // La página de ayuda (0.91.0): la lista mira dos meses y el orden de las respuestas, tres.
            'help_feedback' => $this->purge(DB::table('help_feedback')->where('day', '<', $now->copy()->subDays($days('help_feedback', 180))->toDateString())),
            // «Traer mi embudo» (0.92.0): ya no se puede deshacer, así que sobra todo lo que decía de las personas.
            'lead_imports' => rescue(fn (): int => ImportPrivacy::expire((bool) $this->option('dry-run'))),
            // Aprobar con un enlace (0.94.0): cómo escribirle a quien aprueba, lo justo para volver a pedirle; la prueba, lo que duran los
            // mensajes. Una campaña que todavía no llega a su fecha se queda, aunque la hayan pedido hace mucho.
            'approval_contacts' => $this->clear(DB::table('approval_requests')->whereNotNull('approver_contact')
                ->where('expires_at', '<', $now->copy()->subDays($days('approval_contacts', 90))), ['approver_contact' => null]),
            'approval_items' => $this->purge(DB::table('approval_items')->where('created_at', '<', $now->copy()->subDays($days('messages', 730)))
                ->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '<', $now))),
            'approval_requests' => $this->purge(DB::table('approval_requests')->where('created_at', '<', $now->copy()->subDays($days('messages', 730)))
                ->whereNotIn('id', DB::table('approval_items')->select('request_id'))),
            // Los correos que no fueron un chat (0.96.0), con el correo entero.
            'inbound_emails' => rescue(fn (): int => ForgetMail::expired($now->toImmutable(), ArchiveOldMessages::retentionDays(), (bool) $this->option('dry-run'))),
            // El código con el que Gmail confirma un reenvío (0.96.0), si nadie lo usó.
            'mail_confirmations' => GmailConfirmation::expired($now->toImmutable(), (bool) $this->option('dry-run')),
            // Casos (0.91.0): la fila se queda, o su número se podría repetir.
            'bank_payments' => rescue(fn (): int => BankNoticePrivacy::expire($now->toImmutable(), $days('messages', 730), (bool) $this->option('dry-run'))),
            'support_cases' => rescue(fn (): int => CasePrivacy::expire($now->copy()->subDays($days('messages', 730)), (bool) $this->option('dry-run'))),
        ];
        try {
            $results += $messages->handle((bool) $this->option('dry-run'));
        } catch (Throwable $e) {
            report($e);
            $results['messages'] = null;
        }
        foreach ($results as $table => $count) {
            $this->line(sprintf('%s: %s', $table, $count === null ? __('no se pudo') : (string) $count));
        }

        return in_array(null, $results, true) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Vacía columnas (o cuenta, en --dry-run) por lotes de 5.000 filas: la fila se queda, lo personal no.
     *
     * @param  Builder  $query
     * @param  array<string, null>  $values
     */
    private function clear($query, array $values): ?int
    {
        try {
            if ($this->option('dry-run')) {
                return (int) $query->count();
            }
            $total = 0;
            do {
                $ids = (clone $query)->limit(self::BATCH)->pluck('id')->all();
                $updated = $ids === [] ? 0 : DB::table($query->from)->whereIn('id', $ids)->update($values);
                $total += $updated;
            } while ($updated > 0 && count($ids) === self::BATCH);

            return $total;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Como `purge`, para las tablas sin un identificador propio (su clave es de varias columnas).
     *
     * @param  Builder  $query
     */
    private function trim($query): ?int
    {
        try {
            if ($this->option('dry-run')) {
                return (int) $query->count();
            }
            $total = 0;
            do {
                $total += $deleted = (clone $query)->limit(self::BATCH)->delete();
            } while ($deleted === self::BATCH);

            return $total;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Borra (o cuenta, en --dry-run) por lotes de 5.000 filas.
     *
     * @param  Builder  $query
     */
    private function purge($query, string $key = 'id'): ?int
    {
        try {
            if ($this->option('dry-run')) {
                return (int) $query->count();
            }
            $total = 0;
            do {
                $ids = (clone $query)->limit(self::BATCH)->pluck($key)->all();
                $deleted = $ids === [] ? 0 : DB::table($query->from)->whereIn($key, $ids)->delete();
                $total += $deleted;
            } while ($deleted > 0 && count($ids) === self::BATCH);

            return $total;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
