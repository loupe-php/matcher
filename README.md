# Loupe Matcher

Loupe Matcher turns plain search queries and arbitrary text into precise, user-friendly matches: tokenize phrases and
negations, normalize language-specific spelling variants, decompose compound words, calculate match spans, and format the
result with highlighting, cropping, and truncation.

## Installation

```bash
composer require loupe/matcher
```

## Quick Start

Here's a simple example of how to use Loupe Matcher to highlight search terms in a text document and crop around the highlights:

```php
use Loupe\Matcher\Tokenizer\LocaleConfiguration\English;
use Loupe\Matcher\Tokenizer\Tokenizer;
use Loupe\Matcher\Matcher;
use Loupe\Matcher\Formatter;
use Loupe\Matcher\FormatterOptions;

$tokenizer = new Tokenizer(new English());
$matcher = new Matcher($tokenizer);
$formatter = new Formatter($matcher);

$options = (new FormatterOptions())
    ->withEnableHighlight()
    ->withEnableCrop()
    ->withCropLength(20);

$result = $formatter->format(
    'I always take my toothbrush with me for holidays',
    'brush',
    $options
);

// "…take my <em>toothbrush</em> with…"
```

## Core Components

### Tokenizer

**Purpose:** Breaks text into searchable tokens (words, phrases, terms) for accurate matching.

The `Tokenizer` converts strings into `TokenCollection` objects, handling:

- Word boundaries using `ext-intl` rules
- Phrase groups (quoted terms like `"exact phrase"`)
- Negated terms (prefixed with `-`)
- Locale-specific tokenization
- Locale-specific term decomposition

```php
$localeConfiguration = null; // Must implement the `LocaleConfigurationInterface`. 
$tokenizer = new Tokenizer($localeConfiguration); // Optional locale configuration
$tokens = $tokenizer->tokenize('search for "exact phrase" -exclude');

$tokens->all();          // All tokens
$tokens->phraseGroups(); // Quoted phrases only
$tokens->allNegated();   // Terms to exclude
```

If you want to configure the way the `Tokenizer` handles locale specifics (such as decomposition or normalization), you
can provide your own implementation of the `LocaleConfigurationInterface` or use any of the pre-built configurations shipped
with this library. There are currently the following:

