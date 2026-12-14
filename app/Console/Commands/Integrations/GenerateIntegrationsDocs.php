<?php

namespace App\Console\Commands\Integrations;

use App\Integrations\IntegrationsDocumentation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('integrations:docs {--check : Report whether the committed page is up to date instead of writing it}')]
#[Description('Generate the integrations documentation page from the integrations catalog.')]
class GenerateIntegrationsDocs extends Command
{
    public function handle(IntegrationsDocumentation $documentation): int
    {
        $path = base_path(IntegrationsDocumentation::PATH);
        $content = $documentation->render();

        if ($this->option('check')) {
            if (! File::exists($path) || File::get($path) !== $content) {
                $this->error(IntegrationsDocumentation::PATH.' is out of date. Run php artisan integrations:docs.');

                return self::FAILURE;
            }

            $this->info(IntegrationsDocumentation::PATH.' is up to date.');

            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);

        $this->info('Wrote '.IntegrationsDocumentation::PATH.'.');

        return self::SUCCESS;
    }
}
