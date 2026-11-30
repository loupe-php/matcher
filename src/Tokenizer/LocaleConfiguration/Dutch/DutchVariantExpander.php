<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

use Loupe\Matcher\Tokenizer\Decompounder\Dictionary\VariantExpanderInterface;

/**
 * Accepts regular plurals whose singular is in the dictionary (oefeningen -> oefening, ruggen -> rug,
 * huizen -> huis, druppels -> druppel, ziekten -> ziekte, mogelijkheden -> mogelijkheid), and agent
 * nouns of a verb stem (pijnstiller -> stil, toiletverhoger -> verhoog).
 */
class DutchVariantExpander implements VariantExpanderInterface
{
    public function expand(string $term): array
    {
        // kinderen -> kind, eieren -> ei
        if (str_ends_with($term, 'eren') && \in_array(substr($term, 0, -4), DutchSpelling::ER_PLURAL_WORDS, true)) {
            return [substr($term, 0, -4)];
        }

        // mogelijkheden -> mogelijkheid
        if (str_ends_with($term, 'heden')) {
            return [substr($term, 0, -5).'heid'];
        }

        $variants = [];

        if (str_ends_with($term, 'en')) {
            $stem = substr($term, 0, -2);
            $variants = [$stem, ...DutchSpelling::baseForms($stem)];

            // ziekten -> ziekte
            $variants[] = substr($term, 0, -1);
        } elseif (preg_match('/(e|el|er|em|en|je|ie)s$/', $term)) {
            // -s plural only after an unstressed ending: tafels, kamers, bezems, keukens, oefenmatjes
            $variants[] = substr($term, 0, -1);
        }

        // Agent nouns of a verb stem, also in the plural: stiller -> stil, verhoger -> verhoog, lezers -> lees
        if (\strlen($term) >= 6 && preg_match('/^(.+)ers?$/', $term, $m)) {
            $variants = [...$variants, $m[1], ...DutchSpelling::baseForms($m[1])];
        }

        return array_values(array_unique($variants));
    }
}
