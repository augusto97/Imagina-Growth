<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conectar los productos de Imagina sin copiar el token (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): el
 * código de autorización que la persona aprueba en el hub y el producto canjea por su token. Se guarda el hash del
 * código (nunca el código), de un solo uso (se borra al canjearlo) y con vida corta; lo demás (la URL de vuelta, el
 * desafío de PKCE y la URL del webhook) va cifrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecosystem_auth_codes', function (Blueprint $table) {
            $table->char('id', 64)->primary();              // sha256 del código
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->string('preset', 24);
            $table->text('payload');                         // cifrado: redirect_uri, code_challenge, webhook_url
            $table->timestamp('expires_at');
            $table->index('expires_at');
            $table->index('workspace_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecosystem_auth_codes');
    }
};
