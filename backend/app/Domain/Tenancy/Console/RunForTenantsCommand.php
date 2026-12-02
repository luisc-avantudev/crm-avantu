<?php

namespace App\Domain\Tenancy\Console;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs an Artisan command once per tenant, with the context set.
 *
 *     php artisan tenants:run activitylog:clean
 *     php artisan tenants:run some:command --tenant=demo --tenant=holanda-pets
 *
 * In routes/console.php: Schedule::command('tenants:run some:command')->daily();
 */
class RunForTenantsCommand extends Command
{
    protected $signature = 'tenants:run
        {artisan_command : The command to run for each tenant, with its arguments}
        {--tenant=* : Only these tenants (id or slug)}';

    protected $description = 'Run an Artisan command for every active tenant, setting the tenant context';

    public function handle(TenantContext $context, Kernel $artisan): int
    {
        $command = (string) $this->argument('artisan_command');
        /** @var list<string> $only */
        $only = (array) $this->option('tenant');
        $failures = 0;

        $count = $context->each(function (Tenant $tenant) use ($artisan, $command, &$failures) {
            $this->components->info("[{$tenant->slug}] {$command}");

            $exitCode = $artisan->call($command, [], $this->output->getVerbosity() >= OutputInterface::VERBOSITY_NORMAL ? $this->output : null);

            if ($exitCode !== self::SUCCESS) {
                $failures++;
                $this->components->error("[{$tenant->slug}] exit code {$exitCode}");
            }
        }, $only === [] ? null : $only);

        $this->components->info("Ran for {$count} tenant(s).");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
