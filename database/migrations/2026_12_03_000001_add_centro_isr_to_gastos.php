<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gastos', function (Blueprint $table) {
            // Per-invoice centro de costos (defaults to the trip's centro in the UI).
            $table->string('centro_costos')->nullable()->after('categoria');
            // ISR retenido parsed from the CFDI (IVA already stored in `iva`).
            $table->decimal('isr_retenido', 12, 2)->default(0)->after('iva');
        });
    }

    public function down(): void
    {
        Schema::table('gastos', function (Blueprint $table) {
            $table->dropColumn(['centro_costos', 'isr_retenido']);
        });
    }
};
