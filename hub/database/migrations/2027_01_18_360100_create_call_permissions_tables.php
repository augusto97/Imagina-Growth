<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Devolver la llamada (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2 y §4): el negocio solo llama por WhatsApp a quien
 * le dio permiso (reglas de Meta: permiso temporal de 7 días o permanente; 1 pedido cada 24 h y 2 cada 7 días; 4
 * llamadas seguidas sin contestar lo quitan; hasta 100 conectadas cada 24 h por número).
 *
 * - `call_permissions`: el permiso vigente de una persona con un número (uno por par), **sin datos personales**: solo el
 *   contacto, el tipo (`temporary` | `permanent`), el origen (`callback`: llamó y su llamada lo dio; `request`: aceptó
 *   «¿Te podemos llamar?»; `profile`: lo dio desde el perfil del negocio en WhatsApp), cuándo vence y las llamadas
 *   seguidas sin contestar.
 * - `call_permission_requests`: cada «¿Te podemos llamar?» que salió (mensaje interactivo dentro de la ventana o
 *   plantilla fuera de ella) y la respuesta, para los topes de Meta y la historia del chat.
 * - `calls`: quién hizo la llamada (`placed_by`) y para qué (`purpose`: `service` si devuelve la de quien acaba de
 *   llamar, `sales` si no: comercial, con el horario legal y la frecuencia de `SendPolicy`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_permissions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26);
            $table->char('contact_id', 26);
            $table->string('status', 10);                       // granted | denied | none
            $table->string('kind', 10)->nullable();             // temporary | permanent
            $table->string('source', 10)->nullable();           // callback | request | profile
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at')->nullable();        // null en el permanente
            $table->unsignedTinyInteger('unanswered_streak')->default(0); // llamadas del negocio seguidas sin contestar
            $table->string('ended_reason', 12)->nullable();     // customer | unanswered | meta (por qué ya no hay permiso)
            $table->timestamps();
            $table->unique(['channel_account_id', 'contact_id'], 'cpm_account_contact');
            $table->index(['workspace_id', 'contact_id'], 'cpm_ws_contact');
        });

        Schema::create('call_permission_requests', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26);
            $table->char('contact_id', 26);
            $table->char('conversation_id', 26)->nullable();
            $table->char('requested_by', 26)->nullable();       // usuario (la IA nunca pide el permiso)
            $table->string('via', 12);                          // interactive | template
            $table->string('message_id', 40)->nullable(); // el ID público del mensaje (msg_…)
            $table->timestamp('sent_at');
            $table->string('response', 10)->nullable();         // accepted | rejected
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->index(['channel_account_id', 'contact_id', 'sent_at'], 'cpr_account_contact_sent');
            $table->index(['workspace_id', 'sent_at'], 'cpr_ws_sent');
            $table->index(['contact_id'], 'cpr_contact');
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->char('placed_by', 26)->nullable()->after('rejected_by');   // quien llamó (solo las salientes)
            $table->string('purpose', 8)->nullable()->after('placed_by');      // service | sales (solo las salientes)
            $table->string('country', 2)->nullable()->after('purpose');        // país del número llamado (precio por minuto)
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn(['placed_by', 'purpose', 'country']);
        });
        Schema::dropIfExists('call_permission_requests');
        Schema::dropIfExists('call_permissions');
    }
};
