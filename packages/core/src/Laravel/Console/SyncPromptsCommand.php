<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use ControLlm\Application\Prompts\PromptCanonSynchronizer;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Synchronizes file-based prompt canon definitions into the database prompts table or checks for drift.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:prompts:sync')]
final class SyncPromptsCommand extends Command
{
    #[Override]
    protected $signature = 'llm:prompts:sync {--check : Check file-to-database drift without writing}';

    #[Override]
    protected $description = 'Synchronize prompt canon markdown files into the ControLlm prompts table';

    public function handle(PromptCanonSynchronizer $synchronizer): int
    {
        if ($this->option('check') === true) {
            $drift = $synchronizer->drift();

            if ($drift === []) {
                $this->info('No prompt canon drift detected.');

                return self::SUCCESS;
            }

            foreach ($drift as $line) {
                $this->error($line);
            }

            return self::FAILURE;
        }

        $synchronizer->sync();
        $this->info('Prompts synchronized.');

        return self::SUCCESS;
    }
}
