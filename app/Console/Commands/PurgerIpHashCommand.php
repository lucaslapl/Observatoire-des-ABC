<?php

namespace App\Console\Commands;

use App\Models\Contribution;
use App\Services\ContributionAnonymeService;
use Illuminate\Console\Command;

/**
 * Purge RGPD des hash d'IP des contributions anonymes : rétention courte
 * (30 jours), base légale de l'intérêt légitime (protection contre
 * l'abus). Le hash ne sert qu'au plafond anti-spam (20 propositions /
 * 7 jours glissants) : au-delà de 30 jours il n'a plus d'usage, on le
 * supprime. La proposition, elle, est conservée (le travail humain
 * n'est jamais purgé).
 */
class PurgerIpHashCommand extends Command
{
    protected $signature = 'abc:purger-ip-hash';

    protected $description = 'Purge les hash d\'IP des contributions anonymes de plus de 30 jours (RGPD)';

    public function handle(): int
    {
        $purges = Contribution::query()
            ->whereNotNull('ip_hash')
            ->where('created_at', '<', now()->subDays(ContributionAnonymeService::PURGE_IP_JOURS))
            ->update(['ip_hash' => null]);

        $this->line("Hash d'IP purgés : {$purges}");

        return self::SUCCESS;
    }
}
