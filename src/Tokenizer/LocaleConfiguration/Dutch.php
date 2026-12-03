<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration;

use Loupe\Matcher\Locale;
use Loupe\Matcher\Tokenizer\Decompounder\ConfigurationInterface;
use Loupe\Matcher\Tokenizer\Decompounder\TermValidator\DefaultTermValidator;
use Loupe\Matcher\Tokenizer\Decompounder\TermValidator\TermValidatorInterface;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchDecompounderConfiguration;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchPlurals;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchTermValidator;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchVariantExpander;
use Loupe\Matcher\Tokenizer\Token;

class Dutch extends AbstractPreconfiguredLocale
{
    public const MIN_DECOMPOSITION_TERM_LENGTH = 4;

    /**
     * Prepositions and particles behave like prefixes (voorbeeld, onderzoek, overleg, bijwerking).
     * Splitting them off gives far more noise than useful hits, so the builder leaves them out of the
     * dictionary, and their inflected forms (achteren) are not split either.
     */
    public const PARTICLES = [
        'aan',
        'achter',
        'af',
        'beneden',
        'bij',
        'door',
        'mede',
        'neer',
        'heen',
        'in',
        'langs',
        'mee',
        'met',
        'mis',
        'na',
        'naar',
        'naast',
        'om',
        'onder',
        'op',
        'over',
        'rond',
        'samen',
        'sinds',
        'tegen',
        'terug',
        'toe',
        'tot',
        'tussen',
        'uit',
        'van',
        'via',
        'voor',
        'voorbij',
        'weg',
        'zonder',
        'neder',
        'even',
        'ver',
        'verder',
    ];

    /**
     * Common short words that are frequent compound parts (body parts, everyday nouns, verb stems).
     */
    public const ALLOW_LIST = [
        'arm' => true,
        'bad' => true,
        'bal' => true,
        'bed' => true,
        'bus' => true,
        'dag' => true,
        'dak' => true,
        'dij' => true,
        'dop' => true,
        'eet' => true,
        'ei' => true,
        'gat' => true,
        'hek' => true,
        'ijs' => true,
        'jas' => true,
        'kat' => true,
        'kin' => true,
        'kip' => true,
        'kop' => true,
        'lig' => true,
        'lip' => true,
        'mat' => true,
        'mes' => true,
        'nek' => true,
        'oog' => true,
        'pad' => true,
        'pan' => true,
        'pot' => true,
        'rek' => true,
        'rit' => true,
        'rol' => true,
        'rug' => true,
        'tas' => true,
        'top' => true,
        'uur' => true,
        'val' => true,
        'was' => true,
        'wet' => true,
        'zak' => true,
        'zee' => true,
        'zit' => true,
        'zon' => true,
    ];

    private DutchVariantExpander|null $variantExpander = null;

    private TermValidatorInterface|null $lemmaValidator = null;

    /**
     * An inflected form of a listed word (schakelen, kinderen, aandachtspunten) is decomposed through that
     * word, so the inflection is not mistaken for a second word (scha|kelen, kin|deren). If the listed word
     * does not split (schakel, kind), nothing is split. When the word splits into listed words only, that
     * split is kept: thuiskomen gives thuis + komen rather than thuis + koom through the verb stem, while
     * pijnklachten still gives pijn + klacht (klachten is only accepted as a plural).
     *
     * The agent noun heuristic (boekhouder -> boekhoud) is only tried on the whole word when the word itself
     * does not split, so boekhouder gives boek + houder rather than boek + houd.
     */
    public function enhanceToken(Token $token): Token
    {
        $term = $token->getTerm();

        $variants = $this->decompoundThroughBase(DutchPlurals::singulars($term));

        if (null !== $variants && [] !== $variants) {
            $enhanced = parent::enhanceToken($token);

            if ($enhanced !== $token && $this->allListed($enhanced->getVariants())) {
                return $enhanced;
            }
        }

        if (null === $variants) {
            $enhanced = parent::enhanceToken($token);

            if ($enhanced !== $token) {
                return $enhanced;
            }

            $variants = $this->decompoundThroughBase(DutchVariantExpander::agentNounStems($term));
        }

        return null === $variants || [] === $variants ? $token : $token->withAddedVariants($variants);
    }

    public function getLocale(): Locale
    {
        return Locale::fromString('nl');
    }

    protected function getDecompounderConfiguration(): ConfigurationInterface
    {
        // Term pool validity also accepts regular plurals (oefeningen, klachten, ruggen)
        $termPool = $this->getTermPool(new DutchTermValidator($this->getLemmaValidator(), $this->getVariantExpander()));

        return new DutchDecompounderConfiguration($termPool, $this->getLemmaValidator(), self::MIN_DECOMPOSITION_TERM_LENGTH);
    }

    /**
     * Decomposes the first base that is a listed word (or particle). Returns null when none is.
     *
     * @param list<string> $bases
     *
     * @return array<string>|null
     */
    private function decompoundThroughBase(array $bases): array|null
    {
        foreach ($bases as $base) {
            if ($this->getLemmaValidator()->isValid($base) || \in_array($base, self::PARTICLES, true)) {
                return parent::enhanceToken(new Token(0, $base, 0, false, false))->getVariants();
            }
        }

        return null;
    }

    /**
     * @param array<string> $terms
     */
    private function allListed(array $terms): bool
    {
        foreach ($terms as $term) {
            if (!$this->getLemmaValidator()->isValid($term)) {
                return false;
            }
        }

        return true;
    }

    private function getLemmaValidator(): TermValidatorInterface
    {
        return $this->lemmaValidator ??= new DefaultTermValidator($this->getFastSetDictionary(), self::MIN_DECOMPOSITION_TERM_LENGTH, self::ALLOW_LIST);
    }

    private function getVariantExpander(): DutchVariantExpander
    {
        return $this->variantExpander ??= new DutchVariantExpander();
    }
}
