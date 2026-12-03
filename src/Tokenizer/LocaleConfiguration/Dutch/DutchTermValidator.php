<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

use Loupe\Matcher\Tokenizer\Decompounder\Dictionary\VariantExpanderInterface;
use Loupe\Matcher\Tokenizer\Decompounder\TermValidator\TermValidatorInterface;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

/**
 * A term is valid when it is a lemma, or a regular plural/infinitive of a lemma (oefeningen, ruggen, lopen).
 * The singular has to be a lemma under the same rules (minimum length or allow list), so short rare words
 * do not make random endings valid (boven is not the plural of "bof", achteren does not end in "eer").
 */
final class DutchTermValidator implements TermValidatorInterface
{
    public function __construct(
        private readonly TermValidatorInterface $lemmaValidator,
        private readonly VariantExpanderInterface $variantExpander,
    ) {
    }

    public function isValid(string $term): bool
    {
        // Particles are left out of the dictionary on purpose; they must not come back as a "plural" or
        // "agent noun" (achter -> acht)
        if (\in_array($term, Dutch::PARTICLES, true)) {
            return false;
        }

        if ($this->lemmaValidator->isValid($term)) {
            return true;
        }

        foreach ($this->variantExpander->expand($term) as $variant) {
            if ($this->lemmaValidator->isValid($variant)) {
                return true;
            }
        }

        return false;
    }
}
