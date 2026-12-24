<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): una petición, una queja o un reclamo que hay que averiguar, con número,
 * responsable y fecha límite. El chat donde empezó se puede cerrar y el caso sigue.
 *
 * - `number`: seguido por negocio desde 1001. Nunca se repite ni se borra.
 * - `kind`: request, complaint, claim, return, warranty o suggestion. `status`: received, reviewing, waiting, resolved o cancelled.
 * - `waiting_on` (customer u other) y `check_on`, el día en que hay que volver a mirarlo, solo mientras espera.
 * - `created_via`: chat, form, agent, team o api. `known`: sabemos que es esa persona. En un formulario cualquiera escribe el teléfono de
 *   otro: mientras no se sepa, solo se le escribe al correo.
 * - `received_at`: cuándo lo dijo; de ahí se cuenta el plazo. `due_at`, el final del último día en la hora del negocio. `first_due_at`, el
 *   que tenía antes de darle más tiempo. `warned`, el último aviso del plazo que ya salió.
 * - `subject`, `what`, `answer` y `cancel_reason` van cifrados. La respuesta es la que lee el cliente.
 * - `steps`: los pasos de una devolución o una garantía, con cuándo se hizo cada uno.
 * - `news_at`: el cliente agregó algo y nadie del equipo lo ha visto.
 * - `client_id`: lo manda quien lo abre; repetirlo es el mismo caso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_cases', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->unsignedInteger('number');
            $table->string('kind', 12);
            $table->string('status', 12)->default('received');
            $table->string('waiting_on', 10)->nullable();
            $table->date('check_on')->nullable();
            $table->text('subject')->nullable();
            $table->mediumText('what')->nullable();
            $table->char('contact_id', 26)->nullable();
            $table->boolean('known')->default(false);
            $table->char('conversation_id', 26)->nullable();
            $table->char('order_id', 26)->nullable();
            $table->char('appointment_id', 26)->nullable();
            $table->string('reference', 60)->nullable();
            $table->char('parent_id', 26)->nullable();
            $table->string('created_via', 10);
            $table->char('created_by', 26)->nullable();
            $table->char('owner_id', 26)->nullable();
            $table->char('team_id', 26)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedSmallInteger('days');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('first_due_at')->nullable();
            $table->string('warned', 10)->nullable();
            $table->json('steps')->nullable();
            $table->mediumText('answer')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->char('resolved_by', 26)->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->unsignedSmallInteger('reopened')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamp('news_at')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'number'], 'support_cases_number');
            $table->unique(['workspace_id', 'client_id'], 'support_cases_client');
            $table->index(['workspace_id', 'status', 'due_at'], 'support_cases_list');
            $table->index(['workspace_id', 'contact_id', 'status'], 'support_cases_contact');
            $table->index(['workspace_id', 'conversation_id'], 'support_cases_chat');
            $table->index(['workspace_id', 'received_at'], 'support_cases_received');
            $table->index(['status', 'due_at'], 'support_cases_due');
            $table->index(['status', 'check_on'], 'support_cases_check');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_cases');
    }
};
