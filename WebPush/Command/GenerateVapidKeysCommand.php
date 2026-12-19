<?php

declare(strict_types=1);

namespace Jul6Art\PushBundle\WebPush\Command;

use Jul6Art\PushBundle\WebPush\VapidKeys;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The application's VAPID key pair, made once — a new pair makes every subscribed device subscribe again. */
#[AsCommand(name: 'push:web-push:keys', description: "Writes the application's VAPID key pair for web push")]
final readonly class GenerateVapidKeysCommand
{
    public function __construct(
        private VapidKeys $keys,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option(description: 'Keeps the pair the application has, if it has one')] bool $skipIfExists = false): int
    {
        if ($this->keys->exists()) {
            if ($skipIfExists) {
                $io->note('The application has its VAPID key pair already.');

                return Command::SUCCESS;
            }
            $io->warning('The application had a pair: every device subscribed with it must subscribe again.');
        }
        $this->keys->generate();
        $io->success("The application's VAPID key pair is written.");

        return Command::SUCCESS;
    }
}
