<?php

namespace App\Console\Commands;

use App\Services\SlaMonitor;
use Illuminate\Console\Command;

class SlaTick extends Command
{
    protected $signature = 'helpdesk:tick';

    protected $description = 'Calcul des échéances, escalades, relances et clôtures automatiques (à exécuter chaque minute)';

    public function handle(SlaMonitor $monitor): int
    {
        $stats = $monitor->run();
        $this->line(collect($stats)->map(fn ($v, $k) => "$k=$v")->implode(' '));

        return self::SUCCESS;
    }
}
