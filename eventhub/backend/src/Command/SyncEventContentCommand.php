<?php

declare(strict_types=1);

namespace App\Command;

use App\Content\EventContentSync;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:sync-event-content', description: 'Import the current EventHub content from Bitrix')]
final readonly class SyncEventContentCommand
{
    public function __construct(private EventContentSync $contentSync)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $this->contentSync->sync();
        } catch (\Throwable $error) {
            $io->error('Bitrix sync failed: '.$error->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
