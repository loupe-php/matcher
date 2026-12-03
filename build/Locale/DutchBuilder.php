<?php

declare(strict_types=1);

namespace Loupe\Matcher\Build\Locale;

use Loupe\Matcher\Build\DictionaryBuilder\AbstractFastSetDictionaryBuilder;
use Loupe\Matcher\Locale;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchPlurals;
use Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch\DutchSpelling;
use Loupe\Matcher\Tokenizer\Normalizer\Normalizer;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Builds the Dutch dictionary from the OpenTaal word list (https://github.com/OpenTaal/opentaal-wordlist),
 * used under the Revised BSD License. Kaikki/Wiktionary is deliberately not used for Dutch (CC BY-SA).
 *
 * OpenTaal has no part-of-speech or frequency data for its ~200k approved base words, but it ships
 * experimental lists with noun plurals, verb infinitives and adjectives. We use:
 *  - approved base words (lower case only, so proper names are skipped)
 *  - the plural list, to take plurals out again (DutchPlurals accepts them at runtime)
 *  - verb stems derived from the infinitives (loop-, zit-, oefen-, beweeg-), because Dutch builds many
 *    compounds from a verb stem (looprek, zithouding, oefenschema) and the list has no stems
 *  - the adjective list, to take out inflected adjectives (beste) and -s adjectives (stads)
 * and we remove particles (Dutch::PARTICLES), suffix-like words and short words that are hardly ever part
 * of another compound in the list, which otherwise split derived words. The "alleen-bijwoorden" list is not
 * used as an exclusion list: it contains good compound parts (thuis, midden, zondag, zeer).
 */
class DutchBuilder extends AbstractFastSetDictionaryBuilder
{
    /**
     * Pinned commit so builds are reproducible (OpenTaal 2.20.23).
     */
    private const OPENTAAL_COMMIT = 'b250510dda431785f962019167d1415198ff3905';

    private const RARE_TERM_MAX_LENGTH = 5;

    private const RARE_TERM_MAX_USES = 2;

    private const OPENTAAL_FILES = [
        'base' => 'elements/basiswoorden-gekeurd.txt',
        'infinitives' => 'experimenteel/werkwoorden-infinitief.txt',
        'plurals' => 'experimenteel/nouns-meervouden.txt',
        'adjectives' => 'experimenteel/adjectieven-en-bijwoorden.txt',
    ];

    /**
     * Words that are (also) a derivational suffix, so they would split derived words
     * (gevaar|lijk, gezond|heid, regel|matig, vriend|schap).
     */
    private const SUFFIX_LIKE = [
        'lijk', 'heid', 'schap', 'baar', 'zaam', 'ling', 'achtig', 'matig', 'tje', 'loos', 'dom',
        'aard', // stand|aard, laf|aard
        'heden', // plural of -heid: benodigd|heden
        'wicht', // even|wicht, ge|wicht: only exists as a word for "small child"
    ];

    /**
     * Rare or archaic words that produce false splits in common words.
     */
    private const DISALLOW_LIST = [
        'ende', // archaic "and": volg|ende
        'king', // English loan word: strek|king, rek|king
        'vers', // the prefix ver- before an s: vers|chil, vers|turen
        'verst', // verst|uur
        'gesp', // the prefix ge- before sp: gesp|roken, gesp|rek
        'ging', // past tense of gaan: lig|ging, verlen|ging
        'pels', // fur, rare: drup|pels
    ];

    public function getLocale(): Locale
    {
        return Locale::fromString('nl');
    }

    /**
     * @return array<string>
     */
    protected function doBuildTerms(SymfonyStyle $io): array
    {
        $files = $this->fetchSourceFiles($io);
        $normalizer = new Normalizer();
        $exclude = array_flip(array_merge(Dutch::PARTICLES, self::SUFFIX_LIKE, self::DISALLOW_LIST));

        // The approved base words still contain plurals (pannen, ruggen, boeken); removePlurals() takes them out.
        $plurals = [];

        foreach ($this->readLines($files['plurals']) as $word) {
            $plurals[] = $normalizer->normalize($word);
        }

        // Inflected adjectives (beste, grote) and -s adjectives of a noun (stads, dorps) are not compound parts
        // themselves; the noun with a linking -s- is (stad|s|bus).
        $adjectives = [];

        foreach ($this->readLines($files['adjectives']) as $word) {
            $adjectives[$normalizer->normalize($word)] = true;
        }

        $raw = [];

        foreach ($this->readLines($files['base']) as $word) {
            $raw[] = $word;
        }

        foreach ($this->readLines($files['infinitives']) as $infinitive) {
            foreach (self::verbStems($infinitive) as $stem) {
                $raw[] = $stem;
            }
        }

        $terms = [];

        foreach ($raw as $word) {
            // Lower case letters only: skips proper names (Jansen, Amsterdam), abbreviations, multi-word
            // entries and anything with digits, hyphens or apostrophes.
            if (!preg_match('/^[a-zäëïöüáéíóúàèâêîôûç]+$/u', $word)) {
                continue;
            }

            $term = $normalizer->normalize($word);

            if (\strlen($term) < Dutch::MIN_DECOMPOSITION_TERM_LENGTH || isset($exclude[$term])) {
                continue;
            }

            $terms[$term] = true;
        }

        foreach (array_keys($terms) as $term) {
            $term = (string) $term;

            // Pronominal adverbs (erover, daarin, hieraan, waarop) split words like acht|erover
            if (preg_match('/^(er|daar|hier|waar)(.+)$/', $term, $m) && \in_array($m[2], Dutch::PARTICLES, true)) {
                unset($terms[$term]);

                continue;
            }

            $isInflectedAdjective = str_ends_with($term, 'e') && isset($adjectives[substr($term, 0, -1)]);
            $isNounSAdjective = str_ends_with($term, 's') && isset($adjectives[$term], $terms[substr($term, 0, -1)]);

            if ($isInflectedAdjective || $isNounSAdjective) {
                unset($terms[$term]);
            }
        }

        $terms = $this->removeRareShortTerms($io, $terms);
        $terms = $this->removePlurals($terms, $plurals);

        $io->info(\sprintf('%d Dutch terms collected.', \count($terms)));

        return array_keys($terms);
    }

    /**
     * Takes the plurals out of the word list (pannen, ruggen, boeken): DutchPlurals accepts them at runtime as
     * "singular + en/s", and the decompounder can then tell a real word ending in -en (regen|jas) from a plural
     * (pannen|koek -> pan). This runs after every other filter, so a plural is only removed when its singular
     * is still in the final dictionary (or the allow list); homographs like kussen (plural of the short "kus",
     * but also "cushion") stay. Only the plural rules are used, not the agent noun heuristic.
     *
     * A singular can itself be a plural (keten, plural of keet), so a plural is only removed when one of its
     * singulars survives the whole pass: keten goes, ketenen stays.
     *
     * @param array<string, true> $terms
     * @param list<string>        $plurals
     *
     * @return array<string, true>
     */
    private function removePlurals(array $terms, array $plurals): array
    {
        // plural => its singulars that are in the word list
        $candidates = [];

        foreach ($plurals as $plural) {
            $singulars = array_filter(
                DutchPlurals::singulars($plural),
                static fn (string $singular): bool => $singular !== $plural && (isset($terms[$singular]) || isset(Dutch::ALLOW_LIST[$singular])),
            );

            if ([] !== $singulars) {
                $candidates[$plural] = $singulars;
            }
        }

        // Keep plurals whose singulars would all be removed as well, until nothing changes
        do {
            $changed = false;

            foreach ($candidates as $plural => $singulars) {
                if ([] === array_filter($singulars, static fn (string $singular): bool => !isset($candidates[$singular]))) {
                    unset($candidates[$plural]);

                    $changed = true;
                }
            }
        } while ($changed);

        return array_diff_key($terms, $candidates);
    }

    /**
     * Derives the stem(s) of a Dutch verb from its infinitive (lopen -> loop, zitten -> zit,
     * leven -> leef, reizen -> reis, oefenen -> oefen). Where the stress cannot be known
     * (parkeren -> parkeer, veranderen -> verander), both forms are returned.
     *
     * @return list<string>
     */
    public static function verbStems(string $infinitive): array
    {
        if (!str_ends_with($infinitive, 'en') || mb_strlen($infinitive) < 4) {
            return [];
        }

        $stem = mb_substr($infinitive, 0, -2);
        $stems = [];

        // zitten -> zit, slikken -> slik
        if (preg_match('/([bcdfghjklmnpqrstvwxz])\1$/u', $stem)) {
            return [mb_substr($stem, 0, -1)];
        }

        // leven -> lev -> leef, reizen -> reiz -> reis
        $devoiced = (string) preg_replace(['/v$/u', '/z$/u'], ['f', 's'], $stem);

        // lopen -> loop, bewegen -> beweeg: a single a/e/o/u before the last consonant was a long vowel
        if (preg_match('/(^|[^aeiouy])([aeou])([bcdfghjklmnpqrstvwxz])$/u', $devoiced, $m)) {
            $lengthened = mb_substr($devoiced, 0, -2).$m[2].$m[2].$m[3];

            // An unstressed schwa syllable (oefen-, wandel-, luister-) is not lengthened; we cannot know the
            // stress, so for e + l/r/n/m we keep both forms.
            if ('e' === $m[2] && \in_array($m[3], ['l', 'r', 'n', 'm'], true) && mb_strlen($devoiced) > 3) {
                $stems[] = $devoiced;
            }

            $stems[] = $lengthened;

            return $stems;
        }

        return [$devoiced];
    }

    /**
     * OpenTaal has no frequency data. As a proxy we count how often a term is a part of other compounds in
     * the word list itself (one split per compound: the one with the longest head). Short terms that (almost) never are, are mostly rare or archaic words that only
     * cause false splits (prak|tijk, drup|pels), so they are removed.
     *
     * @param array<string, true> $terms
     *
     * @return array<string, true>
     */
    private function removeRareShortTerms(SymfonyStyle $io, array $terms): array
    {
        $known = $terms + Dutch::ALLOW_LIST;
        $uses = [];

        foreach ($terms as $word => $_) {
            $word = (string) $word;
            $length = \strlen($word);

            for ($i = 2; $i <= $length - 3; ++$i) {
                $left = substr($word, 0, $i);
                $right = substr($word, $i);
                $lefts = isset($known[$left]) ? [$left] : [];

                // ruggen|graat, pannen|koek: the plural spelling before -en- is undone
                if ([] === $lefts && str_starts_with($right, 'en')) {
                    $lefts = array_filter(DutchSpelling::baseForms($left), static fn (string $base): bool => isset($known[$base]));
                }

                if ([] === $lefts) {
                    continue;
                }

                foreach ([$right, 's' === $right[0] ? substr($right, 1) : '', str_starts_with($right, 'en') ? substr($right, 2) : ''] as $candidate) {
                    if ('' !== $candidate && isset($known[$candidate])) {
                        foreach ($lefts as $l) {
                            $uses[$l] = ($uses[$l] ?? 0) + 1;
                        }

                        $uses[$candidate] = ($uses[$candidate] ?? 0) + 1;

                        // Only the split with the longest head counts: in waterbedrijf the head is bedrijf,
                        // not rijf. Otherwise every compound with "bedrijf" would make "rijf" look productive.
                        continue 3;
                    }
                }
            }
        }

        $removed = 0;

        foreach ($terms as $word => $_) {
            if (\strlen((string) $word) <= self::RARE_TERM_MAX_LENGTH && ($uses[$word] ?? 0) <= self::RARE_TERM_MAX_USES) {
                unset($terms[$word]);
                ++$removed;
            }
        }

        $io->info(\sprintf('Removed %d short terms that are rarely part of a compound.', $removed));

        return $terms;
    }

    /**
     * @return array<string, string> file key => local path
     */
    private function fetchSourceFiles(SymfonyStyle $io): array
    {
        $filesystem = new Filesystem();
        $client = HttpClient::create();
        $paths = [];

        foreach (self::OPENTAAL_FILES as $key => $file) {
            $localPath = __DIR__.'/../../var/opentaal_'.self::OPENTAAL_COMMIT.'/'.$file;

            if (!$filesystem->exists($localPath)) {
                $io->info(\sprintf('Downloading OpenTaal %s.', $file));
                $url = \sprintf('https://raw.githubusercontent.com/OpenTaal/opentaal-wordlist/%s/%s', self::OPENTAAL_COMMIT, $file);
                $filesystem->dumpFile($localPath, $client->request('GET', $url)->getContent());
            }

            $paths[$key] = $localPath;
        }

        return $paths;
    }

    /**
     * @return \Generator<string>
     */
    private function readLines(string $path): \Generator
    {
        $handle = fopen($path, 'r');
        if (false === $handle) {
            throw new \RuntimeException(\sprintf('Unable to open %s', $path));
        }

        while (false !== ($line = fgets($handle))) {
            $line = trim($line);
            if ('' !== $line) {
                yield $line;
            }
        }

        fclose($handle);
    }
}
