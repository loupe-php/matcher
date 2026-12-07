<?php

declare(strict_types=1);

namespace Loupe\Matcher\Tokenizer\Decompounder\Dictionary;

use Toflar\FastSet\CacheDirectory;
use Toflar\FastSet\FastSet;

class FastSetDictionary implements DictionaryInterface
{
    public const DICTIONARY_FILE_NAME = 'dictionary.gz';

    private readonly FastSet $fastSet;

    /**
     * @param list<CacheDirectory> $cacheDirectories
     */
    public function __construct(string $dictionaryDirectory, array $cacheDirectories)
    {
        $source = $dictionaryDirectory.'/'.self::DICTIONARY_FILE_NAME;

        $this->fastSet = FastSet::fromSource($source, $cacheDirectories);
    }

    public function has(string $term): bool
    {
        return $this->fastSet->has($term);
    }
}
