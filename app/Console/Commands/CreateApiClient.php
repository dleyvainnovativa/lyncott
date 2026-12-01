<?php

namespace App\Console\Commands;

use App\Models\ApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Mint an API client + token for an external consumer (e.g. Smartker).
 * The plaintext token is printed ONCE and never stored.
 *
 *   php artisan api:client "Smartker" --ability=empleados.write --ability=empleados.read
 */
class CreateApiClient extends Command
{
    protected $signature = 'api:client {name : Nombre del cliente}
                            {--ability=* : Habilidades (p.ej. empleados.write). Vacío = todas.}';

    protected $description = 'Crea un cliente de API y muestra su token (solo una vez).';

    public function handle(): int
    {
        $plain = Str::random(48);

        $client = ApiClient::create([
            'name'      => $this->argument('name'),
            'token'     => ApiClient::hashToken($plain),
            'active'    => true,
            'abilities' => $this->option('ability') ?: null,
        ]);

        $this->info("Cliente «{$client->name}» creado (id {$client->id}).");
        $this->newLine();
        $this->warn('Token (guárdalo ahora — no se vuelve a mostrar):');
        $this->line($plain);
        $this->newLine();
        $this->comment('Úsalo así:  Authorization: Bearer ' . $plain);

        return self::SUCCESS;
    }
}
