<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            // Correo del usuario de carga (quien captura), capturado en Datos de Viaje.
            $table->string('correo_usuario_carga')->nullable()->after('nombre_empleado');
        });
    }

    public function down(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            $table->dropColumn('correo_usuario_carga');
        });
    }
};
