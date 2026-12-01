<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

/**
 * The regular Dutch plural-to-singular rules, shared by the dictionary builder (which takes plurals out of
 * the word list) and the runtime lookups (which accept them again): oefeningen -> oefening, ruggen -> rug,
 * huizen -> huis, druppels -> druppel, ziekten -> ziekte, mogelijkheden -> mogelijkheid, kinderen -> kind.
 */
final class DutchPlurals
{
    /**
     * @return list<string> candidate singulars; which one is a word is up to the caller
     */
    public static function singulars(string $term): array
    {
        // kinderen -> kind, eieren -> ei
        if (str_ends_with($term, 'eren') && \in_array(substr($term, 0, -4), DutchSpelling::ER_PLURAL_WORDS, true)) {
            return [substr($term, 0, -4)];
        }

        // mogelijkheden -> mogelijkheid
        if (str_ends_with($term, 'heden')) {
            return [substr($term, 0, -5).'heid'];
        }

        if (str_ends_with($term, 'en')) {
            $stem = substr($term, 0, -2);

            // ziekten -> ziekte
            return array_values(array_unique([$stem, ...DutchSpelling::baseForms($stem), substr($term, 0, -1)]));
        }

        // -s plural only after an unstressed ending: tafels, kamers, bezems, keukens, oefenmatjes
        if (preg_match('/(e|el|er|em|en|je|ie)s$/', $term)) {
            return [substr($term, 0, -1)];
        }

        return [];
    }
}
