<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use RuntimeException;

/**
 * Computes the cue points and the gain of one audio file.
 *
 * Port of Liquidsoap's internal AutoCue (autocue.internal.implementation in
 * src/libs/autocue.liq), with the choices made for this plugin:
 *  - EBU R128 loudness measured by FFmpeg every 100 ms (same filter as Liquidsoap);
 *  - thresholds relative to the integrated loudness of the track;
 *  - precise cue_in: where the sound crosses the threshold, to 10 ms (second pass on 10 ms
 *    blocks), without Liquidsoap's 0.1 s margin, 0.2 s fade-in and "ignore super short cue in"
 *    rule (fade_in = 0);
 *  - no "sustained ending" detection;
 *  - no fade at all when no crossfade point is found (Liquidsoap would fade over the whole
 *    track and keep only max_overlap seconds);
 *  - amplify = -14 LUFS - integrated loudness, rounded to 0.1 dB;
 *  - every value with one decimal (see toValues()).
 */
final class Analyzer
{
    private const int FFMPEG_TIMEOUT = 300;

    /** Start time of the first 100 ms frame whose 400 ms loudness window is complete. */
    private const float FIRST_FULL_WINDOW = 0.29;

    /** First pass: one value every 100 ms over a 400 ms window (EBU R128 momentary loudness). */
    private const float FRAME = 0.1;
    private const float WINDOW = 0.4;

    /** Precise cue_in: 10 ms blocks, at 48 kHz (the rate of the K-weighting coefficients below). */
    private const float BLOCK = 0.01;
    private const int RATE = 48000;

    /** Up to this point, the precise cue_in scans the file from its very beginning. */
    private const float FULL_SCAN_LIMIT = 30.0;

    /** K-weighting at 48 kHz (ITU-R BS.1770): b0, b1, b2, a1, a2 of each stage. */
    private const array SHELF = [1.53512485958697, -2.69169618940638, 1.19839281085285, -1.69065929318241, 0.73248077421585];
    private const array HIGH_PASS = [1.0, -2.0, 1.0, -1.99004745483398, 0.99007225036621];

    private ?string $ffmpeg = null;
    private ?string $ffprobe = null;
    private ?array $niceWrapper = null;

    /**
     * @return array{values: array<string, float>, lufs: float, duration: float, cross_found: bool}
     */
    public function analyse(string $file, array $settings, float $maxOverlap, ?float $knownLength = null): array
    {
        $duration = $this->duration($file) ?? $knownLength;
        if ($duration === null || $duration <= 0.0) {
            throw new RuntimeException('Durée du fichier illisible.');
        }

        $result = Shell::run([
            ...$this->wrapper(),
            $this->ffmpeg(),
            '-nostdin', '-hide_banner', '-v', 'error', '-threads', '1',
            '-i', $file,
            '-map', '0:a:0', '-vn',
            '-af', 'ebur128=metadata=1,asetpts=N/SR/TB,ametadata=mode=print:file=-',
            '-f', 'null', '-',
        ], self::FFMPEG_TIMEOUT);
        if ($result['code'] !== 0) {
            throw new RuntimeException('FFmpeg n\'a pas pu lire le fichier : ' . self::lastLine($result['err']));
        }

        $computed = self::compute(self::parseFrames($result['out']), $duration, $settings, $maxOverlap);
        $precise = $this->preciseCueIn($file, $computed['first_loud'], $computed['cue_in_level']);
        if ($precise !== null) {
            $computed['cue_in'] = $precise;
        }

        return [
            'values' => self::toValues($computed, $knownLength),
            'lufs' => $computed['lufs'],
            'duration' => $duration,
            'cross_found' => $computed['cross_found'],
        ];
    }

