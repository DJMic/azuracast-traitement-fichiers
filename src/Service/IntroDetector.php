<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use RuntimeException;

/**
 * Estimates where the instrumental intro of a song ends, i.e. where the voice starts.
 *
 * Same acoustic heuristic as MCast (backend/src/Service/Media/IntroDetectorService.php), applied
 * from the very beginning of the file (not from cue_in):
 *  - the first 45 s, restricted to the voice band (280-3400 Hz), at 16 kHz;
 *  - 0.25 s windows: RMS of the centre ("mid", where the lead voice usually is), RMS of the sides
 *    ("side", where wide instruments are) and zero-crossing rate of the centre;
 *  - a "probable voice" score per window, a threshold drawn from the track itself, and the voice
 *    starts at the first run of 4 windows (1 s) above it.
 * The measures are made by FFmpeg itself (filters pan + astats), not sample by sample in a script.
 *
 * It is an estimate: a solo instrument mixed in the centre (sax, guitar, synth) can pass for a voice.
 */
final class IntroDetector
{
    public const float ANALYSED_SECONDS = 45.0;
    public const float WINDOW = 0.25;

    /** Files shorter than this (jingles, sweepers) get no intro detection. */
    public const float MIN_DURATION = 60.0;

    private const int RATE = 16000;
    private const int TIMEOUT = 120;

    private ?string $ffmpeg = null;
    private ?array $niceWrapper = null;

