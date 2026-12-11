<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 0.29.0 (A5, M22): la revisión de la agencia antes de enviar el reporte mensual de un cliente. Una fila por cliente y
 * mes, aunque el reporte todavía no exista: la nota de la agencia que va en el PDF (cifrada, editable hasta enviarse) y
 * el estado del envío en lote de «Enviar a todos».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_report_reviews', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->date('period');                          // primer día del mes
            $table->text('note')->nullable();                // cifrada
            $table->char('note_by', 26)->nullable();         // usuario de la agencia
            $table->timestamp('note_at')->nullable();
            $table->string('send_status', 12)->nullable();   // queued | failed (enviado: monthly_reports.sent_at)
            $table->timestamp('send_queued_at')->nullable();
            $table->char('send_queued_by', 26)->nullable();
            $table->string('send_error', 40)->nullable();    // motivo corto, sin datos personales
            $table->timestamps();
            $table->unique(['workspace_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_report_reviews');
    }
};
