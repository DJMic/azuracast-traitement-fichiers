<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use App\Cache\MediaListCache;
use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\Repository\StorageLocationRepository;
use App\Entity\Station;
use App\Entity\StorageLocation;
use App\Environment;
use App\Flysystem\ExtendedFilesystemInterface;
use App\MessageQueue\QueueManagerInterface;
use App\MessageQueue\QueueNames;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * One pass of the background processing (run every minute by AzuraCast's synchronization).
 *
 * Order of the checks, so as never to interfere with AzuraCast's own processing:
 *  1. nothing is done while AzuraCast's "media" queue still holds work;
 *  2. a file is taken only 60 s after AzuraCast has processed it (its tags, and so its own cue
 *     values if it has any, are then in the database);
 *  3. with remote storage (S3…), the file must be complete on the storage: AzuraCast saves the
 *     database record of an upload before it has finished sending the file;
 *  4. the file is copied to a temporary file of the plugin's own (never AzuraCast's shared
 *     temporary copy, which Liquidsoap may be using), analysed, then the copy is deleted;
 *  5. the values are written only if the file was not processed again meanwhile and if its
 *     values are still empty.
 */
final class Processor
{
    /** Time budget of one pass (the pass runs every minute). */
    public const int BUDGET_SECONDS = 50;

    /** A failed file is retried after this delay, at most MAX_ATTEMPTS times. */
    public const int RETRY_DELAY = 86400;
    public const int MAX_ATTEMPTS = 3;

    /** How long to wait for a file that is not (completely) on the storage yet. */
    private const int WAIT_MISSING = 3600;
    private const int WAIT_INCOMPLETE = 900;

    private const string TEMP_PREFIX = 'traitement-fichiers-';

    private readonly MediaFinder $finder;

    private readonly Sql $sql;

    /** LRCLIB is not asked again before this time (after a rate limit or an outage). */
    private int $lrclibPausedUntil = 0;

    /** An LRCLIB outage postpones a file this long, at most LRCLIB_ATTEMPTS times, then the audio is used. */
    private const int LRCLIB_RETRY_DELAY = 3600;
    private const int LRCLIB_ATTEMPTS = 3;

    public function __construct(
        private readonly ReloadableEntityManagerInterface $em,
        private readonly StorageLocationRepository $storageLocationRepo,
        private readonly QueueManagerInterface $queueManager,
        private readonly MediaListCache $mediaListCache,
        private readonly Environment $environment,
        private readonly LoggerInterface $logger,
        private readonly Analyzer $analyzer,
        private readonly IntroDetector $introDetector,
        private readonly Lrclib $lrclib,
        private readonly Store $store,
        ?Sql $sql = null
    ) {
        // AzuraCast's container cannot choose an implementation of the interface: its own
        // Doctrine connection is used. The tests pass their own.
        $this->sql = $sql ?? new DbalSql($em);
        $this->finder = new MediaFinder($this->sql);
    }

    public function finder(): MediaFinder
    {
        return $this->finder;
    }

