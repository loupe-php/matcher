<?php

declare(strict_types=1);

namespace Loupe\Matcher\Formatting;

use Loupe\Matcher\Tokenizer\MatchSpan;
use Loupe\Matcher\Tokenizer\Span;

/**
 * Window Planner.
 *
 * Plans which regions ("windows") of a source text to keep around match spans.
 * Uses a sliding-window greedy algorithm for cropping:
 *  1. Generate candidate windows at each match position (start-aligned + centered)
 *  2. Score each candidate by query coverage [distinct_terms, total_matches, -length]
 *  3. Select the best non-overlapping subset via greedy selection
 *
 * Each crop window is bounded to cropLength (plus minor word-boundary snapping),
 * ensuring predictable output: total <= maxFragments × cropLength + markers.
 *
 * For truncation, picks a single window centered on the densest match cluster.
 */
class WindowPlanner
{
    private const CROP_BOUNDARY_CHARS = [' ', "\r", "\n", "\t", ','];

    private const TRUNCATION_BOUNDARY_CHARS = [' ', "\t", "\n", "\r"];

    /**
     * Plan a sequence of context windows for cropping.
     * Each window is bounded to cropLength (before word-boundary snapping).
     * Selection is greedy and non-overlapping:
     *  - prioritizeMatches=true: pick best-scoring windows first, return in document order
     *  - prioritizeMatches=false: pick windows in document order (first-come-first-served).
     *
     * @param array<MatchSpan> $matchSpans
     *
     * @return array<Span>
     */
    public function planCropWindows(string $text, array $matchSpans, int $cropLength, int $maxFragments = -1, bool $prioritizeMatches = false): array
    {
        if ($cropLength <= 0 || '' === $text || [] === $matchSpans) {
            return [];
        }

        $candidates = $this->generateCandidateWindows($text, $matchSpans, $cropLength);

        return $this->selectNonOverlapping($candidates, $matchSpans, $maxFragments, $prioritizeMatches);
    }

    /**
     * Plan a single window of the requested length centered on the densest match cluster.
     * Returns null if no viable window can be placed (caller should fall back to head truncation).
     *
     * @param array<MatchSpan> $matchSpans
     */
    public function planTruncationWindow(string $text, array $matchSpans, int $windowLength): Span|null
    {
        if ($windowLength <= 0 || '' === $text || [] === $matchSpans) {
            return null;
        }

        $textLength = mb_strlen($text, 'UTF-8');
        if ($textLength <= $windowLength) {
            return new Span(0, $textLength);
        }

        $candidateStarts = [];

        foreach ($matchSpans as $matchSpan) {
            $spanStart = $matchSpan->getStartPosition();
            $spanLength = $matchSpan->getLength();

            $candidateStarts[] = $spanStart;
            $candidateStarts[] = $spanStart - (int) floor(($windowLength - $spanLength) / 2);
        }

        $bestScore = null;
        $bestStart = 0;

        foreach ($candidateStarts as $rawStart) {
            $start = max(0, min($rawStart, $textLength - $windowLength));
            $end = $start + $windowLength;
            $window = new Span($start, $end);
            $score = $this->scoreWindow($window, $matchSpans);
            if (null === $bestScore || $score > $bestScore) {
                $bestScore = $score;
                $bestStart = $start;
            }
        }

        $start = $bestStart;
        $end = min($textLength, $start + $windowLength);

        if ($start > 0) {
            $start = $this->snapStartForwardToWhitespace($text, $start);
        }
        if ($end < $textLength) {
            $end = $this->snapEndBackwardToWhitespace($text, $end);
        }

        if ($start >= $end) {
            return null;
        }

        return new Span($start, $end);
    }

    /**
     * @return list<int>|null
     */
    private function cropBoundaries(string $text): array|null
    {
        $segments = preg_split('~['.implode('', self::CROP_BOUNDARY_CHARS).']~u', $text);
        if (false === $segments) {
            return null;
        }

        // Every segment before the last is followed by one boundary character.
        array_pop($segments);

        $positions = [];
        $offset = 0;

        foreach ($segments as $segment) {
            $offset += mb_strlen($segment, 'UTF-8');
            $positions[] = $offset++;
        }

        return $positions;
    }

    /**
     * @param list<int> $boundaries
     */
    private function closestCropBoundary(array $boundaries, int $position, int $textLength, bool $forward): int
    {
        $limit = $forward ? $position : $position + 1;
        $low = 0;
        $high = \count($boundaries);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($boundaries[$middle] < $limit) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        if ($forward) {
            return $boundaries[$low] ?? $textLength;
        }

        return isset($boundaries[$low - 1]) ? $boundaries[$low - 1] + 1 : 0;
    }

    private function closestCropBoundaryInText(string $text, int $position, int $textLength, bool $forward): int
    {
        $boundaries = [];

        foreach (self::CROP_BOUNDARY_CHARS as $char) {
            if ($forward) {
                $boundary = mb_strpos($text, $char, $position, 'UTF-8');
                if (false !== $boundary) {
                    $boundaries[] = $boundary;
                }
            } else {
                $boundary = mb_strrpos($text, $char, -($textLength - $position), 'UTF-8');
                if (false !== $boundary) {
                    $boundaries[] = $boundary + 1;
                }
            }
        }

        if (empty($boundaries)) {
            // No word boundary found — snap to text edge rather than cutting mid-word
            return $forward ? $textLength : 0;
        }

        return $forward ? min($boundaries) : max($boundaries);
    }