- English: Handles decomposition (`toothbrush` -> `tooth`, `brush`)
- German: Handles normalization of German umlauts as well as `ß` and also decomposition (`Zeitungspapier` -> `zeitung`, `papier`)
- French: Handles elisions (`l’acompte`, `l'acompte` -> `acompte`; `jusqu’à` -> `a`) and decomposes compounds with a dictionary generated from Kaikki’s French Wiktionary data (`tirebouchon` -> `tire`, `bouchon`)
- Dutch: Decomposes compounds with linking elements (`verzekeringsmaatschappij` -> `verzekering`, `maatschappij`; `pannenkoek` -> `pan`, `koek`) with a dictionary generated from the [OpenTaal](https://github.com/OpenTaal/opentaal-wordlist) word list

Checkout the [separate docs on decomposition](./docs/decomposition.md) if you want to improve the existing locale configurations
or add support for a new one!

#### Dictionary licences

The library's code is licensed under the MIT License. The packaged dictionaries are derived from third-party word lists
and keep their own licences, given in a `LICENSE` file next to each `dictionary.gz`:

- German, English and French: derived from [Wiktionary](https://www.wiktionary.org) via [kaikki.org](https://kaikki.org)
  (Wiktextract), licensed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/)
- Dutch: derived from the [OpenTaal](https://github.com/OpenTaal/opentaal-wordlist) word list, licensed under the
  [Revised BSD License](https://opensource.org/license/bsd-3-clause) (3-clause)

#### FastSet dictionary cache

Preconfigured locales reuse compiled dictionaries across indexes through the system temporary directory.
Matcher supplies the packaged SHA-256 checksum so FastSet can verify a shared entry before using it.
FastSet checks both the shared cache and a local fallback for a warm entry before compiling.
The fallback defaults to the packaged dictionary directory. You can supply an application-controlled directory instead.

```php
$tokenizer = Tokenizer::createFromPreconfiguredLocaleConfiguration(
    Locale::fromString('de'),
    '/var/cache/my-app/loupe-matcher',
);
```

In this example, the German fallback is created under `/var/cache/my-app/loupe-matcher/de` only when needed.
You can also pass the same path as the `$fastSetCacheDirectory` argument to a preconfigured locale.
If you construct a `FastSetDictionary` directly, pass an ordered list of `Toflar\FastSet\CacheDirectory`
objects as its second argument. Supply a checksum for any directory writable by other users.

#### Decomposition result cache

Decomposition results are cached per complete token with a default LRU budget of 25,000 entries. Configure
the budget with `ResultCacheConfiguration`. A budget of zero explicitly disables the cache, while negative
budgets are rejected:

```php
use Loupe\Matcher\Tokenizer\Decompounder\ResultCacheConfiguration;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\English;
use Loupe\Matcher\Tokenizer\Tokenizer;

$cacheConfiguration = (new ResultCacheConfiguration())->withMaximumEntries(10_000);
$tokenizer = new Tokenizer(new English(resultCacheConfiguration: $cacheConfiguration));

$tokenizer->clearCache(); // Release retained decomposition results in long-running processes.

$disabledCacheConfiguration = (new ResultCacheConfiguration())->withDisabled();
$uncachedTokenizer = new Tokenizer(new English(resultCacheConfiguration: $disabledCacheConfiguration));
```

Run `composer bench-movies` to measure English tokenization across the 31,944 movie corpus. The first run downloads
`movies.json` into the ignored `var/` directory so the benchmark data is never committed. This dedicated benchmark makes
cache changes comparable without slowing down the regular `composer bench` suite.

### Matcher

**Purpose:** Finds which tokens in your text match the search query.

The `Matcher` compares tokenized text against search terms, with support for:

- Stop word filtering (ignore common words like "the", "and")
- Match span calculation (start/end positions)
- Flexible matching between token collections

```php
$matcher = new Matcher($tokenizer, ['the', 'and', 'or']); // Stop words
$matches = $matcher->calculateMatches('Text to search', 'search query');

// Get position information for highlighting
$spans = $matcher->calculateMatchSpans('Text to search', 'query', $matches);
foreach ($spans as $span) {
    echo "Match at position {$span->getStartPosition()}-{$span->getEndPosition()}";
}
```

### Formatter

**Purpose:** Combines matching and highlighting to create formatted output with context.

The `Formatter` orchestrates the entire process:

- Highlights matched terms with HTML tags
- Crops text to show relevant context around matches
- Truncates long text while preserving word boundaries and highlights
- Configurable through `FormatterOptions`

```php
$formatter = new Formatter($matcher);

$options = (new FormatterOptions())
    ->withEnableHighlight()
    ->withHighlightStartTag('<mark>')
    ->withHighlightEndTag('</mark>')
    ->withEnableCrop()
    ->withCropLength(150)
    ->withCropMarker(' ... ')
    ->withEnableTruncation()
    ->withTruncationLength(200)
    ->withTruncationMarker('...')
    ->withEnableMatchPrioritization();

$result = $formatter->format($text, $query, $options);
echo $result->getFormattedText();
```

#### Match Prioritization

By default, cropping emits snippets around every match cluster and truncation cuts from the start. Enabling `withEnableMatchPrioritization()` will attempt to choose the most relevant window(s) for display. Windows are scored by distinct query terms hit, then total matches, then density.

- **Cropping** now finds the best windows around matches, limits each window to `crop_length` and shows up to `crop_max_fragments` windows in document order.
- **Truncation** picks a single window centered on the best cluster of matches and falls back to truncating from the start if no matches are found in the attribute.

## Advanced Usage

### Custom Tokenizer

Implement `TokenizerInterface` for specialized tokenization:

```php
class CustomTokenizer implements TokenizerInterface {
    public function tokenize(string $text): TokenCollection {
        // Your custom tokenization logic
    }

    public function matches(Token $token, TokenCollection $tokens): bool {
        // Your custom logic for checking if a token is a match
    }
}
```

### Pre-highlighted Text Cropping

When you already have highlighted text that needs cropping:

```php
$cropper = new \Loupe\Matcher\Formatting\Cropper(
    cropLength: 50,
    cropMarker: '…',
    highlightStartTag: '<em>',
    highlightEndTag: '</em>'
);

// "...text with <em>highlighted</em> terms."
echo $cropper->cropHighlightedText('Long text with <em>highlighted</em> terms.');
```

### Using Pre-calculated Matches

When you already have a `TokenCollection` of matches (e.g., from a previous search operation or external source), you can format text directly without re-calculating matches. This approach is useful when your search engine already provides match information or you want to cache match results for performance.

```php
// Assume you already have matches from somewhere else
$existingMatches = new TokenCollection(/* ... */);

// Set up the tokenizer, matcher, and formatter as usual
$tokenizer = new Tokenizer();
$matcher = new Matcher($tokenizer);
$formatter = new Formatter($matcher);
$options = (new FormatterOptions())
    ->withEnableHighlight()
    ->withEnableCrop()
    ->withCropLength(100);

// Format using the existing matches - no duplicate processing
$result = $formatter->format($text, $query, $options, matches: $existingMatches);
echo $result->getFormattedText();
```
