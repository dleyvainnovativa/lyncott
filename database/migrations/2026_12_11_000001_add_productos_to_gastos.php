<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-gasto product classification (SAT ClaveProdServ) extracted from the CFDI
 * conceptos + enriched with the catalog description. Flattened + deduped across
 * a card's gastos to build Smartker field 89 ("Productos").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos', function (Blueprint $table) {
            $table->json('productos')->nullable()->after('pdf_path');
        });
    }

    public function down(): void
    {
        Schema::table('gastos', function (Blueprint $table) {
            $table->dropColumn('productos');
        });
    }
};
