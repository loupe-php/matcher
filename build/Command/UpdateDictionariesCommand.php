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
use Symfony\Component\Filesystem\Filesystem;
use Toflar\FastSet\FastSet;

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

        $directory = __DIR__.'/../../dictionaries';

        foreach ($builders as $builder) {
            if (null !== $locale && !$builder->getLocale()->matches(Locale::fromString($locale))) {
                continue;
            }

            $this->info($io, $builder->getLocale(), 'Building directory now.');

            $builder->buildDirectory(
                $io,
                $directory.'/'.$builder->getLocale()->toString(),
                $debug,
            );
        }

        $this->writeChecksums($directory);

        return Command::SUCCESS;
    }

    private function writeChecksums(string $directory): void
    {
        $filesystem = new Filesystem();
        $stage = sys_get_temp_dir().'/matcher-checksums-'.bin2hex(random_bytes(8));
        $filesystem->mkdir($stage, 0700);

        try {
            $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n";

            foreach (glob($directory.'/*/dictionary.gz') ?: [] as $source) {
                $set = new FastSet($stage);
                $set->build($source);

                $contents .= \sprintf("    '%s' => '%s',\n", basename(\dirname($source)), $set->compiledHash());
            }

            $filesystem->dumpFile($directory.'/checksums.php', $contents."];\n");
        } finally {
            $filesystem->remove($stage);
        }
    }

    private function info(SymfonyStyle $io, Locale $locale, string $info): void
    {
        $io->info(\sprintf('[Locale %s]: %s', $locale, $info));
    }
}
