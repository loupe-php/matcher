<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

use Loupe\Matcher\Tokenizer\Decompounder\BoundaryCandidate;
use Loupe\Matcher\Tokenizer\Decompounder\BoundaryContext;
use Loupe\Matcher\Tokenizer\Decompounder\DefaultConfiguration;
use Loupe\Matcher\Tokenizer\Decompounder\Term;
use Loupe\Matcher\Tokenizer\Decompounder\TermPool;
use Loupe\Matcher\Tokenizer\Decompounder\TermValidator\TermValidatorInterface;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

/**
 * Dutch linking elements ("tussenklanken"):
 *  -s- verzekering|s|maatschappij, slager|s|mes
 *  -en- boek|en|kast, and with the plural spelling undone: pann|en|koek -> pan, huiz|en|markt -> huis,
 *       briev|en|bus -> brief, og|en|druppels -> oog
 *  -e- only after a doubled consonant: zonn|e|bril -> zon
 *  -er- only for the closed class of words with an -eren plural: kind|er|arts, ei|er|dop
 *
 * Term validity comes in two flavours: the term pool also accepts regular plurals (via the variant
 * expander), while "lemma" means the term itself is in the word list. A left part must be a lemma
 * to take a linking element (no paarden|s|taart), and a lemma that happens to end in a linking element
 * is kept whole (regen|jas, kruis|band, not reeg|en|jas or krui|s|band).
 */
class DutchDecompounderConfiguration extends DefaultConfiguration
{
    /**
     * Heads that turn the word before them into an adjective (belang|rijk, zin|vol, pijn|vrij). A listed
     * adjective is not split at such a head: it is often lexicalised (belangrijk), searching for the head
     * alone is useless, and the left part is still found by Loupe's prefix search. Unlisted, new adjectives
     * (vezelrijk if it were missing) are still split.
     */
    private const SUFFIXOID_HEADS = ['rijk', 'vol', 'vrij', 'waardig', 'vormig', 'zuchtig', 'bestendig', 'gevoelig'];

    /**
     * @var array<string, bool>
     */
    private array $lemmaCache = [];

    public function __construct(
        private readonly TermPool $termPool,
        private readonly TermValidatorInterface $lemmaValidator,
        int $minimumDecompositionTermLength,
    ) {
        parent::__construct($termPool, $minimumDecompositionTermLength);
    }

    public function boundaryCandidates(BoundaryContext $boundaryContext): iterable
    {
        $word = $boundaryContext->term->term;
        $left = $boundaryContext->left;
        $right = $boundaryContext->right;

        if (\in_array($right->term, self::SUFFIXOID_HEADS, true) && $this->isLemma($word)) {
            return;
        }

        // 1) Direct split. If the left part is only valid as a plural (pannen, paarden) or ends in an -s that
        //    may well be the linking element (hands|pieren vs hand|spieren), it gets a penalty.
        if ($left->isValid && $right->isValid) {
            $looksLinked = !$this->isLemma($left->term)
                || (str_ends_with($left->term, 's') && $this->isLemma(mb_substr($left->term, 0, -1)));

            yield new BoundaryCandidate($left, $right, $looksLinked ? 1 : 0);

            // A direct split at this position wins over a linking element (arm|spier, not arm|s|pier)
            return;
        }

        $next = mb_substr($word, $boundaryContext->splitPos, 2);

        // 2) Combining form of a word that only exists as a plural: hersen|letsel -> hersenen, letsel
        if (
            !$left->isValid && $right->isValid && $left->length >= 5
            && !preg_match('/([bcdfghjklmnpqrstvwxz])\1$/', $left->term) && !\in_array($left->term, Dutch::PARTICLES, true)
            && $this->isLemma($left->term.'en')
        ) {
            yield new BoundaryCandidate($this->termPool->term($left->term.'en'), $right, 1);
        }

        // 3) -s-
        if ('s' === $next[0] && $this->isLemma($left->term) && !$this->isLemma($left->term.'s')) {
            $rightAfter = $this->termPool->term(mb_substr($word, $boundaryContext->splitPos + 1));
            if ($rightAfter->isValid) {
                yield new BoundaryCandidate($left, $rightAfter, 0);
            }
        }

        // 4) -en- (and -e- after a doubled consonant)
        foreach (['en' => 2, 'e' => 1] as $interfix => $length) {
            if (!str_starts_with($next, $interfix) || $this->isLemma($left->term.$interfix)) {
                continue;
            }

            $rightAfter = $this->termPool->term(mb_substr($word, $boundaryContext->splitPos + $length));
            if (!$rightAfter->isValid) {
                continue;
            }

            foreach ($this->linkingBases($left, 'en' === $interfix) as $base) {
                yield new BoundaryCandidate($base, $rightAfter, 0);
            }

            break;
        }

        // 5) -er- for kinderarts, eierdop, ...
        if ('er' === $next && \in_array($left->term, DutchSpelling::ER_PLURAL_WORDS, true)) {
            $rightAfter = $this->termPool->term(mb_substr($word, $boundaryContext->splitPos + 2));
            if ($rightAfter->isValid) {
                yield new BoundaryCandidate($left, $rightAfter, 0);
            }
        }
    }

    /**
     * @return list<Term>
     */
    private function linkingBases(Term $left, bool $allSpellingRules): array
    {
        if ($allSpellingRules && $this->isLemma($left->term)) {
            return [$left];
        }

        $bases = [];

        foreach (DutchSpelling::baseForms($left->term) as $baseForm) {
            // Before a bare -e- only the doubled consonant is undone (zonnebril), nothing else.
            if (!$allSpellingRules && mb_strlen($baseForm) !== mb_strlen($left->term) - 1) {
                continue;
            }

            if ($this->isLemma($baseForm)) {
                $bases[] = $this->termPool->term($baseForm);
            }
        }

        return $bases;
    }

    private function isLemma(string $term): bool
    {
        return $this->lemmaCache[$term] ??= $this->lemmaValidator->isValid($term);
    }
}
