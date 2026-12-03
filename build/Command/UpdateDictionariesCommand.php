<?php

declare(strict_types=1);

namespace Loupe\Matcher\Build\Command;

use Loupe\Matcher\Build\Locale\DutchBuilder;
use Loupe\Matcher\Build\Locale\EnglishBuilder;
use Loupe\Matcher\Build\Locale\FrenchBuilder;
use Loupe\Matcher\Build\Locale\GermanBuilder;
use Loupe\Matcher\Locale;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'update-dictionaries', description: 'Updates all dictionaries')]
class UpdateDictionariesCommand
{
    public function __invoke(SymfonyStyle $io, #[Argument] string|null $locale = null, #[Option] bool $debug = false): int
    {
        $builders = [
            new GermanBuilder(),
            new EnglishBuilder(),
            new FrenchBuilder(),
            new DutchBuilder(),
        ];

        foreach ($builders as $builder) {
            if (null !== $locale && !$builder->getLocale()->matches(Locale::fromString($locale))) {
                continue;
            }

            $this->info($io, $builder->getLocale(), 'Building directory now.');

            $builder->buildDirectory(
                $io,
                __DIR__.'/../../dictionaries/'.$builder->getLocale()->toString(),
                $debug,
            );
        }

        return Command::SUCCESS;
    }

    private function info(SymfonyStyle $io, Locale $locale, string $info): void
    {
        $io->info(\sprintf('[Locale %s]: %s', $locale, $info));
    }
}
