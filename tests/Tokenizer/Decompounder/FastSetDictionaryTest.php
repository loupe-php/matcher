<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tests\Tokenizer\Decompounder;

use Loupe\Matcher\Tokenizer\Decompounder\Dictionary\FastSetDictionary;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Toflar\FastSet\CacheDirectory;
use Toflar\FastSet\SetBuilder;

final class FastSetDictionaryTest extends TestCase
{
    private const WORKER = <<<'PHP'
        require $argv[1];

        $locale = Loupe\Matcher\Locale::fromString('en');
        $tokenize = static function (string $index) use ($locale, $argv): string {
            $tokenizer = Loupe\Matcher\Tokenizer\Tokenizer::createFromPreconfiguredLocaleConfiguration($locale, $argv[2].'/'.$index);

            return serialize($tokenizer->tokenize('The toothbrush and the treehouse.'));
        };

        $cold = $tokenize('cold');
        mkdir($argv[2].'/warm', 0555);

        try {
            $warm = $tokenize('warm');
        } finally {
            chmod($argv[2].'/warm', 0700);
        }

        [$shared] = glob(sys_get_temp_dir().'/fast-set-*', GLOB_ONLYDIR);
        rename($shared, $shared.'.original');
        touch($shared);
        echo json_encode([$cold, $warm, $tokenize('fallback')], JSON_THROW_ON_ERROR);
        PHP;

    public function testColdWarmAndFallbackTokenizationAreIdentical(): void
    {
        if (!\function_exists('proc_open')) {
            $this->markTestSkipped('A subprocess is required.');
        }

        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/loupe-matcher-test-'.bin2hex(random_bytes(8));
        $filesystem->mkdir($directory, 0700);

        try {
            $output = $this->tokenizeInNewProcess($directory);
            [$cold, $warm, $fallback] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

            $this->assertIsString($cold);
            $this->assertStringContainsString('s:5:"tooth";', $cold);
            $this->assertSame($cold, $warm);
            $this->assertSame($cold, $fallback);
            $this->assertDirectoryDoesNotExist($directory.'/cold');
            $this->assertDirectoryDoesNotExist($directory.'/warm/en');
            $this->assertDirectoryExists($directory.'/fallback/en');
        } finally {
            $filesystem->remove($directory);
        }
    }

    public function testCustomDictionaryUsesCallerCache(): void
    {
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/loupe-matcher-test-'.bin2hex(random_bytes(8));
        $filesystem->mkdir($directory, 0700);

        try {
            $source = $directory.'/dictionary.gz';
            SetBuilder::buildFromArray(['tooth'], $source);

            $dictionary = new FastSetDictionary($directory, [new CacheDirectory($directory.'/cache')]);
            $this->assertTrue($dictionary->has('tooth'));
            $this->assertDirectoryExists($directory.'/cache');
        } finally {
            $filesystem->remove($directory);
        }
    }

    private function tokenizeInNewProcess(string $directory): string
    {
        $command = [PHP_BINARY, '-d', 'sys_temp_dir='.$directory, '-r', self::WORKER, '--', \dirname(__DIR__, 3).'/vendor/autoload.php', $directory];

        // @phpstan-ignore syscall.unsafe (The isolated PHP process needs its own system temporary directory)
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        // @phpstan-ignore syscall.unsafe (Wait for the subprocess and verify its exit code)
        $this->assertSame(0, proc_close($process), (string) $errors);
        $this->assertIsString($output);

        return $output;
    }
}
