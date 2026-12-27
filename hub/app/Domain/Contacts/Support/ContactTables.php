<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

/**
 * Qué pasa con cada tabla que guarda a una persona cuando dos perfiles se unen (0.75.0, `MoveContactData`). **El único
 * lugar que lo decide**: una tabla nueva con `contact_id` tiene que entrar en alguna de estas listas; si no,
 * `ContactTablesTest` falla. Antes la lista vivía dentro de `MergeContacts` y las tablas nuevas se quedaban atrás: el
 * chat del perfil absorbido quedaba sin teléfono y sus leads y citas dejaban de verse.
 *
 * Las que tienen además `conversation_id` van en `CHATS`: si los dos perfiles tenían chat en el mismo número, lo que
 * colgaba del que desaparece pasa al que queda.
 */
final class ContactTables
{
    /** Pasan tal cual al perfil que queda. */
    public const MOVE = [
        'contact_identities', 'orders', 'contact_notes', 'survey_responses', 'survey_requests',
        // Conversaciones y lo que salió de ellas. (`ai_conversation_scores` va antes de mover los chats: se busca por ellos.)
        'ai_conversation_scores', 'messages', 'calls', 'call_permission_requests', 'ad_chat_arrivals', 'chat_form_sends', 'chat_recoveries',
        'social_comments', 'ai_agent_action_runs', 'order_actions', 'order_shipments', 'chat_tasks',
        // Lo que la IA le preguntó al equipo (0.87.0): la respuesta le llega por el chat que queda.
        'ai_team_questions',
        // Los pedidos de los que la IA quedó de avisarle (0.87.0).
        'ai_order_checks',
        // Lo que el agente anotó en las hojas del negocio (0.90.0): por su código se encuentra allá si pide borrar sus datos.
        'ai_agent_sheet_rows',
        // Los códigos con los que comprobó quién es en el chat de la web (0.90.0).
        'web_chat_checks',
        // Servicios: leads, tareas, citas, cotizaciones y lo que respondió en formularios y páginas.
        'leads', 'lead_tasks', 'lead_ad_leads', 'appointments', 'quotes', 'sales_quotes', 'landing_submissions', 'form_submissions',
        // Sus casos (0.91.0): la historia y los archivos van con el caso.
        'support_cases',
        // Los archivos que se guardaron en sus leads (0.92.0).
        'lead_files',
        // Qué fila de un embudo traído de otro programa era suya (0.92.0): sigue sirviendo para deshacerlo y para no contarla como persona nueva.
        'lead_import_rows',
        // La agenda con reglas y pago (0.79.0): las horas apartadas y los enlaces personales.
        'booking_holds', 'booking_access_links', 'package_purchases',
        // Los correos que mandó (0.96.0): los de sus chats van con ellos y los que quedaron en «Otros correos», también.
        'inbound_emails',
        // Los pagos que avisó el banco y son suyos (0.96.0).
        'bank_payments',
        // Ventas y fidelización. Las filas del libro de puntos pasan enteras: así no se pierden ni lo pendiente ni el vencimiento.
        'carts', 'store_subscriptions', 'coupons_issued', 'payment_links', 'loyalty_ledger', 'affiliates', 'product_watches', 'reviews', 'review_requests',
        // Captación y automatizaciones.
        'flow_runs', 'whatsapp_link_hits', 'widget_wa_claims', 'shopper_push_subscriptions', 'data_requests',
        // Los avisos enviados a otros sistemas (0.80.0): si la persona pide borrar sus datos, se borran también los del perfil absorbido.
        'webhook_deliveries',
        // Sus filas en las hojas de Google del negocio (0.90.0); la de «Clientes nuevos» del absorbido la vacía `ExportQueue::merged`.
        'sheet_rows',
    ];

