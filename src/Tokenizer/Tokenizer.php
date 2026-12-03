<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer;

use Loupe\Matcher\Locale;
use Loupe\Matcher\Tokenizer\Decompounder\ResultCacheConfiguration;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\English;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\French;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\German;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\LocaleConfigurationInterface;
use Loupe\Matcher\Tokenizer\Normalizer\AsciiNormalizerInterface;
use Loupe\Matcher\Tokenizer\Normalizer\Normalizer;
use Loupe\Matcher\Tokenizer\Normalizer\NormalizerInterface;

class Tokenizer implements TokenizerInterface
{
    private readonly bool $asciiFastPath;

    private readonly \IntlRuleBasedBreakIterator $breakIterator;

    private readonly NormalizerInterface $normalizer;

    public function __construct(private readonly LocaleConfigurationInterface|null $localeConfiguration = null)
    {
        $this->breakIterator = \IntlRuleBasedBreakIterator::createWordInstance($this->localeConfiguration?->getLocale()->toString()); // @phpstan-ignore-line - null is allowed
        $this->normalizer = $this->localeConfiguration?->getNormalizer() ?? new Normalizer();
        $this->asciiFastPath = !$this->normalizer instanceof AsciiNormalizerInterface;
    }

    public static function createFromPreconfiguredLocaleConfiguration(Locale $locale, string|null $fastSetCacheDirectory = null, ResultCacheConfiguration|null $resultCacheConfiguration = null): self
    {
        return new self(self::getPreconfiguredLocaleConfigurationForLocale($locale, $fastSetCacheDirectory, $resultCacheConfiguration));
    }

    public static function getPreconfiguredLocaleConfigurationForLocale(Locale $locale, string|null $fastSetCacheDirectory = null, ResultCacheConfiguration|null $resultCacheConfiguration = null): LocaleConfigurationInterface|null
    {
        return match ($locale->getPrimaryLanguage()) {
            'de' => new German(fastSetCacheDirectory: $fastSetCacheDirectory, resultCacheConfiguration: $resultCacheConfiguration),
            'en' => new English(fastSetCacheDirectory: $fastSetCacheDirectory, resultCacheConfiguration: $resultCacheConfiguration),
            'fr' => new French(fastSetCacheDirectory: $fastSetCacheDirectory, resultCacheConfiguration: $resultCacheConfiguration),
            'nl' => new Dutch(fastSetCacheDirectory: $fastSetCacheDirectory, resultCacheConfiguration: $resultCacheConfiguration),
            default => null,
        };
    }

    public function clearCache(): void
    {
        $this->localeConfiguration?->clearCache();
    }

    public function matches(Token $token, TokenCollection $tokens): bool
    {
        foreach ($tokens->all() as $checkToken) {
            foreach ($checkToken->allTerms() as $checkTerm) {
                if (\in_array($checkTerm, $token->allTerms(), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function tokenize(string $string, bool $withVariants = true, int|null $maxTokens = null): TokenCollection
    {
        $this->breakIterator->setText($string);
        $localeConfiguration = $this->localeConfiguration;
        $enhanceTokens = $withVariants && null !== $localeConfiguration;

        /** @var array<Token> $tokenList */
        $tokenList = [];
        $id = 0;
        $position = 0;
        $originalPosition = 0;
        $phrase = false;
        $startsPhrase = false;
        $negated = false;
        $whitespace = true;

        $allAscii = !preg_match('/[^\x00-\x7F]/', $string);

        foreach ($this->breakIterator->getPartsIterator() as $term) {
            // Set negation if the previous token was not a word and we're not in a phrase
            if (!$phrase && $whitespace) {
                $negated = false;
                if ('-' === $term) {
                    $negated = true;
                }
            }

            // Toggle phrases between quotes
            if ('"' === $term) {
                $phrase = !$phrase;
                if ($phrase) {
                    $startsPhrase = true;
                } else {
                    $startsPhrase = false;
                    $negated = false;
                }
            }

            $status = $this->breakIterator->getRuleStatus();
            $word = $status >= \IntlBreakIterator::WORD_NONE_LIMIT;
            $whitespace = false;

            // Fast path for pure-ascii tokens: skips normalization and folding
            $isAscii = $allAscii || !preg_match('/[^\x00-\x7F]/', (string) $term);
            $originalLength = $isAscii ? \strlen((string) $term) : mb_strlen((string) $term, 'UTF-8');

            if (!$word) {
                // Non-word path: set whitespace flag for negation/quote logic, skip term work
                $whitespace = ' ' === $term || \IntlChar::isspace($term);
                $position += $originalLength;
                $originalPosition += $originalLength;
                continue;
            }

            // $id is incremented per kept token, so it doubles as count
            if (null !== $maxTokens && $id >= $maxTokens) {
                break;
            }

            if ($isAscii && $this->asciiFastPath) {
                // Fast path: ascii tokens can never be folded and length doesn't change
                $term = strtolower((string) $term);
                $termLength = $originalLength;
                $wasFolded = false;
            } else {
                $originalTerm = $term;

                $term = $this->normalizer->normalize($term);
                $term = mb_strtolower($term, 'UTF-8');

                $wasFolded = mb_strtolower((string) $originalTerm, 'UTF-8') !== $term;
                $termLength = !preg_match('/[^\x00-\x7F]/', $term) ? \strlen($term) : mb_strlen($term, 'UTF-8');
            }

            $token = new Token(
                $id++,
                $term,
                $position,
                $phrase,
                $negated,
                $wasFolded,
                $originalPosition,
                $originalLength,
                $termLength,
            );

            if ($startsPhrase) {
                $token = $token->withPhraseStart();
                $startsPhrase = false;
            }

            if ($enhanceTokens) {
                $token = $localeConfiguration->enhanceToken($token);
            }

            $tokenList[] = $token;
            $position += $termLength;
            $originalPosition += $originalLength;
        }

        return new TokenCollection($tokenList);
    }
}
