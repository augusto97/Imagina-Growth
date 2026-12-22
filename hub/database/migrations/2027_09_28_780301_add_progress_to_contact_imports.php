<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Importación por tramos (0.78.0): hasta qué línea va y cuántas partes tiene el archivo de filas para corregir. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_imports', function (Blueprint $table) {
            $table->unsignedInteger('cursor')->default(0)->after('totals');
            $table->unsignedInteger('issue_parts')->default(0)->after('errors');
        });
    }

    public function down(): void
    {
        Schema::table('contact_imports', function (Blueprint $table) {
            $table->dropColumn(['cursor', 'issue_parts']);
        });
    }
};