    /**
     * Precise cue_in: the start of the first 10 ms block whose loudness is above the threshold.
     *
     * The first pass (the same measure as Liquidsoap: 400 ms windows, one value every 100 ms) can
     * only say that the sound starts somewhere within the window of the first loud frame: up to
     * 0.4 s earlier. This second pass decodes the start of the file again (K-weighted, as EBU R128,
     * at 48 kHz) and measures 10 ms blocks, from the beginning of the file (or 0.5 s before that
     * window for a long silent intro) to the end of that window.
     */
    private function preciseCueIn(string $file, float $firstLoud, float $threshold): ?float
    {
        $end = $firstLoud + self::FRAME + 0.05;
        $start = $firstLoud > self::FULL_SCAN_LIMIT ? $firstLoud - self::WINDOW - 0.5 : 0.0;

        $channels = $this->channels($file);
        $result = Shell::run([
            ...$this->wrapper(),
            $this->ffmpeg(),
            '-nostdin', '-hide_banner', '-v', 'error', '-threads', '1',
            '-i', $file,
            '-map', '0:a:0', '-vn',
            // Same time base as the first pass (sample count from the first decoded sample).
            '-af', sprintf('asetpts=N/SR/TB,atrim=start=%.3F:end=%.3F,aresample=%d', $start, $end, self::RATE),
            ...($channels > 2 ? ['-ac', '2'] : []),
            '-f', 'f32le', '-acodec', 'pcm_f32le', '-',
        ], self::FFMPEG_TIMEOUT);
        if ($result['code'] !== 0 || $result['out'] === '') {
            return null; // the first pass result is kept
        }

        $block = self::firstBlockAbove($result['out'], min($channels, 2), $threshold);

        return $block === null ? null : round($start + $block, 2);
    }

    /**
     * Start time (seconds, from the beginning of $pcm) of the first 10 ms block whose K-weighted
     * loudness is above $threshold (LUFS), or null.
     *
     * @param string $pcm 32-bit float samples, interleaved, 48 kHz.
     */
    public static function firstBlockAbove(string $pcm, int $channels, float $threshold): ?float
    {
        $channels = max(1, $channels);
        $blockFrames = (int)round(self::RATE * self::BLOCK);
        $blockBytes = $blockFrames * $channels * 4;
        // Mean square above which a block is "above the threshold" (BS.1770: L = -0.691 + 10 log10 z).
        $limit = 10 ** (($threshold + 0.691) / 10);

        // K-weighting filter state, one per channel: [x1, x2, y1, y2] for each of the two stages.
        $state = array_fill(0, $channels, [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0]);
        [$b0, $b1, $b2, $a1, $a2] = self::SHELF;
        [$c0, $c1, $c2, $d1, $d2] = self::HIGH_PASS;

        $length = strlen($pcm);
        for ($offset = 0, $index = 0; $offset + $blockBytes <= $length; $offset += $blockBytes, $index++) {
            $samples = array_values(unpack('g*', substr($pcm, $offset, $blockBytes)) ?: []);
            $sum = array_fill(0, $channels, 0.0);
            foreach ($samples as $i => $x) {
                $ch = $i % $channels;
                [$x1, $x2, $y1, $y2, $u1, $u2, $v1, $v2] = $state[$ch];
                $y = $b0 * $x + $b1 * $x1 + $b2 * $x2 - $a1 * $y1 - $a2 * $y2;
                $v = $c0 * $y + $c1 * $u1 + $c2 * $u2 - $d1 * $v1 - $d2 * $v2;
                $state[$ch] = [$x, $x1, $y, $y1, $y, $u1, $v, $v1];
                $sum[$ch] += $v * $v;
            }
            $z = 0.0;
            foreach ($sum as $value) {
                $z += $value / $blockFrames;
            }
            if ($z > $limit) {
                return $index * self::BLOCK;
            }
        }

        return null;
    }

    private function channels(string $file): int
    {
        $result = Shell::run([
            $this->ffprobe(), '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=channels',
            '-of', 'default=noprint_wrappers=1:nokey=1', $file,
        ], 60);
        $value = (int)trim($result['out']);

        return $result['code'] === 0 && $value > 0 ? $value : 2;
    }

