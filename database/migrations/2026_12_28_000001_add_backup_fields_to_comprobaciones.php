<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campos de respaldo para poder RE-ENVIAR a Smartker después (sin depender de
 * Smartker ni del navegador): el flujo, el id de autorizador ya resuelto y la
 * ruta en disco del PDF principal. Los XML/PDF de cada gasto ya viven en
 * gastos.xml_path / pdf_path, y la forma del payload en smartker_payloads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            $table->string('flujo')->default('comprobacion')->after('estatus');
            $table->string('autorizador_smartker')->nullable()->after('flujo');
            $table->string('principal_path')->nullable()->after('autorizador_smartker');
        });
    }

    public function down(): void
    {
        Schema::table('comprobaciones', function (Blueprint $table) {
            $table->dropColumn(['flujo', 'autorizador_smartker', 'principal_path']);
        });
    }
};
