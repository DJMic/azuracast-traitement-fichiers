<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use InvalidArgumentException;

/**
 * Settings of one station (traitement-fichiers.json in the station's config folder).
 *
 * The three thresholds work like those of Liquidsoap's internal AutoCue: they are relative
 * to the integrated loudness of each track (a track measured at -9 LUFS with a -28 dB
 * threshold uses -37 dB).
 */
final class Settings
{
    /** Loudness target for the "amplify" value. */
    public const float TARGET_LUFS = -14.0;

    /** Files longer than this (in seconds) are never analysed. */
    public const float MAX_DURATION = 480.0;

    /** Fade-out cap used when the station's crossfade is disabled (Liquidsoap's own default). */
    public const float DEFAULT_MAX_OVERLAP = 6.0;

    public const array LIMITS = [
        'cue_in_threshold' => [-60.0, -1.0],
        'cue_out_threshold' => [-60.0, -1.0],
        'cross_threshold' => [-40.0, 0.0],
    ];

    /** Safety margin taken off the start of the voice for "intro_end" (seconds). */
    public const array INTRO_MARGIN_LIMITS = [0.0, 5.0];

    /** Short name of AzuraCast's custom field that receives the end of the intro. */
    public const string INTRO_FIELD = 'intro_end';

    public static function defaults(): array
    {
        return [
            // Main switch of the plugin.
            'enabled' => false,
            // Cue points and gain (cue_in, cue_out, fade_in, fade_out, cross_start_next, amplify).
            'cue_enabled' => true,
            'cue_in_threshold' => -28.0,
            'cue_out_threshold' => -28.0,
            'cross_threshold' => -5.0,
            // Folders of the station's media whose files (subfolders included) are never analysed.
            'excluded_folders' => [],
            // Time of the first activation: only files added since then are analysed automatically.
            'activated_at' => 0,
            // End of the intro, written in the custom field "intro_end".
            'intro_enabled' => false,
            // Look the start of the singing up in LRCLIB's synchronized lyrics first.
            'intro_lrclib' => true,
            'intro_margin' => 0.5,
            // Time the intro detection was first turned on (same rule as activated_at).
            'intro_activated_at' => 0,
        ];
    }

    /** Fills missing or invalid values of a stored file with the defaults. */
    public static function withDefaults(array $data): array
    {
        $settings = self::defaults();
        $settings['enabled'] = (bool)($data['enabled'] ?? false);
        foreach (self::LIMITS as $key => [$min, $max]) {
            $value = $data[$key] ?? null;
            if (is_numeric($value) && (float)$value >= $min && (float)$value <= $max) {
                $settings[$key] = round((float)$value, 1);
            }
        }
        $settings['excluded_folders'] = self::folders($data['excluded_folders'] ?? []);
        $settings['activated_at'] = max(0, (int)($data['activated_at'] ?? 0));
        $settings['cue_enabled'] = (bool)($data['cue_enabled'] ?? true);
        $settings['intro_enabled'] = (bool)($data['intro_enabled'] ?? false);
        $settings['intro_lrclib'] = (bool)($data['intro_lrclib'] ?? true);
        $margin = $data['intro_margin'] ?? null;
        [$min, $max] = self::INTRO_MARGIN_LIMITS;
        if (is_numeric($margin) && (float)$margin >= $min && (float)$margin <= $max) {
            $settings['intro_margin'] = round((float)$margin, 1);
        }
        $settings['intro_activated_at'] = max(0, (int)($data['intro_activated_at'] ?? 0));

        return $settings;
    }

    /** Validates the values sent by the settings tab. */
    public static function fromInput(array $input, array $current, int $now): array
    {
        $settings = self::withDefaults($current);
        $settings['enabled'] = filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOL);

        $labels = [
            'cue_in_threshold' => 'Seuil de début (cue_in)',
            'cue_out_threshold' => 'Seuil de fin (cue_out)',
            'cross_threshold' => 'Seuil de fondu enchaîné (cross)',
        ];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $raw = $input[$key] ?? null;
            $raw = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
            if (!is_numeric($raw)) {
                throw new InvalidArgumentException($labels[$key] . ' : saisissez un nombre.');
            }
            $value = round((float)$raw, 1);
            if ($value < $min || $value > $max) {
                throw new InvalidArgumentException(sprintf(
                    '%s : la valeur doit être comprise entre %s et %s dB.',
                    $labels[$key],
                    self::number($min),
                    self::number($max)
                ));
            }
            $settings[$key] = $value;
        }
        if ($settings['cross_threshold'] <= $settings['cue_out_threshold']) {
            throw new InvalidArgumentException(
                'Le seuil de fondu enchaîné doit être plus élevé (plus proche de 0) que le seuil de fin.'
            );
        }

        $settings['excluded_folders'] = self::folders($input['excluded_folders'] ?? []);

        $settings['cue_enabled'] = filter_var($input['cue_enabled'] ?? true, FILTER_VALIDATE_BOOL);
        $settings['intro_enabled'] = filter_var($input['intro_enabled'] ?? false, FILTER_VALIDATE_BOOL);
        $settings['intro_lrclib'] = filter_var($input['intro_lrclib'] ?? true, FILTER_VALIDATE_BOOL);
        $raw = $input['intro_margin'] ?? $settings['intro_margin'];
        $raw = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
        [$min, $max] = self::INTRO_MARGIN_LIMITS;
        if (!is_numeric($raw) || round((float)$raw, 1) < $min || round((float)$raw, 1) > $max) {
            throw new InvalidArgumentException(sprintf(
                'Marge avant la voix : la valeur doit être comprise entre %s et %s s.',
                self::number($min),
                self::number($max)
            ));
        }
        $settings['intro_margin'] = round((float)$raw, 1);

        if ($settings['enabled'] && $settings['activated_at'] === 0) {
            $settings['activated_at'] = $now;
        }
        if ($settings['enabled'] && $settings['intro_enabled'] && $settings['intro_activated_at'] === 0) {
            $settings['intro_activated_at'] = $now;
        }

        return $settings;
    }

    /**
     * Folder paths as AzuraCast stores them ("JINGLES/Noël": no leading or trailing slash),
     * without duplicates (case-insensitive, like the database) and without subfolders of a folder
     * that is already in the list (they are excluded with it).
     *
     * @return string[]
     */
    public static function folders(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $folders = [];
        foreach ($value as $folder) {
            if (!is_string($folder)) {
                continue;
            }
            $folder = trim(preg_replace('~/+~', '/', str_replace('\\', '/', $folder)) ?? '', " /");
            if (
                $folder === '' || mb_strlen($folder) > 500 || preg_match('/[\x00-\x1F]/', $folder)
                || in_array('..', explode('/', $folder), true)
            ) {
                continue;
            }
            $folders[mb_strtolower($folder)] ??= $folder;
        }
        ksort($folders, SORT_STRING);

        $result = [];
        $kept = [];
        foreach ($folders as $key => $folder) {
            foreach ($kept as $parent) {
                if (str_starts_with($key, $parent . '/')) {
                    continue 2;
                }
            }
            $kept[] = $key;
            $result[] = $folder;
        }

        return $result;
    }

    private static function number(float $value): string
    {
        return str_replace('.', ',', (string)$value);
    }
}