    /**
     * @param ?callable(string): void $report Progress messages (console command).
     *
     * @return array{analysed: int, intro: int, intro_lrclib: int, intro_none: int, failed: int, waiting: int, skipped: string}
     */
    public function run(int $budget = self::BUDGET_SECONDS, ?callable $report = null): array
    {
        $report ??= static function (string $message): void {
        };
        $stats = ['analysed' => 0, 'intro' => 0, 'intro_lrclib' => 0, 'intro_none' => 0, 'failed' => 0, 'waiting' => 0, 'skipped' => ''];

        $queued = $this->queueManager->getQueueCount(QueueNames::SlowMedia);
        if ($queued > 0) {
            $stats['skipped'] = sprintf('AzuraCast traite encore %d fichier(s) : rien à faire pour l\'instant.', $queued);
            $report($stats['skipped']);

            return $stats;
        }

        $this->cleanTemporaryFiles();
        $deadline = time() + $budget;

        foreach ($this->stationsByStorage() as $station) {
            if (time() >= $deadline) {
                break;
            }
            try {
                $this->processStation($station, $deadline, $stats, $report);
            } catch (Throwable $e) {
                $this->logger->error('Traitement Fichiers : ' . $e->getMessage(), ['station' => $station->id, 'exception' => $e]);
                $report('Erreur : ' . $e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Enabled stations whose setting is on, one per media storage location (when several
     * stations share their media, the one with the lowest ID decides).
     *
     * @return Station[]
     */
    public function stationsByStorage(): array
    {
        $rows = $this->sql->fetchAll('SELECT id FROM station WHERE is_enabled = 1 ORDER BY id ASC');
        $stations = [];
        foreach ($rows as $row) {
            $station = $this->em->find(Station::class, (int)$row['id']);
            if (!$station instanceof Station) {
                continue;
            }
            try {
                $enabled = $this->store->readSettings($station->getRadioConfigDir())['enabled'];
            } catch (Throwable $e) {
                $this->logger->error('Traitement Fichiers : ' . $e->getMessage(), ['station' => $station->id]);
                continue;
            }
            if (!$enabled) {
                continue;
            }
            $locationId = (int)$station->media_storage_location->id;
            $stations[$locationId] ??= $station;
        }

        return array_values($stations);
    }

    /** First enabled station (lowest ID) sharing this station's media, if it is not this one. */
    public function settingsOwner(Station $station): ?Station
    {
        foreach ($this->stationsByStorage() as $owner) {
            if ((int)$owner->media_storage_location->id === (int)$station->media_storage_location->id) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * Maximum fade-out: the crossfade duration of the station's AutoDJ tab, or 6 s (Liquidsoap's
     * own default) when the crossfade is off. The stored crossfade method is read directly:
     * AzuraCast reports the crossfade as disabled while its AutoCue is on (and hides the field),
     * but uses it again as soon as AutoCue is turned off.
     */
    public static function maxOverlap(Station $station): float
    {
        return self::hasCrossfade($station)
            ? (float)$station->backend_config->crossfade
            : Settings::DEFAULT_MAX_OVERLAP;
    }

    public static function hasCrossfade(Station $station): bool
    {
        $config = $station->backend_config;

        return (string)$config->crossfade_type !== 'none' && (float)$config->crossfade > 0;
    }

    /**
     * @param string $key "failures" (cue analysis) or "intro_failures" (intro detection).
     *
     * @return int[] Files left aside because they failed recently or too often.
     */
    public static function blockedIds(array $state, int $now, string $key = 'failures'): array
    {
        $ids = [];
        foreach ($state[$key] as $id => $failure) {
            if ($failure['count'] >= self::MAX_ATTEMPTS || $failure['next_at'] > $now) {
                $ids[] = (int)$id;
            }
        }

        return $ids;
    }

    /** @return int[] Files left aside by the intro detection (failed recently, no voice, LRCLIB to ask again later). */
    public static function introSkipIds(array $state, int $now): array
    {
        $later = array_keys(array_filter($state['lrclib_wait'], static fn(array $wait): bool => $wait['next_at'] > $now));

        return array_values(array_unique([
            ...self::blockedIds($state, $now, 'intro_failures'),
            ...array_map('intval', array_keys($state['intro_none'])),
            ...array_map('intval', $later),
        ]));
    }

    private function processStation(Station $station, int $deadline, array &$stats, callable $report): void
    {
        $configDir = $station->getRadioConfigDir();
        $settings = $this->store->readSettings($configDir);
        $storageLocation = $station->media_storage_location;
        $locationId = (int)$storageLocation->id;
        $maxOverlap = self::maxOverlap($station);
        $now = time();

        $introField = $settings['intro_enabled'] ? $this->finder->introField() : null;
        $fieldId = $introField['id'] ?? null;

        // A failure (or a "no voice") is forgotten when the file was deleted, processed again by
        // AzuraCast (new mtime) or given a value in the meantime.
        $state = $this->forgetObsolete($configDir, $this->store->readState($configDir), $fieldId);

        $cueCandidates = $settings['cue_enabled']
            ? $this->finder->candidates($locationId, $settings, $state['backfill'], $now, self::blockedIds($state, $now))
            : [];
        $introCandidates = $fieldId !== null
            ? $this->finder->introCandidates($locationId, $fieldId, $settings, $state['backfill'], $now, self::introSkipIds($state, $now))
            : [];

        // One entry per file, with what it needs; one download for both analyses.
        $work = [];
        foreach ($cueCandidates as $media) {
            $work[$media['id']] = ['media' => $media, 'cue' => true, 'intro' => false];
        }
        foreach ($introCandidates as $media) {
            $work[$media['id']] ??= ['media' => $media, 'cue' => false, 'intro' => false];
            // The intro candidate carries more (artist, title, album for LRCLIB): it is the one kept.
            $work[$media['id']]['media'] = $media;
            $work[$media['id']]['intro'] = true;
        }
        uasort($work, static fn(array $a, array $b): int => [$a['media']['uploaded_at'], $a['media']['id']] <=> [$b['media']['uploaded_at'], $b['media']['id']]);

        if ($work === []) {
            if ($state['backfill']) {
                $this->store->updateState($configDir, static function (array $state): array {
                    $state['backfill'] = false;

                    return $state;
                });
                $report($station->name . ' : analyse des fichiers existants terminée.');
                $this->logger->info('Traitement Fichiers : analyse des fichiers existants terminée.', ['station' => $station->id]);
            }

            return;
        }

        $fs = $this->storageLocationRepo->getAdapter($storageLocation)->getFilesystem();
        $isLocal = $storageLocation->adapter->isLocal();

        foreach ($work as $item) {
            if (time() >= $deadline) {
                break;
            }
            $media = $item['media'];
            $temporary = null;
            try {
                // 1. LRCLIB first: if it answers, the intro needs no audio analysis (and the file is
                //    not even downloaded when its cue points are already there).
                $lyrics = null;
                if ($item['intro'] && $settings['intro_lrclib']) {
                    [$state, $lyrics] = $this->lookupLyrics($configDir, $state, $media, $now, $report, $station);
                }
                $introWithAudio = $item['intro'] && ($lyrics === null || $lyrics['kind'] === 'none');
                if (!$item['cue'] && !$introWithAudio) {
                    if ($item['intro'] && in_array($lyrics['kind'], ['start', 'instrumental'], true)) {
                        $state = $this->detectIntro($configDir, $state, $media, null, $settings, $fieldId, null, $lyrics, $now, $stats, $report, $station, $storageLocation);
                    }
                    continue;
                }

                // 2. The audio file (one copy for both analyses).
                try {
                    $file = $this->localFile($fs, $isLocal, $media, $temporary);
                } catch (Throwable $e) {
                    // Unreadable on the storage: a failure for each analysis that needed it.
                    if ($item['cue']) {
                        $state = $this->fail($configDir, $state, 'failures', $media, $e->getMessage(), $now, $stats, $report, $station);
                    }
                    if ($introWithAudio) {
                        $state = $this->fail($configDir, $state, 'intro_failures', $media, $e->getMessage(), $now, $stats, $report, $station);
                    }
                    continue;
                }
                if ($file === null) {
                    $stats['waiting']++;
                    $report('En attente (fichier pas encore complet sur le stockage) : ' . $media['path']);
                    continue;
                }

                $cueIn = null;
                if ($item['cue']) {
                    [$state, $cueIn] = $this->analyseCue($configDir, $state, $media, $file, $settings, $maxOverlap, $now, $stats, $report, $station, $storageLocation);
                }
                if ($item['intro'] && $fieldId !== null && ($lyrics === null || $lyrics['kind'] !== 'later')) {
                    $state = $this->detectIntro($configDir, $state, $media, $file, $settings, $fieldId, $cueIn, $lyrics, $now, $stats, $report, $station, $storageLocation);
                }
            } finally {
                if ($temporary !== null) {
                    @unlink($temporary);
                }
            }
        }
    }

    /**
     * Asks LRCLIB for the start of the singing.
     *
     * @return array{0: array, 1: array{kind: string, start: ?float, line: ?string}} The state, and
     *     kind = "start" (found), "instrumental", "none" (not found: use the audio) or "later"
     *     (LRCLIB unavailable: ask again in an hour, three times at most, then use the audio).
     */
    private function lookupLyrics(string $configDir, array $state, array $media, int $now, callable $report, Station $station): array
    {
        $id = (string)$media['id'];
        if (trim($media['artist']) === '' || trim($media['title']) === '') {
            return [$state, ['kind' => 'none', 'start' => null, 'line' => null]]; // nothing to look up
        }
        $wait = $state['lrclib_wait'][$id] ?? null;
        $tries = $wait !== null && $wait['mtime'] === $media['mtime'] ? $wait['count'] : 0;

        if ($this->lrclibPausedUntil > time()) {
            // LRCLIB already refused during this pass: this file waits for the next one (no count).
            return [$state, ['kind' => $tries >= self::LRCLIB_ATTEMPTS ? 'none' : 'later', 'start' => null, 'line' => null]];
        }

        try {
            $result = $this->lrclib->lookup($media['artist'], $media['title'], $media['album'], $media['length']);
        } catch (LrclibUnavailable $e) {
            $this->lrclibPausedUntil = time() + max(60, $e->retryAfter);
            $tries++;
            if ($tries >= self::LRCLIB_ATTEMPTS) {
                $report('LRCLIB indisponible (3e essai) : analyse audio à la place pour ' . $media['path']);
                $state = $this->clearWait($configDir, $state, $id);

                return [$state, ['kind' => 'none', 'start' => null, 'line' => null]];
            }
            $report('LRCLIB indisponible : nouvel essai dans une heure pour ' . $media['path'] . ' (' . $e->getMessage() . ')');
            $state = $this->store->updateState($configDir, static function (array $state) use ($id, $media, $tries, $now): array {
                $state['lrclib_wait'][$id] = ['mtime' => $media['mtime'], 'count' => $tries, 'next_at' => $now + self::LRCLIB_RETRY_DELAY];

                return $state;
            });

            return [$state, ['kind' => 'later', 'start' => null, 'line' => null]];
        } catch (Throwable $e) {
            $this->logger->warning('Traitement Fichiers : LRCLIB : ' . $e->getMessage(), ['station' => $station->id, 'media' => $media['id']]);
            $result = ['found' => false];
        }

        $state = $this->clearWait($configDir, $state, $id);
        if (!$result['found']) {
            return [$state, ['kind' => 'none', 'start' => null, 'line' => null]];
        }

        return [$state, [
            'kind' => $result['instrumental'] ? 'instrumental' : 'start',
            'start' => $result['start'],
            'line' => $result['line'],
        ]];
    }

    private function clearWait(string $configDir, array $state, string $id): array
    {
        if (!isset($state['lrclib_wait'][$id])) {
            return $state;
        }

        return $this->store->updateState($configDir, static function (array $state) use ($id): array {
            unset($state['lrclib_wait'][$id]);

            return $state;
        });
    }

    /** @return array{0: array, 1: ?float} The state, and the cue_in written (null if nothing written). */
    private function analyseCue(
        string $configDir,
        array $state,
        array $media,
        string $file,
        array $settings,
        float $maxOverlap,
        int $now,
        array &$stats,
        callable $report,
        Station $station,
        StorageLocation $storageLocation
    ): array {
        try {
            $started = microtime(true);
            $result = $this->analyzer->analyse($file, $settings, $maxOverlap, $media['length']);
            $written = $this->finder->write($media['id'], $media['mtime'], $result['values']);
            $state = $this->clearFailure($configDir, $state, 'failures', $media['id']);

            if (!$written) {
                $report('Non enregistré (fichier modifié ou valeurs saisies entre-temps) : ' . $media['path']);

                return [$state, null];
            }
            $stats['analysed']++;
            $this->mediaListCache->clearCache($storageLocation);
            $message = sprintf(
                '%s : %s (%.1f LUFS%s, %.1f s)',
                $media['path'],
                self::describe($result['values']),
                $result['lufs'],
                $result['cross_found'] ? '' : ', aucun point de fondu trouvé',
                microtime(true) - $started
            );
            $report('Analysé : ' . $message);
            $this->logger->info('Traitement Fichiers : ' . $message, ['station' => $station->id, 'media' => $media['id']]);

            return [$state, $result['values']['cue_in']];
        } catch (Throwable $e) {
            return [$this->fail($configDir, $state, 'failures', $media, $e->getMessage(), $now, $stats, $report, $station), null];
        }
    }

    /**
     * End of the intro: from LRCLIB's lyrics when they were found, otherwise from the audio.
     *
     * @param ?string $file Local copy of the file (null when LRCLIB answered and no download was needed).
     * @param ?array{kind: string, start: ?float, line: ?string} $lyrics LRCLIB's answer, if asked.
     */
    private function detectIntro(
        string $configDir,
        array $state,
        array $media,
        ?string $file,
        array $settings,
        int $fieldId,
        ?float $cueIn,
        ?array $lyrics,
        int $now,
        array &$stats,
        callable $report,
        Station $station,
        StorageLocation $storageLocation
    ): array {
        try {
            $kind = $lyrics['kind'] ?? 'none';
            if ($kind === 'start') {
                $onset = (float)$lyrics['start'];
                $source = 'LRCLIB';
            } elseif ($kind === 'instrumental') {
                $onset = null;
                $source = 'LRCLIB';
            } else {
                if ($file === null) {
                    return $state;
                }
                $onset = $this->introDetector->detect($file);
                $source = 'audio';
            }
            $state = $this->clearFailure($configDir, $state, 'intro_failures', $media['id']);

            if ($onset === null) {
                $stats['intro_none']++;
                $report(($source === 'LRCLIB'
                    ? 'Titre instrumental selon LRCLIB'
                    : sprintf('Aucune voix trouvée dans les %d premières secondes', (int)IntroDetector::ANALYSED_SECONDS))
                    . ' (intro_end laissé vide) : ' . $media['path']);

                return $this->store->updateState($configDir, static function (array $state) use ($media): array {
                    $state['intro_none'][(string)$media['id']] = $media['mtime'];

                    return $state;
                });
            }

            $introEnd = IntroDetector::introEnd($onset, (float)$settings['intro_margin'], $cueIn ?? $this->finder->cueIn($media['id']));
            if (!$this->finder->writeIntroEnd($media['id'], $media['mtime'], $fieldId, $introEnd)) {
                $report('intro_end non enregistré (fichier modifié ou valeur saisie entre-temps) : ' . $media['path']);

                return $state;
            }
            $stats['intro']++;
            if ($source === 'LRCLIB') {
                $stats['intro_lrclib']++;
            }
            $this->mediaListCache->clearCache($storageLocation);
            $message = sprintf(
                '%s : intro_end=%s (chant à %s s, %s)',
                $media['path'],
                self::text($introEnd),
                self::text($onset),
                $source === 'LRCLIB' ? 'paroles LRCLIB' : 'analyse audio'
            );
            $report('Intro : ' . $message);
            $this->logger->info('Traitement Fichiers : ' . $message, ['station' => $station->id, 'media' => $media['id']]);
        } catch (Throwable $e) {
            $state = $this->fail($configDir, $state, 'intro_failures', $media, $e->getMessage(), $now, $stats, $report, $station);
        }

        return $state;
    }

    private function clearFailure(string $configDir, array $state, string $key, int $mediaId): array
    {
        if (!isset($state[$key][(string)$mediaId])) {
            return $state;
        }

        return $this->store->updateState($configDir, static function (array $state) use ($key, $mediaId): array {
            unset($state[$key][(string)$mediaId]);

            return $state;
        });
    }

    private function fail(
        string $configDir,
        array $state,
        string $key,
        array $media,
        string $message,
        int $now,
        array &$stats,
        callable $report,
        Station $station
    ): array {
        $stats['failed']++;
        $count = ($state[$key][(string)$media['id']]['count'] ?? 0) + 1;
        $state = $this->store->updateState(
            $configDir,
            static function (array $state) use ($key, $media, $count, $message, $now): array {
                $state[$key][(string)$media['id']] = [
                    'mtime' => $media['mtime'],
                    'count' => $count,
                    'next_at' => $now + self::RETRY_DELAY,
                    'error' => $message,
                    'path' => $media['path'],
                ];

                return $state;
            }
        );
        $text = sprintf(
            'Traitement Fichiers : %s impossible pour %s (essai %d/%d%s) : %s',
            $key === 'failures' ? 'analyse' : 'détection de l\'intro',
            $media['path'],
            $count,
            self::MAX_ATTEMPTS,
            $count >= self::MAX_ATTEMPTS ? ', abandonné' : ', nouvel essai dans 24 h',
            $message
        );
        $report($text);
        $this->logger->warning($text, ['station' => $station->id, 'media' => $media['id']]);

        return $state;
    }

    /**
     * Path of a local copy of the file, or null if it is not completely on the storage yet.
     *
     * @param ?string $temporary Set to the temporary copy to delete afterwards.
     */
    private function localFile(ExtendedFilesystemInterface $fs, bool $isLocal, array $media, ?string &$temporary): ?string
    {
        $age = time() - $media['mtime'];
        if (!$fs->fileExists($media['path'])) {
            if ($age < self::WAIT_MISSING) {
                return null;
            }
            throw new RuntimeException('Fichier introuvable sur le stockage.');
        }

        if ($isLocal) {
            return $fs->getLocalPath($media['path']);
        }

        if ($media['size'] > 0 && $age < self::WAIT_INCOMPLETE && $fs->fileSize($media['path']) !== $media['size']) {
            return null; // upload to the storage not finished yet
        }

        $temporary = $this->download($fs, $media['path']);

        return $temporary;
    }

    /**
     * Calls $action with a local path of the file: the file itself on local storage, otherwise a
     * temporary copy of the plugin's own, deleted afterwards.
     *
     * @template T
     * @param callable(string): T $action
     * @return T
     */
    public function withFile(StorageLocation $storageLocation, string $path, callable $action): mixed
    {
        $fs = $this->storageLocationRepo->getAdapter($storageLocation)->getFilesystem();
        if ($storageLocation->adapter->isLocal()) {
            return $action($fs->getLocalPath($path));
        }
        $temporary = $this->download($fs, $path);
        try {
            return $action($temporary);
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Copies a file of a remote storage to a temporary file with a unique name. AzuraCast's own
     * withLocalFile() is not used: its temporary name is the same for everybody, and Liquidsoap
     * may be using (then deleting) that very copy while it prepares the next track.
     */
    private function download(ExtendedFilesystemInterface $fs, string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $temporary = $this->temporaryDir() . '/' . self::TEMP_PREFIX . bin2hex(random_bytes(8))
            . ($extension !== '' && ctype_alnum($extension) ? '.' . $extension : '');

        $target = fopen($temporary, 'wb');
        if ($target === false) {
            throw new RuntimeException('Impossible de créer le fichier temporaire ' . $temporary);
        }
        $source = null;
        try {
            $source = $fs->readStream($path);
            if (stream_copy_to_stream($source, $target) === false) {
                throw new RuntimeException('Téléchargement interrompu.');
            }
        } catch (Throwable $e) {
            fclose($target);
            @unlink($temporary);
            throw $e;
        } finally {
            if (is_resource($target)) {
                fclose($target);
            }
            if (is_resource($source)) {
                fclose($source);
            }
        }

        return $temporary;
    }

    /**
     * Forgets the failures (and the "no voice" marks) of files that were deleted, processed again
     * by AzuraCast (new mtime) or given a value in the meantime.
     */
    private function forgetObsolete(string $configDir, array $state, ?int $introFieldId): array
    {
        $obsolete = ['failures' => [], 'intro_failures' => [], 'intro_none' => [], 'lrclib_wait' => []];

        if ($state['failures'] !== []) {
            $ids = array_map('intval', array_keys($state['failures']));
            $current = [];
            foreach ($this->sql->fetchAll('SELECT id, mtime, extra_metadata FROM station_media WHERE id IN (' . implode(',', $ids) . ')') as $row) {
                if (MediaFinder::isEmpty($row['extra_metadata'] ?? null)) {
                    $current[(string)$row['id']] = (int)$row['mtime'];
                }
            }
            foreach ($state['failures'] as $id => $failure) {
                if (($current[(string)$id] ?? null) !== $failure['mtime']) {
                    $obsolete['failures'][] = (string)$id;
                }
            }
        }

        // Without the intro field (deleted, or detection off), the intro marks are kept as they are.
        if ($introFieldId !== null && ($state['intro_failures'] !== [] || $state['intro_none'] !== [] || $state['lrclib_wait'] !== [])) {
            $ids = array_map('intval', [...array_keys($state['intro_failures']), ...array_keys($state['intro_none']), ...array_keys($state['lrclib_wait'])]);
            $status = $this->finder->introStatus($ids, $introFieldId);
            $valid = static fn(string $id, int $mtime): bool => isset($status[$id]) && !$status[$id]['filled'] && $status[$id]['mtime'] === $mtime;
            foreach ($state['intro_failures'] as $id => $failure) {
                if (!$valid((string)$id, $failure['mtime'])) {
                    $obsolete['intro_failures'][] = (string)$id;
                }
            }
            foreach ($state['intro_none'] as $id => $mtime) {
                if (!$valid((string)$id, $mtime)) {
                    $obsolete['intro_none'][] = (string)$id;
                }
            }
            foreach ($state['lrclib_wait'] as $id => $wait) {
                if (!$valid((string)$id, $wait['mtime'])) {
                    $obsolete['lrclib_wait'][] = (string)$id;
                }
            }
        }

        if ($obsolete === ['failures' => [], 'intro_failures' => [], 'intro_none' => [], 'lrclib_wait' => []]) {
            return $state;
        }

        return $this->store->updateState($configDir, static function (array $state) use ($obsolete): array {
            foreach ($obsolete as $key => $ids) {
                foreach ($ids as $id) {
                    unset($state[$key][$id]);
                }
            }

            return $state;
        });
    }

    private function temporaryDir(): string
    {
        $dir = $this->environment->getTempDirectory();
        if (!is_dir($dir) || !is_writable($dir)) {
            $dir = sys_get_temp_dir();
        }

        return rtrim($dir, '/');
    }

    /** Leftovers of an interrupted pass (container restart…). */
    private function cleanTemporaryFiles(): void
    {
        foreach (glob($this->temporaryDir() . '/' . self::TEMP_PREFIX . '*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 3600) {
                @unlink($file);
            }
        }
    }

    /** @param array<string, float> $values */
    public static function describe(array $values): string
    {
        $parts = [];
        foreach ($values as $key => $value) {
            $parts[] = $key . '=' . self::text($value);
        }

        return implode(', ', $parts);
    }

    private static function text(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