    /**
     * Parses the output of FFmpeg's "ametadata=mode=print": one entry per 100 ms frame.
     *
     * @return list<array{t: float, M: ?float, I: ?float}>
     */
    public static function parseFrames(string $output): array
    {
        $frames = [];
        $current = -1;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, 'frame:')) {
                if (preg_match('/pts_time:\s*(\S+)/', $line, $m)) {
                    $frames[] = ['t' => (float)$m[1], 'M' => null, 'I' => null];
                    $current++;
                }
                continue;
            }
            if ($current < 0) {
                continue;
            }
            if (str_starts_with($line, 'lavfi.r128.M=')) {
                $frames[$current]['M'] = self::level(substr($line, 13));
            } elseif (str_starts_with($line, 'lavfi.r128.I=')) {
                $frames[$current]['I'] = self::level(substr($line, 13));
            }
        }

        return $frames;
    }

    /**
     * The analysis itself (no I/O).
     *
     * @param list<array{t: float, M: ?float, I: ?float}> $frames
     *
     * @return array{cue_in: float, cue_out: float, fade_in: float, fade_out: float,
     *     cross_start_next: float, amplify: float, lufs: float, cross_found: bool}
     */
    public static function compute(array $frames, float $duration, array $settings, float $maxOverlap): array
    {
        $count = count($frames);
        if ($count < 2) {
            throw new RuntimeException('Analyse impossible : fichier trop court ou illisible.');
        }

        // Integrated loudness: second-to-last frame, the last one carrying loudness data (as Liquidsoap).
        $lufs = null;
        for ($i = $count - 2; $i >= 0 && $lufs === null; $i--) {
            $lufs = $frames[$i]['I'];
        }
        if ($lufs === null || $lufs <= -69.9) {
            throw new RuntimeException('Fichier silencieux : sonie impossible à mesurer.');
        }

        $cueInThreshold = $lufs + (float)$settings['cue_in_threshold'];
        $cueOutThreshold = $lufs + (float)$settings['cue_out_threshold'];
        $crossThreshold = $lufs + (float)$settings['cross_threshold'];

        // Cue in (forward): the last measure before the first one above the threshold.
        // The momentary loudness uses a 400 ms window: FFmpeg reports a placeholder (-120.7) for
        // the first three frames, whose window is not full yet. They are skipped, otherwise a track
        // that starts right away would get cue_in = 0.2 and lose its first 0.2 s. (Liquidsoap hides
        // this with its "ignore cue in <= 0.2 s" rule, which the precise cue_in does not use.)
        $cueIn = 0.0;
        $lastTs = 0.0;
        $found = false;
        $firstLoud = 0.0;
        foreach ($frames as $frame) {
            if ($frame['M'] === null || $frame['t'] < self::FIRST_FULL_WINDOW) {
                continue;
            }
            if ($frame['M'] > $cueInThreshold) {
                $cueIn = $lastTs;
                $firstLoud = $frame['t'];
                $found = true;
                break;
            }
            $lastTs = $frame['t'];
        }
        if (!$found) {
            throw new RuntimeException('Aucun son au-dessus du seuil de début : vérifiez le fichier.');
        }

        // Cue out and crossfade point (backward), exactly as Liquidsoap.
        $cueOut = 0.0;
        $crossCue = 0.0;
        $crossFound = false;
        $cueFound = false;
        $lastTs = 0.0;
        for ($i = $count - 1; $i >= 0; $i--) {
            $frame = $frames[$i];
            if ($frame['M'] === null) {
                continue;
            }
            if ($frame['M'] > $cueOutThreshold && !$cueFound) {
                $cueOut = $lastTs;
                $cueFound = true;
            } elseif ($frame['M'] > $crossThreshold) {
                $crossCue = $lastTs;
                $crossFound = true;
                break;
            }
            $lastTs = $frame['t'];
        }

        if ($cueOut == 0.0) {
            $cueOut = $duration;
        }
        if (!$crossFound) {
            $crossCue = $cueOut;
        }

        $fadeOut = 0.0;
        if ($crossCue + 0.1 < $cueOut) {
            $fadeOut = $cueOut - $crossCue;
        }
        if ($maxOverlap < $fadeOut) {
            $cueOut -= $fadeOut - $maxOverlap;
            $fadeOut = $maxOverlap;
        }

        return [
            'cue_in' => $cueIn,
            'cue_out' => $cueOut,
            'fade_in' => 0.0,
            'fade_out' => $fadeOut,
            'cross_start_next' => $cueOut - $fadeOut,
            'amplify' => Settings::TARGET_LUFS - $lufs,
            'lufs' => $lufs,
            'cross_found' => $crossFound,
            // For the precise cue_in (second pass): the first 100 ms frame above the threshold,
            // and the threshold itself in LUFS.
            'first_loud' => $firstLoud,
            'cue_in_level' => $cueInThreshold,
        ];
    }

    /**
     * Values written in AzuraCast's custom cue points (StationMediaMetadata): one decimal, like
     * "amplify", rounded so that no sound is ever cut:
     *  - cue_in rounded down (0.37 -> 0.3: at most 0.09 s of silence kept before the sound);
     *  - cue_out rounded up (keeps the end), but never beyond the duration AzuraCast knows, which
     *    makes it ignore the cue_out: then rounded down;
     *  - fade_out rounded down (never longer than the station's maximum), and
     *    cross_start_next = cue_out - fade_out.
     *
     * @return array{cue_in: float, cue_out: float, fade_in: float, fade_out: float,
     *     cross_start_next: float, amplify: float}
     */
    public static function toValues(array $computed, ?float $knownLength): array
    {
        $cueIn = self::down(max(0.0, $computed['cue_in']));
        $cueOut = $computed['cue_out'];
        $fadeOut = $computed['fade_out'];
        $limit = $knownLength !== null && $knownLength > 0 ? $knownLength : null;
        if ($limit !== null && $cueOut > $limit) {
            $fadeOut = max(0.0, $fadeOut - ($cueOut - $limit));
            $cueOut = $limit;
        }
        $rounded = self::up($cueOut);
        if ($limit !== null && $rounded > $limit + 1e-9) {
            $rounded = self::down($cueOut);
        }
        $cueOut = $rounded;
        $fadeOut = min(self::down($fadeOut), self::down(max(0.0, $cueOut - $cueIn)));
        if ($cueOut - $cueIn < 1.0) {
            throw new RuntimeException('Moins d\'une seconde de son entre le début et la fin : valeurs non enregistrées.');
        }

        return [
            'cue_in' => $cueIn,
            'cue_out' => $cueOut,
            'fade_in' => 0.0,
            'fade_out' => $fadeOut,
            'cross_start_next' => round($cueOut - $fadeOut, 1),
            'amplify' => round($computed['amplify'], 1),
        ];
    }

    /** Rounded down to 0.1 (the small margin absorbs binary errors: 0.3 stays 0.3). */
    private static function down(float $value): float
    {
        return round(floor($value * 10 + 1e-6) / 10, 1);
    }

    /** Rounded up to 0.1. */
    private static function up(float $value): float
    {
        return round(ceil($value * 10 - 1e-6) / 10, 1);
    }

    private function duration(string $file): ?float
    {
        $result = Shell::run([
            $this->ffprobe(), '-v', 'error', '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1', $file,
        ], 60);
        $value = trim($result['out']);

        return $result['code'] === 0 && is_numeric($value) && (float)$value > 0 ? (float)$value : null;
    }

    private static function level(string $value): ?float
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return null; // "nan", "-inf"…: ignored, as Liquidsoap does
        }
        $level = (float)$value;

        return is_finite($level) ? $level : null;
    }

    private function ffmpeg(): string
    {
        return $this->ffmpeg ??= Shell::which('ffmpeg') ?? throw new RuntimeException('ffmpeg est introuvable.');
    }

    private function ffprobe(): string
    {
        return $this->ffprobe ??= Shell::which('ffprobe') ?? throw new RuntimeException('ffprobe est introuvable.');
    }

    /**
     * Low CPU and disk priority, so that the analysis never competes with Liquidsoap.
     *
     * @return string[]
     */
    private function wrapper(): array
    {
        if ($this->niceWrapper === null) {
            $this->niceWrapper = [];
            // Each wrapper is kept only if it works here (some containers refuse I/O priorities).
            $candidates = [['ionice', '-c', '2', '-n', '7'], ['nice', '-n', '15']];
            foreach ($candidates as $candidate) {
                $args = $candidate;
                $path = Shell::which(array_shift($args));
                if ($path === null) {
                    continue;
                }
                $test = Shell::run([$path, ...$args, 'true'], 10);
                if ($test['code'] === 0) {
                    $this->niceWrapper = [...$this->niceWrapper, $path, ...$args];
                }
            }
        }

        return $this->niceWrapper;
    }

    private static function lastLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: [])));

        return $lines === [] ? 'erreur inconnue' : mb_substr(end($lines), 0, 300);
    }
}
