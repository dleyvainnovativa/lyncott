<?php

namespace App\Console\Commands;

use App\Models\Comprobacion;
use App\Services\SmartkerDispatcher;
use Illuminate\Console\Command;

/**
 * Re-envía a Smartker comprobaciones ya guardadas, reconstruyendo el payload
 * desde lo persistido (BD + archivos en disco). Re-envío MANUAL:
 *
 *   php artisan smartker:reenviar --failed         # todas en error_envio
 *   php artisan smartker:reenviar --id=12 --id=15  # por id
 */
class ReenviarSmartker extends Command
{
    protected $signature = 'smartker:reenviar {--id=* : IDs de comprobación} {--failed : todas las que quedaron en error_envio}';

    protected $description = 'Re-envía a Smartker comprobaciones guardadas (reconstruye el payload desde disco).';

    public function handle(): int
    {
        $q = Comprobacion::query()->where('flujo', 'comprobacion');

        if ($this->option('failed')) {
            $q->where('estatus', 'error_envio');
        } elseif ($ids = $this->option('id')) {
            $q->whereIn('id', $ids);
        } else {
            $this->error('Especifica --id=... o --failed.');
            return self::INVALID;
        }

        $comps = $q->get();
        if ($comps->isEmpty()) {
            $this->info('Nada que re-enviar.');
            return self::SUCCESS;
        }

        foreach ($comps as $c) {
            try {
                $r = SmartkerDispatcher::resend($c);
                $estado = $r['sent'] ? 'ENVIADA' : ($r['live'] ? 'ERROR' : 'STUB (SMARTKER_LIVE=false)');
                $this->line(sprintf('[%d] %s -> %s (HTTP %s)', $c->id, $c->folio(), $estado, $r['httpStatus'] ?? '-'));
            } catch (\Throwable $e) {
                $this->error(sprintf('[%d] %s -> %s', $c->id, $c->folio(), $e->getMessage()));
            }
        }

        return self::SUCCESS;
    }
}
