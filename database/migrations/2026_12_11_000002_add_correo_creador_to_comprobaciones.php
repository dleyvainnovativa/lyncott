<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firebase/account email of the person who captured the comprobación ("Creado
 * por" — Smartker 81 comprobación / 80 anticipo). Distinct from the employee's
 * own email, which is stored in `correo_usuario_carga` (legacy name) and maps
 * to "Propietario".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            $table->string('correo_creador')->nullable()->after('correo_usuario_carga');
        });
    }

    public function down(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            $table->dropColumn('correo_creador');
        });
    }
};
