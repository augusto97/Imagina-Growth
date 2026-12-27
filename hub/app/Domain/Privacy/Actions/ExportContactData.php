<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Actions;

use App\Analytics\Ch;
use App\Domain\BankNotices\Support\BankNoticePrivacy;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageFigures;
use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Cases\Support\CasePrivacy;
use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Models\ConsentEvent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Comments\Support\ContactComments;
use App\Domain\Messaging\Email\Mailbox\ForgetMail;
use App\Domain\Messaging\Email\Mailbox\MailSenders;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\WebChat\Verify\CheckRecords;
use App\Domain\SalesQuotes\Support\QuotePrivacy;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Close\LeadProposals;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\LeadFile;
use App\Domain\Services\Leads\Qualification\Qualification;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Derecho de acceso (cumplimiento.md §9): todo lo que el hub guarda de una
 * persona — perfil, identificadores, pedidos, consentimientos con su
 * evidencia, encuestas, notas, leads, citas, cotizaciones y eventos — en un JSON.
 */
final class ExportContactData
{
    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, Contact $contact): array
    {
        $ids = self::contactIds($contact);
        $topics = ConversationTopic::query()->whereIn('id', ConversationScore::query()->whereIn('contact_id', $ids)->select('topic_id'))->pluck('name', 'id')->all();
        $anonymous = array_values(ContactIdentity::query()->whereIn('contact_id', $ids)->where('type', 'anonymous_id')->pluck('value')->map(fn ($v) => (string) $v)->all());

        $events = Ch::forWorkspace($workspace)->select(
            'SELECT toString(event_id) AS event_id, event, occurred_at, source_type, page_type, path, channel, city, product_id, order_id, toString(revenue) AS revenue, currency, toJSONString(properties) AS properties
             FROM events WHERE workspace_id = {workspace_id:UInt32} AND (has({ids:Array(String)}, contact_id) OR has({anon:Array(String)}, anonymous_id))
             ORDER BY occurred_at LIMIT 50000',
            ['ids' => self::chArray($ids), 'anon' => self::chArray($anonymous)],
        );

        return [
            'generated_at' => now()->toIso8601String(),
            'workspace' => ['name' => $workspace->name, 'legal_name' => $workspace->getAttribute('legal_name')],
            'profile' => [
                'id' => $contact->publicId(),
                'first_name' => $contact->first_name, 'last_name' => $contact->last_name,
                'email' => $contact->email, 'phone' => $contact->phone,
                'city' => $contact->getAttribute('city'), 'region_code' => $contact->getAttribute('region_code'), 'country' => $contact->getAttribute('country'),
                'birthday' => $contact->getAttribute('birthday')?->toDateString(),
                'renewal_at' => $contact->getAttribute('renewal_at')?->toDateString(),
                'lifecycle_stage' => $contact->getAttribute('lifecycle_stage'),
                'orders_count' => $contact->getAttribute('orders_count'), 'revenue_total_ws' => (string) $contact->getAttribute('revenue_total_ws'),
                'rfm_segment' => $contact->getAttribute('rfm_segment'), 'hdyhau' => $contact->getAttribute('hdyhau'),
                'tags' => $contact->getAttribute('tags'), 'custom_attributes' => $contact->getAttribute('custom_attributes'),
                // Qué datos llenó el agente con IA y desde qué chat (0.24.0).
                'custom_attributes_by_ai' => ContactFieldValues::aiFilled($contact),
                'first_seen_at' => $contact->first_seen_at?->toIso8601String(), 'last_seen_at' => $contact->last_seen_at?->toIso8601String(),
            ],
            'identifiers' => ContactIdentity::query()->whereIn('contact_id', $ids)->get(['type', 'value', 'first_seen_at', 'last_seen_at'])
                ->map(fn ($i) => ['type' => $i->type, 'value' => in_array($i->type, ['email_hash', 'phone_hash'], true) ? '(índice cifrado)' : $i->value, 'first_seen_at' => $i->getAttribute('first_seen_at')?->toIso8601String()])->all(),
            'orders' => Order::query()->whereIn('contact_id', $ids)->with('items')->orderBy('created_at')->get()
                ->map(fn (Order $o) => [
                    'number' => $o->getAttribute('number'), 'status' => $o->status, 'created_at' => $o->created_at?->toIso8601String(),
                    'total' => $o->total, 'currency' => $o->getAttribute('currency'), 'payment_method' => $o->getAttribute('payment_method_title'),
                    'items' => $o->items->map(fn ($i) => ['name' => $i->getAttribute('name'), 'qty' => (string) $i->getAttribute('qty'), 'line_total' => (string) $i->getAttribute('line_total')])->all(),
                ])->all(),
            'consents' => ContactConsent::query()->whereIn('contact_id', $ids)->get(['channel', 'purpose', 'status', 'source', 'legal_text_version', 'granted_at', 'revoked_at'])->toArray(),
            'consent_evidence' => ConsentEvent::query()->whereIn('contact_id', $ids)->orderBy('occurred_at')->get(['channel', 'purpose', 'action', 'source', 'legal_text_version', 'evidence', 'occurred_at'])->toArray(),
            'surveys' => DB::table('survey_responses')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->get(['answers', 'created_at'])->map(fn ($r) => ['answers' => json_decode((string) $r->answers, true), 'created_at' => $r->created_at])->all(),
            'notes' => DB::table('contact_notes')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->pluck('created_at')->map(fn ($d) => ['created_at' => $d, 'body' => '(nota interna del negocio)'])->all(),
            // Lo que el agente con IA recuerda de la persona por lo que ella escribió (0.12.0).
            'ai_memory' => ContactMemory::query()->whereIn('contact_id', $ids)->get()
                ->map(fn (ContactMemory $m) => ['facts' => $m->texts(), 'pending' => $m->pending, 'updated_at' => $m->updated_at?->toIso8601String()])->all(),
            // Sus mensajes y los que recibió, con el texto (0.78.0).
            'messages' => self::messages($ids),
            // Los correos suyos que no fueron a un chat (0.96.0), mientras se guardan.
            'other_emails' => InboundEmail::query()->whereIn('id', ForgetMail::theirs($workspace->id, $ids, ForgetMail::addresses($workspace->id, $ids))->where('state', '!=', InboundEmail::CHAT)->select('id'))
                ->orderBy('received_at')->get()->map(fn (InboundEmail $e) => ['received_at' => $e->received_at->toIso8601String(), 'from' => $e->writer['email'] ?? null, 'subject' => $e->subject])->all(),
            // Los pagos suyos que avisó el banco del negocio (0.96.0).
            'bank_payments' => BankNoticePrivacy::export($workspace->id, $ids),
            // Lo que el negocio dijo de los correos de su dirección (0.96.0): si entran siempre como chat o nunca.
            'email_rules' => MailSenders::ofPerson($workspace->id, ForgetMail::addresses($workspace->id, $ids))->orderBy('id')->get()
                ->map(fn (InboundMailSender $s) => ['address' => $s->address, 'goes_to' => $s->goes_to, 'since' => $s->updated_at->toIso8601String()])->all(),
            // Acciones propias del agente (0.22.0): lo que se consultó o cambió en los sistemas del negocio con sus datos.
            'ai_agent_actions' => AgentActionRun::query()->where('is_test', false)->where(fn ($q) => $q->whereIn('contact_id', $ids)
                ->orWhereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id')))
                ->orderBy('created_at')->get()
                ->map(fn (AgentActionRun $r) => ['action' => $r->action_name, 'status' => $r->status, 'input' => (array) ($r->input ?? []), 'output' => (array) ($r->output ?? []),
                    'created_at' => $r->created_at?->toIso8601String()])->all(),
            // Cómo calificó la IA la atención de cada chat (0.18.0): de qué fue y cómo quedó la persona. Lo que se dicen por esa nota quien
            // administra y quien atendió es interno (0.88.0).
            'chat_quality' => ConversationScore::query()->whereIn('contact_id', $ids)->orderBy('scored_at')->get()
                ->map(fn (ConversationScore $s) => ['at' => $s->scored_at->toIso8601String(), 'score' => $s->score, 'topic' => $s->topic_id !== null ? ($topics[$s->topic_id] ?? null) : null,
                    'sentiment' => $s->sentiment, 'reason' => $s->reason, 'comment' => $s->comment !== null ? '(nota interna del negocio)' : null])->all(),
            // Lo que el agente anotó de la persona en las hojas del negocio (0.90.0): en cuál y con qué código. Lo que dice está en `ai_agent_actions`.
            'sheet_rows' => AgentSheetRow::query()->where(fn ($q) => $q->whereIn('contact_id', $ids)
                ->orWhereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id')))
                ->with('sheetLink')->orderBy('created_at')->get()
                ->map(fn (AgentSheetRow $r) => ['sheet' => $r->sheetLink === null ? null : $r->sheetLink->file_name.' · '.$r->sheetLink->tab_name, 'code' => $r->code, 'created_at' => $r->created_at?->toIso8601String()])->all(),
            // Lo que la IA le preguntó al equipo por sus chats (0.87.0) y lo que le contestaron.
            'ai_team_questions' => TeamQuestion::query()->where(fn ($q) => $q->whereIn('contact_id', $ids)
                ->orWhereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id')))
                ->orderBy('created_at')->get()
                ->map(fn (TeamQuestion $q) => ['question' => $q->question, 'context' => $q->context, 'answer' => $q->answer, 'status' => $q->status,
                    'created_at' => $q->created_at?->toIso8601String(), 'answered_at' => $q->answered_at?->toIso8601String()]
                    // Lo que la IA pidió permiso para hacer (0.90.0): con qué datos y qué decidieron.
                    + ($q->isApproval() ? ['wanted_to_do' => $q->proposal['name'] ?? null, 'data' => (array) ($q->proposal['values'] ?? []), 'decision' => $q->decision()] : []))->all(),
            // Los pedidos de los que la IA quedó de avisarle (0.87.0) y en qué quedó cada uno.
            'ai_order_checks' => OrderCheck::query()->where(fn ($q) => $q->whereIn('contact_id', $ids)
                ->orWhereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id')))
                ->orderBy('created_at')->get()
                ->map(fn (OrderCheck $o) => ['order_number' => $o->order_number, 'waiting_for' => $o->waiting_for, 'status' => $o->status, 'created_at' => $o->created_at->toIso8601String()])->all(),
            // Cuándo comprobó quién es en el chat de la web y con qué correo o WhatsApp (0.90.0), nunca el código.
            'identity_checks' => CheckRecords::export($workspace->id, $ids),
            // «Enviar más tarde» (0.32.0, C7): los mensajes que el negocio le programó y aún no salen o no salieron.
            'scheduled_messages' => ScheduledInboxMessage::query()->whereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id'))
                ->whereIn('status', ['scheduled', 'sending', 'failed'])->orderBy('send_at')->get()
                ->map(fn (ScheduledInboxMessage $s) => ['type' => $s->type, 'status' => $s->status, 'send_at' => $s->send_at->toIso8601String(),
                    'text' => (string) (((array) $s->payload)['text'] ?? ''), 'file' => ((array) $s->payload)['upload']['name'] ?? null])->all(),
            // «Deshacer un envío» (0.88.0): lo que alguien del equipo le escribió y todavía no sale o no pudo salir. Lo que ya salió está en
            // los mensajes, y lo que se deshizo nunca fue para la persona.
            'held_sends' => HeldSend::query()->whereIn('conversation_id', DB::table('conversations')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->select('id'))
                ->whereIn('status', ['held', 'releasing', 'failed'])->orderBy('clicked_at')->get()
                ->map(fn (HeldSend $h) => ['status' => $h->status, 'created_at' => $h->clicked_at->toIso8601String(),
                    'items' => array_map(fn (array $i) => ['type' => $i['type'], 'text' => (string) ($i['text'] ?? ''), 'file' => $i['upload']['name'] ?? null], $h->items ?? [])])->all(),
            // Llamadas de WhatsApp (0.35.0): cuándo llamó, cómo terminó y cuánto duró. No se graban: no hay audio ni texto.
            'calls' => DB::table('calls')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('started_at')
                ->get(['direction', 'status', 'started_at', 'answered_at', 'ended_at', 'duration_seconds', 'end_reason'])->map(fn ($r) => (array) $r)->all(),
            // Permiso para llamar (0.36.0): si lo dio, de qué tipo, hasta cuándo, y cuándo se le pidió y qué respondió.
            'call_permissions' => DB::table('call_permissions')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['status', 'kind', 'source', 'granted_at', 'expires_at', 'ended_reason', 'updated_at'])->map(fn ($r) => (array) $r)->all(),
            'call_permission_requests' => DB::table('call_permission_requests')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('sent_at')
                ->get(['via', 'sent_at', 'response', 'responded_at'])->map(fn ($r) => (array) $r)->all(),
            // Pedidos desde el chat (0.48.0): qué se le preguntó de sus pedidos y qué respondió (sin la dirección: se borra al terminar).
            'order_actions' => DB::table('order_actions')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['kind', 'status', 'requested_by', 'total', 'discount', 'currency', 'created_at', 'answered_at', 'done_at'])
                ->map(fn ($r) => ['requested_by' => in_array($r->requested_by, ['ai', 'auto'], true) ? $r->requested_by : 'team'] + (array) $r)->all(),
            // Envíos (0.49.0): la guía y en qué va cada envío de sus pedidos.
            'shipments' => DB::table('order_shipments')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['order_number', 'carrier', 'tracking_number', 'status', 'source', 'shipped_at', 'delivered_at', 'created_at', 'updated_at'])
                ->map(fn ($r) => (array) $r)->all(),
            // Suscripciones de la tienda (0.93.0): cómo están y cuándo se renuevan.
            'subscriptions' => DB::table('store_subscriptions')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['external_id', 'status', 'next_payment_at', 'total', 'currency', 'billing_period'])->map(fn ($r) => (array) $r)->all(),
            // Ventas que se quedaron en los chats (0.50.0): los mensajes para recuperarlas, con la causa y lo que valían.
            'chat_recoveries' => DB::table('chat_recoveries')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('sent_at')
                ->get(['cause', 'value_ws', 'channel', 'sent_at'])->map(fn ($r) => (array) $r)->all(),
            // Cobros (0.51.0): los enlaces de pago o anticipo que se le mandaron y lo que pagó (sin la dirección del enlace).
            'payment_links' => DB::table('payment_links')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['provider', 'kind', 'concept', 'amount', 'currency', 'status', 'payment_method', 'paid_amount', 'refunded_amount', 'paid_at', 'expires_at', 'created_at'])
                ->map(fn ($r) => (array) $r)->all(),
            // Formularios de WhatsApp (0.52.0): cuáles se le mandaron y en qué quedaron. Lo que respondió está en sus mensajes.
            'chat_forms' => DB::table('chat_form_sends')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['kind', 'status', 'created_at', 'answered_at'])->map(fn ($r) => (array) $r)->all(),
            // Comentarios de Instagram y Facebook (0.53.0): lo que escribió en público y lo que se le contestó.
            'social_comments' => ContactComments::export($workspace->id, $ids),
            // Tableros (0.43.0): en qué tablero y columna está y desde cuándo.
            'boards' => self::boards($workspace->id, $ids),
            // Escucha y ve (0.16.0): lo que se entendió de sus notas de voz, fotos y PDF.
            'media_understood' => self::mediaUnderstood($ids),
            'loyalty' => [
                'points_balance' => (int) $contact->getAttribute('points_balance'),
                'wallet_balance' => (string) $contact->getAttribute('wallet_balance_ws'),
                'ledger' => DB::table('loyalty_ledger')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                    ->get(['kind', 'delta', 'currency', 'status', 'reason', 'expires_at', 'created_at'])->map(fn ($r) => (array) $r)->all(),
            ],
            'referrals' => [
                'code' => $contact->getAttribute('referral_code'),
                'referred_friends' => DB::table('referrals')->where('workspace_id', $workspace->id)->whereIn('referrer_contact_id', $ids)->count(),
                'referred_by_code' => DB::table('referrals')->where('workspace_id', $workspace->id)->whereIn('friend_contact_id', $ids)->value('code'),
            ],
            'reviews' => DB::table('reviews')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['external_product_id', 'rating', 'title', 'body', 'status', 'created_at'])->map(fn ($r) => (array) $r)->all(),
            'coupons' => DB::table('coupons_issued')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['code', 'source_type', 'kind', 'amount', 'status', 'expires_at', 'created_at'])->map(fn ($r) => (array) $r)->all(),
            'product_alerts' => DB::table('product_watches')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)
                ->get(['external_product_id', 'kind', 'channel', 'status', 'created_at'])->map(fn ($r) => (array) $r)->all(),
            // Avisos del navegador (0.57.0): en qué navegadores los aceptó y en qué quedaron. Nunca el endpoint ni las llaves.
            'push_subscriptions' => DB::table('shopper_push_subscriptions')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['browser', 'platform', 'source', 'status', 'created_at', 'last_sent_at', 'last_clicked_at', 'ended_at'])->map(fn ($r) => (array) $r)->all(),
            // Fase 5 (M18): leads con su historia (las notas internas del negocio no se exportan),
            // citas y cotizaciones con lo que la persona respondió.
            'leads' => self::leads($workspace, $ids),
            // Captación sin tienda: lo que dejó en las páginas de captura y los chats que abrió desde un QR.
            'landing_submissions' => LandingSubmission::query()->whereIn('contact_id', $ids)->orderBy('created_at')->get()
                ->map(fn (LandingSubmission $s) => ['page' => LandingPage::query()->whereKey($s->page_id)->value('slug'), 'answers' => $s->data, 'consents' => $s->consents,
                    'source' => array_intersect_key((array) $s->source, array_flip(['channel', 'utm_source', 'utm_medium', 'utm_campaign', 'page', 'via'])),
                    'created_at' => $s->created_at->toIso8601String()])->all(),
            // Lo que respondió en los formularios del sitio (0.75.0).
            'form_submissions' => FormSubmission::query()->whereIn('contact_id', $ids)->orderBy('created_at')->get()
                ->map(fn (FormSubmission $s) => ['form' => $s->form_name ?? $s->form_id, 'page' => $s->page_path, 'answers' => array_map(fn (array $a) => ['question' => $a['question'], 'answer' => $a['answer']], $s->data),
                    'created_at' => $s->created_at->toIso8601String()])->all(),
            'ad_leads' => LeadAdLead::query()->whereIn('contact_id', $ids)->orderBy('received_at')->get()
                ->map(fn (LeadAdLead $l) => ['platform' => $l->platform, 'form' => ((array) ($l->data ?? []))['form_name'] ?? $l->form_id,
                    'answers' => ((array) ($l->data ?? []))['answers'] ?? [], 'consents' => $l->consents, 'received_at' => $l->received_at->toIso8601String()])->all(),
            'whatsapp_links' => DB::table('whatsapp_link_hits')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['created_at', 'consent_asked_at', 'consent_granted_at'])->map(fn ($r) => (array) $r)->all(),
            'widget_whatsapp_claims' => DB::table('widget_wa_claims')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['created_at', 'status', 'page_url', 'claimed_at', 'consent_asked_at', 'consent_granted_at'])->map(fn ($r) => (array) $r)->all(),
            'appointments' => DB::table('appointments as a')->leftJoin('booking_services as s', 's.id', '=', 'a.service_id')
                ->where('a.workspace_id', $workspace->id)->whereIn('a.contact_id', $ids)->orderBy('a.starts_at')
                ->get(['s.name as service', 'a.starts_at', 'a.ends_at', 'a.status', 'a.channel', 'a.payment_status', 'a.price', 'a.total', 'a.balance_due', 'a.balance_paid', 'a.refunded_amount', 'a.refund_agreed', 'a.currency', 'a.created_at', 'a.answers'])
                ->map(fn ($r) => ['answers' => self::answers($r->answers)] + array_diff_key((array) $r, ['answers' => true]))->all(),
            // Horas que apartó mientras pagaba (0.79.0); las que se confirmaron ya van en sus citas.
            'held_times' => DB::table('booking_holds as h')->leftJoin('booking_services as s', 's.id', '=', 'h.service_id')
                ->where('h.workspace_id', $workspace->id)->whereIn('h.contact_id', $ids)->where('h.status', '!=', 'booked')->orderBy('h.created_at')
                ->get(['s.name as service', 'h.starts_at', 'h.status', 'h.channel', 'h.price', 'h.total', 'h.currency', 'h.pay_until', 'h.created_at', 'h.answers'])
                ->map(fn ($r) => ['answers' => self::answers($r->answers)] + array_diff_key((array) $r, ['answers' => true]))->all(),
            // Sus paquetes de sesiones (0.83.0), con cada cambio.
            'packages' => $this->packages($ids),
            // Lo que respondió cuando el equipo le pidió datos por el chat (0.79.0).
            'chat_questions' => ChatTask::query()->whereIn('contact_id', $ids)->where('kind', 'questions')->orderBy('created_at')->get()
                ->map(fn (ChatTask $t) => ['name' => ((array) $t->data)['name'] ?? null, 'status' => $t->status, 'answers' => self::taskAnswers((array) $t->data), 'created_at' => $t->created_at?->toIso8601String()])->all(),
            'personal_booking_links' => DB::table('booking_access_links')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
                ->get(['created_via', 'uses', 'last_used_at', 'expires_at', 'revoked_at', 'created_at'])->map(fn ($r) => (array) $r)->all(),
            'quotes' => DB::table('quotes as q')->leftJoin('quote_calculators as c', 'c.id', '=', 'q.calculator_id')
                ->where('q.workspace_id', $workspace->id)->where(function ($w) use ($ids, $anonymous): void {
                    $w->whereIn('q.contact_id', $ids);
                    if ($anonymous !== []) {
                        $w->orWhereIn('q.anonymous_id', $anonymous);
                    }
                })->orderBy('q.created_at')
                ->get(['c.name as calculator', 'q.answers', 'q.estimate_min', 'q.estimate_max', 'q.currency', 'q.created_at'])
                ->map(fn ($r) => ['answers' => json_decode((string) $r->answers, true)] + array_diff_key((array) $r, ['answers' => true]))->all(),
            // De qué hojas de cálculo del negocio hay una copia con sus datos (0.90.0): qué se guarda y desde cuándo.
            'spreadsheets' => DB::table('sheet_rows as r')->join('sheet_links as l', 'l.id', '=', 'r.link_id')->where('r.workspace_id', $workspace->id)->whereIn('r.contact_id', $ids)
                ->where('r.state', 'written')->whereNull('r.erase')->groupBy('l.id', 'l.subject')->orderBy('l.id')->get(['l.subject', DB::raw('COUNT(*) as n'), DB::raw('MIN(r.written_at) as since')])
                ->map(fn ($r) => ['what' => (string) __('sheets.subjects.'.$r->subject), 'rows' => (int) $r->n, 'since' => $r->since])->all(),
            // Lo que pidió o reclamó, con lo que se le contestó (0.91.0).
            'support_cases' => CasePrivacy::export($ids),
            // Las que el negocio le mandó con renglones y precio (0.92.0), con lo que contestó.
            'sales_quotes' => QuotePrivacy::export($ids),
            'events' => array_map(function (array $e): array {
                $e['properties'] = json_decode((string) $e['properties'], true);

                return $e;
            }, $events),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function leads(Workspace $workspace, array $ids): array
    {
        $leads = DB::table('leads')->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')
            ->get(['id', 'stage', 'service', 'value_ws', 'origin', 'source', 'score', 'temperature', 'brief', 'qualification', 'created_at', 'first_response_at', 'won_at', 'lost_at', 'lost_reason', 'lost_reason_key', 'status_line', 'proposals', 'imported_at']);
        $reasons = LostReasons::for($workspace->id);
        // Los archivos que se guardaron en cada venta (0.92.0): qué hay y desde cuándo. El archivo se pide al negocio, como los del chat.
        $files = LeadFile::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->orderBy('created_at')->get()->groupBy('lead_id');
        $activities = DB::table('lead_activities')->where('workspace_id', $workspace->id)->whereIn('lead_id', $leads->pluck('id')->all())->orderBy('created_at')
            ->get(['lead_id', 'kind', 'data', 'created_at'])->groupBy('lead_id');

        return array_values($leads->map(function ($l) use ($activities, $reasons, $files): array {
            $source = (array) (json_decode((string) $l->source, true) ?: []);

            return [
                'stage' => $l->stage, 'service' => $l->service, 'value' => $l->value_ws, 'origin' => $l->origin,
                'source' => array_intersect_key($source, array_flip(['channel', 'utm_source', 'utm_medium', 'utm_campaign', 'page', 'form_name', 'referrer_host'])),
                // Si vino en un archivo de otro programa (0.92.0): de cuál y cuándo llegó.
                'brought' => $l->imported_at === null ? null : ['from' => $source['from'] ?? null, 'at' => $l->imported_at],
                'score' => (int) $l->score, 'temperature' => $l->temperature,
                // La ficha que se llenó con lo que la persona escribió en el chat (solo los valores).
                'brief' => self::brief($l->brief),
                // Sus respuestas a las preguntas de calificación del chat (pregunta → respuesta).
                'qualification' => self::qualification($l->qualification),
                'created_at' => $l->created_at, 'first_response_at' => $l->imported_at === null ? $l->first_response_at : null, 'won_at' => $l->won_at, 'lost_at' => $l->lost_at, 'lost_reason' => $reasons->text($l->lost_reason_key, $l->lost_reason),
                // Lo que la IA leyó de lo que escribió: en qué quedó y lo que propuso, con su frase (0.92.0).
                'read_from_chat' => LeadProposals::export(self::decrypted($l->status_line), self::decrypted($l->proposals), $reasons),
                'files' => ($files->get($l->id) ?? collect())->map(fn (LeadFile $f) => ['name' => $f->name, 'mime' => $f->mime, 'size' => $f->size, 'saved_at' => $f->created_at?->toIso8601String()])->values()->all(),
                'history' => ($activities->get($l->id) ?? collect())->map(fn ($a) => [
                    'kind' => $a->kind, 'at' => $a->created_at, 'detail' => match ($a->kind) {
                        'note' => '(nota interna del negocio)',
                        // «¿Cómo te fue?» con esa persona (0.92.0): contestó, no contestó…; lo que anotó el equipo es suyo.
                        'outcome' => ((array) json_decode((string) $a->data, true))['outcome'] ?? null,
                        default => null,
                    },
                ])->values()->all(),
            ];
        })->all());
    }

    /** @return array<string, string> */
    private static function qualification(mixed $raw): array
    {
        $state = self::decrypted($raw);
        $out = [];
        foreach ((array) (Qualification::present($state)['answers'] ?? []) as $a) {
            if (is_array($a) && is_string($a['value'] ?? null)) {
                $out[(string) $a['question']] = $a['value'];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function decrypted(mixed $raw): ?array
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode(Crypt::decryptString($raw), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Las respuestas a las preguntas del servicio al agendar (0.59.0): «pregunta ⇒ respuesta».
     *
     * @return array<string, string>
     */
    private static function answers(mixed $raw): array
    {
        $out = [];
        foreach (self::decrypted($raw) ?? [] as $row) {
            if (is_array($row) && is_string($row['label'] ?? null) && is_string($row['value'] ?? null)) {
                $out[$row['label']] = $row['value'];
            }
        }

        return $out;
    }

    /**
     * Los paquetes de sesiones que compró (0.83.0): lo que pagó, cuántas usó, cuántas le quedan y cada cambio con su fecha.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function packages(array $ids): array
    {
        $rows = PackagePurchase::query()->whereIn('contact_id', $ids)->where('status', '!=', 'pending')->orderBy('created_at')->orderBy('id')->get();
        $figures = PackageFigures::for($rows);
        $movements = PackageMovement::query()->whereIn('purchase_id', $rows->pluck('id')->all())->orderBy('created_at')->orderBy('id')->get()->groupBy('purchase_id');

        return array_values($rows->map(fn (PackagePurchase $p): array => ['name' => $p->name, 'status' => $p->status, 'price' => (string) $p->price, 'currency' => $p->currency,
            'paid_at' => $p->paid_at?->toIso8601String(), 'expires_at' => $p->expires_at?->toIso8601String(), 'note' => $p->note] + $figures[$p->id] + [
                'movements' => ($movements->get($p->id) ?? collect())->map(fn (PackageMovement $m): array => ['kind' => $m->kind, 'amount' => $m->amount, 'reason' => $m->reason, 'at' => $m->created_at?->toIso8601String()])->values()->all(),
            ])->all());
    }

    /**
     * @param  array<mixed>  $data  `chat_tasks.data`: las preguntas y lo que respondió a cada una
     * @return array<string, string>
     */
    private static function taskAnswers(array $data): array
    {
        $answers = (array) ($data['answers'] ?? []);
        $out = [];
        foreach ((array) ($data['questions'] ?? []) as $q) {
            $value = is_array($q) && is_string($q['id'] ?? null) ? ($answers[$q['id']] ?? null) : null;
            if (is_string($value) && $value !== '') {
                $out[(string) ($q['label'] ?? $q['text'] ?? $q['id'])] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function brief(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode(Crypt::decryptString($raw), true);
        } catch (\Throwable) {
            return [];
        }

        return LeadBrief::facts(is_array($decoded) ? $decoded : null);
    }

    /**
     * En qué tablero y columna está (0.43.0), con los nombres de hoy y desde cuándo.
     *
     * @param  list<string>  $ids
     * @return list<array{board: string, column: string, since: string|null}>
     */
    private static function boards(string $workspaceId, array $ids): array
    {
        $cards = DB::table('contact_board_cards')->where('workspace_id', $workspaceId)->whereIn('contact_id', $ids)->orderBy('created_at')
            ->get(['board_id', 'column_key', 'created_at', 'moved_at']);
        if ($cards->isEmpty()) {
            return [];
        }
        $boards = DB::table('contact_boards')->where('workspace_id', $workspaceId)->whereIn('id', $cards->pluck('board_id')->unique()->values()->all())
            ->get(['id', 'name', 'columns'])->keyBy('id');
        $out = [];
        foreach ($cards as $card) {
            $board = $boards->get($card->board_id);
            if ($board === null) {
                continue;
            }
            $label = (string) $card->column_key;
            foreach ((array) json_decode((string) $board->columns, true) as $column) {
                if (is_array($column) && ($column['key'] ?? null) === $card->column_key) {
                    $label = (string) ($column['label'] ?? $label);
                }
            }
            $out[] = ['board' => (string) $board->name, 'column' => $label, 'since' => $card->moved_at !== null ? (string) $card->moved_at : (string) $card->created_at];
        }

        return $out;
    }

    /**
     * La transcripción de sus notas de voz y lo que la IA vio en sus fotos y PDF (0.16.0), con la fecha del mensaje.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function mediaUnderstood(array $ids): array
    {
        $rows = [];
        Message::query()->whereIn('contact_id', $ids)->where('direction', 'in')
            ->whereIn('id', MessageAttachment::query()->select('message_id'))
            ->orderBy('id')->chunk(500, function ($messages) use (&$rows): void {
                foreach ($messages as $message) {
                    $payload = (array) $message->payload;
                    $vision = is_array($payload['vision'] ?? null) && ($payload['vision']['status'] ?? null) === 'done' ? $payload['vision'] : null;
                    $heard = SharedContent::heard($payload);
                    if ($heard === null && $vision === null) {
                        continue;
                    }
                    $rows[] = array_filter([
                        'created_at' => $message->created_at?->toIso8601String(),
                        'transcript' => $heard,
                        'seen' => $vision !== null ? array_intersect_key($vision, array_flip(['kind', 'description', 'receipt'])) : null,
                    ], fn ($v) => $v !== null);
                }
            });

        return $rows;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function messages(array $ids): array
    {
        $rows = [];
        foreach (Message::query()->whereIn('contact_id', $ids)->orderBy('created_at')->orderBy('id')
            ->select(['id', 'channel', 'direction', 'kind', 'status', 'payload', 'sent_at', 'delivered_at', 'opened_at', 'clicked_at', 'created_at'])->lazy(500) as $m) {
            $rows[] = ['channel' => $m->channel->value, 'direction' => $m->direction, 'kind' => $m->getRawOriginal('kind'), 'status' => $m->getRawOriginal('status'),
                'text' => self::messageText((array) $m->payload)]
                + array_map(fn ($at) => $at instanceof \DateTimeInterface ? $at->format('Y-m-d H:i:s') : $at, $m->only(['sent_at', 'delivered_at', 'opened_at', 'clicked_at', 'created_at']));
        }

        return $rows;
    }

    /**
     * Lo que decía el mensaje: el texto; si no, lo que compartió, el asunto del correo o la plantilla con sus datos.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function messageText(array $payload): string
    {
        $text = SharedContent::describe($payload);
        $subject = is_string($payload['subject'] ?? null) ? trim($payload['subject']) : '';
        if ($text === '' && is_array($payload['wa'] ?? null)) {
            $values = [];
            array_walk_recursive($payload['wa'], function ($value, $key) use (&$values): void {
                if ($key === 'text' && is_scalar($value) && trim((string) $value) !== '') {
                    $values[] = trim((string) $value);
                }
            });
            $text = '['.__('Plantilla').': '.str_replace('_', ' ', (string) ($payload['wa']['name'] ?? '')).']'.($values !== [] ? ' '.implode(' · ', $values) : '');
        }
        if ($text === '' && $subject === '' && is_string($payload['type'] ?? null) && $payload['type'] !== 'text') {
            $text = '['.match ($payload['type']) {
                'image' => __('Foto'), 'audio', 'voice' => __('Audio'), 'video' => __('Video'), 'document' => __('Documento'), 'sticker' => __('Sticker'), default => __('Archivo'),
            }.']';
        }

        return trim($subject.($subject !== '' && $text !== '' ? "\n" : '').$text);
    }

    /**
     * El contacto y los que se fusionaron en él, también los que ya traían a otros unidos (0.75.0: antes solo los directos,
     * y lo de una persona unida dos veces quedaba fuera de su copia y de su borrado).
     *
     * @return list<string>
     */
    public static function contactIds(Contact $contact): array
    {
        $ids = [$contact->id];
        for ($last = $ids, $hops = 0; $last !== [] && $hops < 10; $hops++) {
            $last = array_diff(Contact::query()->whereIn('merged_into_id', $last)->pluck('id')->map(fn ($v) => (string) $v)->all(), $ids);
            $ids = [...$ids, ...array_values($last)];
        }

        return $ids;
    }

    /**
     * Arreglo de texto para un parámetro {x:Array(String)} de ClickHouse.
     *
     * @param  array<array-key, string>  $values
     */
    public static function chArray(array $values): string
    {
        return '['.implode(',', array_map(fn ($v) => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $v)."'", $values)).']';
    }
}