    /**
     * Una sola fila por persona y «algo»: pasa solo si el que queda no tenía la suya. `drop` dice si la que sobra se borra
     * (queda en la constancia de la unión, por si se deshace) o se deja en el perfil absorbido porque cuenta en un informe.
     */
    public const MOVE_UNLESS = [
        'call_permissions' => ['by' => ['channel_account_id'], 'drop' => true],
        'contact_board_cards' => ['by' => ['board_id'], 'drop' => true],
        'flow_threshold_skips' => ['by' => ['flow_id'], 'drop' => true],
        'referral_fingerprints' => ['by' => ['kind', 'hash'], 'drop' => true],
        'campaign_recipients' => ['by' => ['campaign_id'], 'drop' => false],
        'widget_captures' => ['by' => ['widget_id'], 'drop' => false],
    ];

    /** Tienen su propia regla, en `MoveContactData` o en `MergeContacts`. */
    public const OWN = [
        'conversations' => 'Con dos chats en el mismo número queda uno, con los mensajes de los dos.',
        'referrals' => 'Tiene dos personas: quien refiere y su amigo.',
        'segment_memberships' => 'Pasan los grupos hechos a mano; los demás se vuelven a calcular.',
        'contact_consents' => 'Una baja de cualquiera de los dos gana.',
        'contact_preferences' => 'Los temas que aceptan los dos y la frecuencia más baja.',
        'ai_contact_memories' => 'Se unen los datos (`AgentMemory::merge`).',
    ];

    /** Se quedan en el perfil absorbido, a propósito. */
    public const KEEP = [
        'consent_events' => 'Constancia legal de lo que hizo cada perfil: no se reescribe. Se lee con los perfiles absorbidos.',
        'audience_members' => 'Son los datos ya subidos a la plataforma de anuncios: la próxima sincronización los saca.',
        'tracked_links' => 'Quien abre el enlace llega al perfil que quedó siguiendo la unión.',
        'contact_not_duplicates' => 'Se leen con los de los perfiles absorbidos (`PossibleDuplicates`).',
    ];

    /** Lo que cuelga de una conversación: tabla => columna. */
    public const CHATS = [
        'messages' => 'conversation_id', 'conversation_events' => 'conversation_id', 'conversation_notes' => 'conversation_id',
        'inbox_reminders' => 'conversation_id', 'inbox_scheduled_messages' => 'conversation_id', 'calls' => 'conversation_id',
        'call_permission_requests' => 'conversation_id', 'ad_chat_arrivals' => 'conversation_id', 'chat_form_sends' => 'conversation_id',
        'chat_recoveries' => 'conversation_id', 'social_comments' => 'conversation_id', 'order_actions' => 'conversation_id',
        'payment_links' => 'conversation_id', 'product_questions' => 'conversation_id', 'ai_agent_turns' => 'conversation_id',
        'ai_agent_action_runs' => 'conversation_id', 'ai_agent_lessons' => 'conversation_id', 'ai_agent_trainings' => 'conversation_id',
        'ai_contact_memories' => 'conversation_id', 'ai_conversation_scores' => 'conversation_id',
        'ai_agent_test_cases' => 'source_conversation_id',
        'booking_holds' => 'conversation_id', 'chat_tasks' => 'conversation_id', 'ai_team_questions' => 'conversation_id',
        'ai_order_checks' => 'conversation_id', 'conversation_mentions' => 'conversation_id', 'inbox_held_sends' => 'conversation_id', 'ai_agent_sheet_rows' => 'conversation_id', 'web_chat_checks' => 'conversation_id',
        'support_cases' => 'conversation_id', 'sales_quotes' => 'conversation_id', 'lead_files' => 'conversation_id', 'inbound_emails' => 'conversation_id', 'bank_payments' => 'conversation_id',
        // Por qué problema escribió (0.93.0): el chat que queda sigue en su lista.
        'chat_incident_chats' => 'conversation_id',
    ];

    /**
     * Columnas que apuntan a un chat y no se mueven (0.79.0): tabla => columna => por qué.
     */
    public const CHAT_MARKS = [
        'chat_tasks' => ['active_conversation_id' => 'La marca de la acción viva: la del chat que desaparece termina antes de unir (`merged`) y queda vacía.'],
    ];

    /** @return list<string> todas las tablas con una decisión tomada */
    public static function known(): array
    {
        return [...self::MOVE, ...array_keys(self::MOVE_UNLESS), ...array_keys(self::OWN), ...array_keys(self::KEEP)];
    }
}
