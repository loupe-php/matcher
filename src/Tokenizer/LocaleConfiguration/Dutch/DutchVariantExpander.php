<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

use Loupe\Matcher\Tokenizer\Decompounder\Dictionary\VariantExpanderInterface;

/**
 * Accepts regular plurals whose singular is in the dictionary (see DutchPlurals), and agent nouns of a
 * verb stem (pijnstiller -> stil, toiletverhoger -> verhoog).
 */
class DutchVariantExpander implements VariantExpanderInterface
{
    public function expand(string $term): array
    {
        return array_values(array_unique([...DutchPlurals::singulars($term), ...self::agentNounStems($term)]));
    }

    /**
     * Agent nouns of a verb stem, also in the plural: stiller -> stil, verhoger -> verhoog, lezers -> lees.
     * This is a heuristic (not every -er word is an agent noun), so the dictionary builder does not use it.
     *
     * @return list<string>
     */
    public static function agentNounStems(string $term): array
    {
        if (\strlen($term) < 6 || !preg_match('/^(.+)ers?$/', $term, $m)) {
            return [];
        }

        return array_values(array_unique([$m[1], ...DutchSpelling::baseForms($m[1])]));
    }
}
