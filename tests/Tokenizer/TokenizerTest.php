<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tests\Tokenizer;

use Loupe\Matcher\Locale;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\German;
use Loupe\Matcher\Tokenizer\Token;
use Loupe\Matcher\Tokenizer\Tokenizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TokenizerTest extends TestCase
{
    #[TestWith(['de'])]
    #[TestWith(['en'])]
    #[TestWith(['fr'])]
    #[TestWith(['nl'])]
    public function testDecomposition(string $locale): void
    {
        $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString($locale));
        $fixture = (string) file_get_contents(__DIR__.'/Fixtures/Decomposition/'.$locale.'.txt');
        $tests = [];

        foreach (array_filter(explode("\n", $fixture)) as $line) {
            if (!str_starts_with($line, '#')) {
                $tests[] = $line;
            }
        }

        foreach ($tests as $test) {
            $terms = explode(',', $test);
            $compound = $terms[0];
            $withVariants = $tokenizer->tokenize($compound)->allTermsWithVariants();

            sort($terms, SORT_STRING);
            sort($withVariants, SORT_STRING);

            $this->assertSame($terms, $withVariants);
        }
    }

    public function testCreatesLocaleSpecificFastSetCacheDirectory(): void
    {
        $cacheDirectory = sys_get_temp_dir().'/loupe-matcher-'.bin2hex(random_bytes(8));

        try {
            $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString('en'), $cacheDirectory);

            $this->assertContains('tooth', $tokenizer->tokenize('toothbrush')->allTermsWithVariants());
            $this->assertFileExists($cacheDirectory.'/en/hashes_xxh3.bin');
            $this->assertFileExists($cacheDirectory.'/en/index_xxh3.bin');
        } finally {
            (new Filesystem())->remove($cacheDirectory);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string>}>
     */
    public static function frenchElisionCases(): iterable
    {
        yield 'typographic apostrophe' => ['Comment fonctionnent l’acompte ?', ['comment', 'fonctionnent', 'acompte']];
        yield 'straight apostrophe' => ["Versez l'acompte", ['versez', 'acompte']];
        yield 'upper case' => ['L’ACOMPTE', ['acompte']];
        yield 'accented word' => ['Partir d’Été', ['partir', 'ete']];
        yield 'every particle' => [
            "c'est d'eau j'ai l'an m'y n'en s'il t'aime qu'elle jusqu'à lorsqu'on puisqu'ici quoiqu'avant",
            ['est', 'eau', 'ai', 'an', 'y', 'en', 'il', 'aime', 'elle', 'a', 'on', 'ici', 'avant'],
        ];
        yield 'particle ending a longer word' => ["aujourd'hui", ["aujourd'hui"]];
        yield 'word that is not a particle' => ["presqu'île", ["presqu'ile"]];
    }

    /**
     * @param array<string> $expected
     */
    #[DataProvider('frenchElisionCases')]
    public function testFrenchElision(string $input, array $expected): void
    {
        $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString('fr'));

        $this->assertSame($expected, $tokenizer->tokenize($input)->allTermsWithVariants());

        // Queries are tokenized without variants: they must lose the particle too.
        $this->assertSame($expected, $tokenizer->tokenize($input, false)->allTermsWithVariants());
    }

    public function testFrenchCompoundVariants(): void
    {
        $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString('fr'));
        $text = 'L’AUTOCOLLANT tirebouchon tournevis imperméable';

        $this->assertSame(
            ['autocollant', 'auto', 'collant', 'tirebouchon', 'bouchon', 'tire', 'tournevis', 'tourne', 'vis', 'impermeable'],
            $tokenizer->tokenize($text)->allTermsWithVariants(),
        );

        $this->assertSame(
            ['autocollant', 'tirebouchon', 'tournevis', 'impermeable'],
            $tokenizer->tokenize($text, false)->allTermsWithVariants(),
        );
    }

    public function testDutchCompoundVariants(): void
    {
        $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString('nl'));
        $text = 'Ziekenhuisbezoek pannenkoeken schakelen kinderen thuiskomen';

        $this->assertSame(
            ['ziekenhuisbezoek', 'bezoek', 'huis', 'huisbezoek', 'ziek', 'ziekenhuis', 'pannenkoeken', 'koek', 'pan', 'schakelen', 'kinderen', 'thuiskomen', 'komen', 'thuis'],
            $tokenizer->tokenize($text)->allTermsWithVariants(),
        );

        $this->assertSame(
            ['ziekenhuisbezoek', 'pannenkoeken', 'schakelen', 'kinderen', 'thuiskomen'],
            $tokenizer->tokenize($text, false)->allTermsWithVariants(),
        );
    }

    public function testFrenchElisionKeepsTheWholeWordAsOriginalSpan(): void
    {
        $tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString('fr'));
        $token = $tokenizer->tokenize('Payer l’acompte')->all()[1];

        $this->assertSame('acompte', $token->getTerm());
        $this->assertSame(6, $token->getOriginalStartPosition());
        $this->assertSame(9, $token->getOriginalLength());
    }

    #[TestWith([null])]
    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testOtherLocalesKeepApostrophes(string|null $locale): void
    {
        $tokenizer = null === $locale ? new Tokenizer() : Tokenizer::createFromPreconfiguredLocaleConfiguration(Locale::fromString($locale));

        $this->assertSame(["l'acompte", "don't"], $tokenizer->tokenize("l'acompte don't", false)->allTermsWithVariants());
    }

    public function testGermanEszettNormalization(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Die Straße ist neben dem größeren Gebäude.');

        // ß should normalize to ss
        $this->assertSame(
            [
                'die',
                'strasse',
                'ist',
                'neben',
                'dem',
                'grosseren',
                'gebaude',
            ],
            $tokens->allTermsWithVariants(),
        );
    }

    public function testIcelandicSpecialCharacters(): void
    {
        $tokenizer = new Tokenizer();

        // ð (eth) and þ (thorn) are special characters that should normalize to d and th
        $this->assertSame(
            [
                'thad',
                'er',
                'gott',
                'ad',
                'lesa',
                'islenska',
            ],
            $tokenizer->tokenize('Það er gott að lesa íslenska.')
                ->allTermsWithVariants(),
        );
    }

    public function testChineseCrawlerQuery(): void
    {
        $tokenizer = new Tokenizer();

        $this->assertSame(
            [
                '关于',
                '举办',
                '河',
                '东区',
                '2026',
                '年度',
                '新兴',
                '领域',
                '党',
                '建',
                '培训',
                '班',
                '暨',
                '两',
                '企',
                '三',
                '新',
                '党',
                '组织',
                '书记',
            ],
            array_map(
                static fn (Token $token): string => $token->getTerm(),
                $tokenizer->tokenize('关于举办河东区2026年度新兴领域党建培训班暨“两企三新”党组织书记')->all(),
            ),
        );
    }

    public function testKeepIntermediateTerms(): void
    {
        $keep = new Tokenizer(new German());
        $ignore = new Tokenizer(new German(false));

        $keepResult = $keep->tokenize('silvesterfeuerwerk')->allTermsWithVariants();
        $ignoreResult = $ignore->tokenize('silvesterfeuerwerk')->allTermsWithVariants();

        sort($keepResult, SORT_STRING);
        sort($ignoreResult, SORT_STRING);

        $this->assertSame(['feuer', 'feuerwerk', 'silvester', 'silvesterfeuerwerk', 'werk'], $keepResult);
        $this->assertSame(['feuer', 'silvester', 'silvesterfeuerwerk', 'werk'], $ignoreResult);
    }

    public function testMaximumTokens(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Hallo, mein Name ist Hase und ich weiß von nichts.', true, 5);

        $this->assertCount(5, $tokens);

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
            ],
            $tokenizer->tokenize('Hallo, mein Name ist Hase und ich weiß von nichts.', true, 5)
                ->allTermsWithVariants(),
        );
    }

    public function testNegatedPhrases(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Hallo, -mein -"Name ist Hase" und -ich "weiß von" -nichts.');

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
                'und',
                'ich',
                'weiss',
                'von',
                'nichts',
            ],
            $tokens->allTermsWithVariants(),
        );

        $this->assertSame(
            [
                'mein',
                'name',
                'ist',
                'hase',
                'ich',
                'nichts',
            ],
            $tokens->allNegatedTermsWithVariants(),
        );
    }

    public function testNegatedTokens(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Hallo, mein -Name ist -Hase und ich weiß von -nichts.');

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
                'und',
                'ich',
                'weiss',
                'von',
                'nichts',
            ],
            $tokens->allTermsWithVariants(),
        );

        $this->assertSame(
            [
                'name',
                'hase',
                'nichts',
            ],
            $tokens->allNegatedTermsWithVariants(),
        );
    }

    public function testNegatedWordPartPhraseTokens(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('-Hallo, mein -Name-ist-Hase und -"ich weiß" von 64-bit-Dingen.');

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
                'und',
                'ich',
                'weiss',
                'von',
                '64',
                'bit',
                'dingen',
            ],
            $tokens->allTermsWithVariants(),
        );

        $this->assertSame(
            [
                'hallo',
                'name',
                'ist',
                'hase',
                'ich',
                'weiss',
            ],
            $tokens->allNegatedTermsWithVariants(),
        );
    }

    public function testNegatedWordPartTokens(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Hallo, mein -Name-ist-Hase und -ich weiß von 64-bit-Dingen.');

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
                'und',
                'ich',
                'weiss',
                'von',
                '64',
                'bit',
                'dingen',
            ],
            $tokens->allTermsWithVariants(),
        );

        $this->assertSame(
            [
                'name',
                'ist',
                'hase',
                'ich',
            ],
            $tokens->allNegatedTermsWithVariants(),
        );
    }

    public function testOriginalTermPositionAndLength(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Die größere Straße ist lang.');

        $this->assertSame(
            [
                'die',
                'grossere',
                'strasse',
                'ist',
                'lang',
            ],
            $tokens->allTermsWithVariants(),
        );

        // The original term length should be remembered even after normalization
        $this->assertSame(13, $tokens->all()[2]->getStartPosition());
        $this->assertSame(7, $tokens->all()[2]->getLength());
        $this->assertSame(20, $tokens->all()[2]->getEndPosition());

        $this->assertSame(12, $tokens->all()[2]->getOriginalStartPosition());
        $this->assertSame(6, $tokens->all()[2]->getOriginalLength());
        $this->assertSame(18, $tokens->all()[2]->getOriginalEndPosition());
    }

    public function testPolishLNormalization(): void
    {
        $tokenizer = new Tokenizer();

        // Ł/ł should normalize to l
        $this->assertSame(
            [
                'lodz',
                'ma',
                'piekne',
                'zolte',
                'lodzie',
            ],
            $tokenizer->tokenize('Łódź ma piękne żółte łodzie.')
                ->allTermsWithVariants(),
        );
    }

    public function testSlovakDiacriticsNormalization(): void
    {
        $tokenizer = new Tokenizer();

        // Slovak diacritics: č, š, ž, ň, ľ, ť, ď, á, é, í, ó, ú, ý, ô should normalize to c, s, z, n, l, t, d, a, e, i, o, u, y, o
        $this->assertSame(
            [
                'kniznica',
                'ma',
                'velky',
                'vyber',
                'knih',
                'a',
                'casopisov',
            ],
            $tokenizer->tokenize('Knižnica má veľký výber kníh a časopisov.')
                ->allTermsWithVariants(),
        );
    }

    public function testSwedishDiacriticsNormalization(): void
    {
        $tokenizer = new Tokenizer();

        // å/ä/ö should normalize to a/a/o
        $this->assertSame(
            [
                'blabarssoppa',
                'ar',
                'god',
                'och',
                'sot',
            ],
            $tokenizer->tokenize('Blåbärssoppa är god och söt.')
                ->allTermsWithVariants(),
        );
    }

    public function testTokenizeWithPhrases(): void
    {
        $tokenizer = new Tokenizer();

        $this->assertSame(
            [
                'hallo',
                'mein',
                'name',
                'ist',
                'hase',
                'und',
                'ich',
                'weiss',
                'von',
                'nichts',
            ],
            $tokenizer->tokenize('Hallo, mein "Name ist Hase" und ich weiß von nichts.')
                ->allTermsWithVariants(),
        );
    }

    public function testTokenKnowsIfItWasFolded(): void
    {
        $tokenizer = new Tokenizer();
        $tokens = $tokenizer->tokenize('Thomas Müller thomas');

        $this->assertFalse($tokens->all()[0]->wasFolded());
        $this->assertTrue($tokens->all()[1]->wasFolded());
        $this->assertFalse($tokens->all()[2]->wasFolded());
    }
}