    /**
     * Generate candidate windows at each match span position.
     * Two candidates per span: centered on the span, and start-aligned at the span.
     * All candidates are bounded to windowLength and snapped to word boundaries.
     *
     * @param array<MatchSpan> $matchSpans
     *
     * @return array<Span>
     */
    private function generateCandidateWindows(string $text, array $matchSpans, int $windowLength): array
    {
        $textLength = mb_strlen($text, 'UTF-8');

        if ($textLength <= $windowLength) {
            return [new Span(0, $textLength)];
        }

        $positions = [];

        foreach ($matchSpans as $span) {
            // Centered: window centered on the match span
            $positions[] = $span->getStartPosition() - (int) floor(($windowLength - $span->getLength()) / 2);

            // Start-aligned: window starts at the match span
            $positions[] = $span->getStartPosition();
        }

        $boundaries = $this->cropBoundaries($text);
        $seen = [];
        $windows = [];

        foreach ($positions as $rawPos) {
            $start = max(0, min($rawPos, $textLength - $windowLength));
            $end = min($textLength, $start + $windowLength);

            if ($start > 0) {
                $start = null === $boundaries
                    ? $this->closestCropBoundaryInText($text, $start, $textLength, false)
                    : $this->closestCropBoundary($boundaries, $start, $textLength, false);
            }
            if ($end < $textLength) {
                $end = null === $boundaries
                    ? $this->closestCropBoundaryInText($text, $end, $textLength, true)
                    : $this->closestCropBoundary($boundaries, $end, $textLength, true);
            }

            if ($start >= $end) {
                continue;
            }

            $key = $start.':'.$end;
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $windows[] = new Span($start, $end);
        }

        return $windows;
    }

    /**
     * Score a candidate window against the match spans.
     * Larger tuple = better window: [distinct query terms, total matched tokens, -length, centering].
     *
     * @param array<MatchSpan> $matchSpans
     *
     * @return array{int, int, int, int}
     */
    private function scoreWindow(Span $window, array $matchSpans): array
    {
        $distinct = [];
        $total = 0;
        $firstMatch = null;
        $lastMatch = null;

        foreach ($matchSpans as $matchSpan) {
            if (
                $matchSpan->getStartPosition() < $window->getStartPosition()
                || $matchSpan->getEndPosition() > $window->getEndPosition()
            ) {
                continue;
            }

            if (null === $firstMatch || $matchSpan->getStartPosition() < $firstMatch) {
                $firstMatch = $matchSpan->getStartPosition();
            }
            if (null === $lastMatch || $matchSpan->getEndPosition() > $lastMatch) {
                $lastMatch = $matchSpan->getEndPosition();
            }

            foreach ($matchSpan->getTerms() as $term) {
                $distinct[$term] = true;
                ++$total;
            }
        }

        $centering = null === $firstMatch
            ? 0
            : min($firstMatch - $window->getStartPosition(), $window->getEndPosition() - $lastMatch);

        return [\count($distinct), $total, -$window->getLength(), $centering];
    }

    /**
     * Score and select non-overlapping windows via greedy selection.
     * With prioritization: pick best-scoring first. Without: pick in document order.
     * Always returns results in document order.
     *
     * @param array<Span>      $candidates
     * @param array<MatchSpan> $matchSpans
     *
     * @return array<Span>
     */
    private function selectNonOverlapping(array $candidates, array $matchSpans, int $maxFragments, bool $prioritizeMatches): array
    {
        $scored = [];

        foreach ($candidates as $window) {
            $scored[] = [
                'window' => $window,
                'score' => $prioritizeMatches ? $this->scoreWindow($window, $matchSpans) : [],
            ];
        }

        if ($prioritizeMatches) {
            // Best score first, then best centering, then earliest position
            usort(
                $scored,
                static function ($a, $b) {
                    $cmp = $b['score'] <=> $a['score'];
                    if (0 !== $cmp) {
                        return $cmp;
                    }

                    return $a['window']->getStartPosition() <=> $b['window']->getStartPosition();
                },
            );
        } else {
            // Document order (first-come-first-served)
            usort($scored, static fn ($a, $b) => $a['window']->getStartPosition() <=> $b['window']->getStartPosition());
        }

        $selected = [];

        foreach ($scored as $entry) {
            if ($maxFragments >= 0 && \count($selected) >= $maxFragments) {
                break;
            }

            $candidate = $entry['window'];
            $overlaps = false;

            foreach ($selected as $existing) {
                if (
                    $candidate->getStartPosition() < $existing->getEndPosition()
                    && $existing->getStartPosition() < $candidate->getEndPosition()
                ) {
                    $overlaps = true;
                    break;
                }
            }

            if (!$overlaps) {
                $selected[] = $candidate;
            }
        }

        usort($selected, static fn ($a, $b) => $a->getStartPosition() <=> $b->getStartPosition());

        return $selected;
    }

    private function snapEndBackwardToWhitespace(string $text, int $position): int
    {
        while ($position > 0) {
            $char = mb_substr($text, $position, 1, 'UTF-8');
            if (\in_array($char, self::TRUNCATION_BOUNDARY_CHARS, true)) {
                return $position;
            }
            --$position;
        }

        return $position;
    }

    private function snapStartForwardToWhitespace(string $text, int $position): int
    {
        $length = mb_strlen($text, 'UTF-8');

        while ($position < $length) {
            $char = mb_substr($text, $position, 1, 'UTF-8');
            if (\in_array($char, self::TRUNCATION_BOUNDARY_CHARS, true)) {
                return $position + 1;
            }
            ++$position;
        }

        return $position;
    }
}
