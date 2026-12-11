<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * «Lo que dicen los clientes» en la ficha (0.34.0, revisión de módulos W10, modulos.md M15): el resumen con IA de las
 * reseñas publicadas de cada producto, uno por sitio y producto. Lo escribe `igr:reviews:summaries` cada semana (solo
 * si cambiaron las reseñas) y lo lee `GET /p/{clave}/reviews` sin llamar a la IA. Sin datos personales: el texto sale
 * de reseñas ya públicas, sin nombres. `fingerprint` = cuántas reseñas y cuándo cambió la última.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_review_summaries', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->string('external_product_id', 64);
            $table->text('summary');
            $table->json('positives')->nullable();
            $table->json('negatives')->nullable();
            $table->unsignedInteger('reviews_count');
            $table->decimal('average', 2, 1)->nullable();
            $table->char('fingerprint', 32);
            $table->timestamp('generated_at');
            $table->timestamps();
            $table->unique(['site_id', 'external_product_id']);
            $table->index(['workspace_id', 'generated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_review_summaries');
    }
};
