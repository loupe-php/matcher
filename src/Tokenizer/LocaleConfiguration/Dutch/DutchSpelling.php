<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\LocaleConfiguration\Dutch;

/**
 * Undoes the spelling changes Dutch makes before an -e(n) ending (plural or linking element):
 * pann(en) -> pan, huiz(en) -> huis, briev(en) -> brief, og(en) -> oog.
 */
final class DutchSpelling
{
    /**
     * The closed class of words with an -eren plural, which also links with -er- (kinderarts, eierdop).
     */
    public const ER_PLURAL_WORDS = ['kind', 'ei', 'lam', 'kalf', 'rund', 'lied', 'blad', 'volk', 'hoen'];

    /**
     * @return list<string>
     */
    public static function baseForms(string $stem): array
    {
        if (mb_strlen($stem) < 2) {
            return [];
        }

        // pann -> pan, rugg -> rug, kipp -> kip
        if (preg_match('/([bdfgklmnprst])\1$/u', $stem)) {
            return [mb_substr($stem, 0, -1)];
        }

        $forms = [];

        // huiz -> huis, briev -> brief
        $devoiced = (string) preg_replace(['/z$/u', '/v$/u'], ['s', 'f'], $stem);
        if ($devoiced !== $stem) {
            $forms[] = $devoiced;
        }

        // og -> oog, ben -> been, bot -> boot
        if (preg_match('/(^|[^aeiouy])([aeou])([bcdfgklmnprstvz])$/u', $devoiced, $m)) {
            $forms[] = mb_substr($devoiced, 0, -2).$m[2].$m[2].$m[3];
        }

        return $forms;
    }
}
