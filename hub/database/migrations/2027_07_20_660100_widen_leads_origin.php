<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leads de los formularios de LinkedIn (0.66.0, modulos.md M18): el origen `linkedin_lead_form` tiene 18 letras y
 * `leads.origin` admitía 16. Se ensancha a 24 (los demás orígenes no cambian).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('origin', 24)->default('form')->change();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('origin', 16)->default('form')->change();
        });
    }
};
