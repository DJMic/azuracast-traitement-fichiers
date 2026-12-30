<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

/**
 * End of the intro ("intro_end"): the moment the singer starts singing, taken from LRCLIB's
 * synchronized lyrics (see Lrclib), minus a margin.
 *
 * No audio analysis: the acoustic heuristics tried (MCast's and improved versions) were wrong by
 * up to 40 s on real songs. Isolating the voice works, but needs a separate container: see
 * docs/isolement-de-la-voix.md.
 */
final class Intro
{
    /** Files shorter than this (jingles, sweepers) are not looked up. */
    public const float MIN_DURATION = 60.0;

    /**
     * Value written in "intro_end": the start of the singing minus the margin, rounded down to 0.1 s
     * like the other values, and never before cue_in (singing right away: intro_end = cue_in).
     */
    public static function end(float $singingStart, float $margin, float $cueIn): float
    {
        $end = floor(($singingStart - $margin) * 10 + 1e-6) / 10;

        return round(max($cueIn, $end, 0.0), 1);
    }
}