    /**
     * Time (seconds from the start of the file) where the voice starts, or null when no voice was
     * found in the first 45 s (instrumental track, very long intro, very quiet file).
     */
    public function detect(string $file): ?float
    {
        $filter = implode(',', [
            // Same time base as the other measures: counted from the first decoded sample.
            'asetpts=N/SR/TB',
            sprintf('atrim=end=%.1F', self::ANALYSED_SECONDS),
            'aformat=channel_layouts=stereo', // mono: same signal on both sides (side = 0), as MCast
            'highpass=f=280',
            'lowpass=f=3400',
            'aresample=' . self::RATE,
            'pan=stereo|c0=0.5*c0+0.5*c1|c1=0.5*c0-0.5*c1', // channel 1 = mid, channel 2 = side
            sprintf('asetnsamples=n=%d:p=0', (int)(self::RATE * self::WINDOW)),
            'astats=metadata=1:reset=1:measure_perchannel=RMS_level+Zero_crossings_rate:measure_overall=none',
            'ametadata=mode=print:file=-',
        ]);
        $result = Shell::run([
            ...$this->wrapper(),
            $this->ffmpeg(),
            '-nostdin', '-hide_banner', '-v', 'error', '-threads', '1',
            '-i', $file,
            '-map', '0:a:0', '-vn',
            '-af', $filter,
            '-f', 'null', '-',
        ], self::TIMEOUT);
        if ($result['code'] !== 0) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $result['err']) ?: [])));
            throw new RuntimeException('FFmpeg n\'a pas pu lire le fichier : ' . ($lines === [] ? 'erreur inconnue' : end($lines)));
        }

        return self::onset(self::parseWindows($result['out']));
    }

    /**
     * Parses FFmpeg's astats output: one entry per 0.25 s window.
     *
     * @return list<array{mid: float, side: float, zcr: float}>
     */
    public static function parseWindows(string $output): array
    {
        $windows = [];
        $current = -1;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, 'frame:')) {
                $windows[] = ['mid' => 0.0, 'side' => 0.0, 'zcr' => 0.0, 'complete' => false];
                $current++;
                continue;
            }
            if ($current < 0 || !str_starts_with($line, 'lavfi.astats.')) {
                continue;
            }
            [$key, $value] = array_pad(explode('=', substr($line, 13), 2), 2, '');
            $value = trim($value);
            match ($key) {
                '1.RMS_level' => $windows[$current]['mid'] = self::linear($value),
                '2.RMS_level' => $windows[$current]['side'] = self::linear($value),
                '1.Zero_crossings_rate' => $windows[$current]['zcr'] = is_numeric($value) ? (float)$value : 0.0,
                default => null,
            };
            if ($key === '1.RMS_level') {
                $windows[$current]['complete'] = true;
            }
        }

        // The last window can be shorter than 0.25 s: dropped, as MCast does.
        $windows = array_values(array_filter($windows, static fn(array $w): bool => $w['complete']));
        if ($windows !== [] && count($windows) * self::WINDOW > self::ANALYSED_SECONDS - 0.01) {
            $windows = array_slice($windows, 0, (int)floor(self::ANALYSED_SECONDS / self::WINDOW));
        }

        return array_map(
            static fn(array $w): array => ['mid' => $w['mid'], 'side' => $w['side'], 'zcr' => $w['zcr']],
            $windows
        );
    }

    /**
     * The heuristic itself (no I/O), as in MCast, without its safety margin and rounding.
     *
     * @param list<array{mid: float, side: float, zcr: float}> $windows
     *
     * @return ?float Start of the voice in seconds, or null if none.
     */
    public static function onset(array $windows): ?float
    {
        $count = count($windows);
        if ($count < 8) {
            throw new RuntimeException('Fichier trop court pour détecter une intro.');
        }

        $peak = max(array_column($windows, 'mid'));
        if ($peak < 0.01) {
            return null; // almost nothing in the voice band
        }

        // Start of the sound: first window above 6 % of the peak.
        $audioStart = 0;
        foreach ($windows as $i => $window) {
            if ($window['mid'] >= $peak * 0.06) {
                $audioStart = $i;
                break;
            }
        }

        // "Probable voice" score: level of the centre, weighted by how much the centre dominates
        // the sides and by a zero-crossing rate typical of a voice.
        $scores = [];
        foreach ($windows as $window) {
            $centre = $window['mid'] / ($window['mid'] + $window['side'] + 1e-6);
            $zcrWeight = $window['zcr'] >= 0.04 && $window['zcr'] <= 0.28 ? 1.0 : 0.45;
            $scores[] = ($window['mid'] / $peak) * (0.5 + 0.5 * $centre) * $zcrWeight;
        }

        // Baseline: median score of the first 1.5 s of sound.
        $base = array_slice($scores, $audioStart, min($count, $audioStart + 6) - $audioStart);
        sort($base);
        $baseline = $base === [] ? 0.0 : $base[intdiv(count($base), 2)];

        $rest = array_slice($scores, $audioStart);
        sort($rest);
        $p75 = $rest === [] ? 0.35 : $rest[(int)(count($rest) * 0.75)];
        $threshold = max(0.28, min(0.55, max($p75 * 0.72, $baseline * 1.45)));

        // Voice right from the start of the sound: no intro.
        if ($baseline >= max(0.42, $p75 * 0.85)) {
            return $audioStart * self::WINDOW;
        }

        // First run of 4 windows (1 s) above the threshold.
        $run = 0;
        for ($i = $audioStart; $i < $count; $i++) {
            if ($scores[$i] >= $threshold) {
                $run++;
                if ($run >= 4) {
                    return ($i - 3) * self::WINDOW;
                }
            } else {
                $run = 0;
            }
        }

        return null;
    }

    /**
     * Value written in "intro_end": the start of the voice minus the safety margin, rounded down to
     * 0.1 s like the other values, and never before cue_in (no intro: intro_end = cue_in).
     */
    public static function introEnd(float $onset, float $margin, float $cueIn): float
    {
        $end = floor(($onset - $margin) * 10 + 1e-6) / 10;

        return round(max($cueIn, $end, 0.0), 1);
    }

    private static function linear(string $db): float
    {
        if (!is_numeric($db)) {
            return 0.0; // "-inf": silence
        }

        return 10 ** ((float)$db / 20);
    }

    private function ffmpeg(): string
    {
        return $this->ffmpeg ??= Shell::which('ffmpeg') ?? throw new RuntimeException('ffmpeg est introuvable.');
    }

    /** @return string[] Low CPU and disk priority, as for the cue analysis. */
    private function wrapper(): array
    {
        if ($this->niceWrapper === null) {
            $this->niceWrapper = [];
            foreach ([['ionice', '-c', '2', '-n', '7'], ['nice', '-n', '15']] as $candidate) {
                $args = $candidate;
                $path = Shell::which(array_shift($args));
                if ($path !== null && Shell::run([$path, ...$args, 'true'], 10)['code'] === 0) {
                    $this->niceWrapper = [...$this->niceWrapper, $path, ...$args];
                }
            }
        }

        return $this->niceWrapper;
    }
}
