<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

/**
 * Finds the files to analyse in AzuraCast's database and writes the results.
 *
 * A file is analysed only if ALL its custom cue values are empty (cue_in, cue_out, fade_in,
 * fade_out, cross_start_next, amplify). A file that already has one of them, from its tags or
 * typed in AzuraCast, is never touched. A file whose audio was replaced is not re-analysed
 * either: its values are still there.
 */
final class MediaFinder
{
    public const array FIELDS = ['cue_in', 'cue_out', 'fade_in', 'fade_out', 'cross_start_next', 'amplify'];

    /** Seconds to wait after AzuraCast has processed a file (its "mtime") before analysing it. */
    public const int SETTLE_DELAY = 60;

    public function __construct(
        private readonly Sql $sql
    ) {
    }

    /**
     * Files to analyse, oldest first.
     *
     * @param bool $existingToo Also files added before the plugin was activated (the "existing files" pass).
     * @param int[] $skipIds Files to leave aside (failed recently).
     *
     * @return list<array{id: int, path: string, length: float, size: int, mtime: int, uploaded_at: int}>
     */
    public function candidates(
        int $storageLocationId,
        array $settings,
        bool $existingToo,
        int $now,
        array $skipIds = [],
        int $limit = 25
    ): array {
        [$where, $params] = $this->conditions($storageLocationId, $settings, $existingToo, $skipIds);
        $where[] = 'sm.mtime <= ?';
        $params[] = $now - self::SETTLE_DELAY;

        $rows = $this->sql->fetchAll(
            'SELECT sm.id, sm.path, sm.length, sm.size, sm.mtime, sm.uploaded_at, sm.extra_metadata'
            . ' FROM station_media sm WHERE ' . implode(' AND ', $where)
            . ' ORDER BY sm.uploaded_at ASC, sm.id ASC LIMIT ' . max(1, $limit),
            $params
        );

        $result = [];
        foreach ($rows as $row) {
            // Second check in PHP, independent of the database's JSON functions.
            if (!self::isEmpty($row['extra_metadata'] ?? null)) {
                continue;
            }
            $result[] = [
                'id' => (int)$row['id'],
                'path' => (string)$row['path'],
                'length' => (float)$row['length'],
                'size' => (int)$row['size'],
                'mtime' => (int)$row['mtime'],
                'uploaded_at' => (int)$row['uploaded_at'],
            ];
        }

        return $result;
    }

    /** Number of files that still need an analysis (including those AzuraCast has just processed). */
    public function count(int $storageLocationId, array $settings, bool $existingToo, array $skipIds = []): int
    {
        [$where, $params] = $this->conditions($storageLocationId, $settings, $existingToo, $skipIds);
        $rows = $this->sql->fetchAll(
            'SELECT COUNT(*) AS n FROM station_media sm WHERE ' . implode(' AND ', $where),
            $params
        );

        return (int)($rows[0]['n'] ?? 0);
    }

    /**
     * Writes the values, only if the file was not processed again by AzuraCast in the meantime
     * (same mtime) and if its values are still all empty (nobody typed one meanwhile).
     * The audio file itself is not modified, and neither is its mtime.
     *
     * @param array<string, float> $values
     */
    public function write(int $mediaId, int $mtime, array $values): bool
    {
        $set = [];
        foreach (self::FIELDS as $field) {
            if (!isset($values[$field]) || !is_finite((float)$values[$field])) {
                throw new \InvalidArgumentException('Valeur manquante : ' . $field);
            }
            // Numeric literal (not a bound string) so that MariaDB stores a JSON number.
            $set[] = sprintf("'$.%s', %s", $field, self::number((float)$values[$field]));
        }

        $this->sql->ensureConnected();

        return $this->sql->execute(
            'UPDATE station_media sm SET sm.extra_metadata = JSON_SET('
            . "CASE WHEN JSON_TYPE(sm.extra_metadata) = 'OBJECT' THEN sm.extra_metadata ELSE '{}' END, "
            . implode(', ', $set) . ')'
            . ' WHERE sm.id = ? AND sm.mtime = ? AND ' . self::emptyCondition(),
            [$mediaId, $mtime]
        ) === 1;
    }

    /**
     * Folders of a media storage location, from the paths of its files (the storage itself is
     * never listed: with S3 that would mean listing the whole bucket). Each folder comes with the
     * number of files it holds, subfolders included.
     *
     * @return list<array{path: string, files: int}> Sorted like a tree ("A", "A/B", "B"…).
     */
    public function folders(int $storageLocationId): array
    {
        $rows = $this->sql->fetchAll(
            'SELECT path FROM station_media WHERE storage_location_id = ?',
            [$storageLocationId]
        );
        $counts = [];
        foreach ($rows as $row) {
            $parts = explode('/', (string)$row['path']);
            array_pop($parts); // file name
            $folder = '';
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }
                $folder = $folder === '' ? $part : $folder . '/' . $part;
                $counts[$folder] = ($counts[$folder] ?? 0) + 1;
            }
        }
        // Tree order: "/" sorts before any other character, so that "A/B" follows "A" directly.
        uksort($counts, static fn(string $a, string $b): int => strcmp(
            mb_strtolower(str_replace('/', "\x01", $a)),
            mb_strtolower(str_replace('/', "\x01", $b))
        ));
        $folders = [];
        foreach ($counts as $path => $files) {
            $folders[] = ['path' => (string)$path, 'files' => $files];
        }

        return $folders;
    }

    /**
     * Files to analyse for the end of the intro: no value (or an empty one) in the custom field
     * "intro_end", between 60 s and 8 min, oldest first.
     *
     * @param int[] $skipIds Files left aside (failed recently, or no voice found).
     *
     * @return list<array{id: int, path: string, length: float, size: int, mtime: int, uploaded_at: int,
     *     artist: string, title: string, album: string}>
     */
    public function introCandidates(
        int $storageLocationId,
        int $fieldId,
        array $settings,
        bool $existingToo,
        int $now,
        array $skipIds = [],
        int $limit = 25
    ): array {
        [$where, $params] = $this->conditions($storageLocationId, $settings, $existingToo, $skipIds, $fieldId);
        $where[] = 'sm.mtime <= ?';
        $params[] = $now - self::SETTLE_DELAY;

        return array_map(
            static fn(array $row): array => [
                'id' => (int)$row['id'],
                'path' => (string)$row['path'],
                'length' => (float)$row['length'],
                'size' => (int)$row['size'],
                'mtime' => (int)$row['mtime'],
                'uploaded_at' => (int)$row['uploaded_at'],
                'artist' => (string)($row['artist'] ?? ''),
                'title' => (string)($row['title'] ?? ''),
                'album' => (string)($row['album'] ?? ''),
            ],
            $this->sql->fetchAll(
                'SELECT sm.id, sm.path, sm.length, sm.size, sm.mtime, sm.uploaded_at, sm.artist, sm.title, sm.album'
                . ' FROM station_media sm WHERE '
                . implode(' AND ', $where) . ' ORDER BY sm.uploaded_at ASC, sm.id ASC LIMIT ' . max(1, $limit),
                $params
            )
        );
    }

    public function countIntro(int $storageLocationId, int $fieldId, array $settings, bool $existingToo, array $skipIds = []): int
    {
        [$where, $params] = $this->conditions($storageLocationId, $settings, $existingToo, $skipIds, $fieldId);
        $rows = $this->sql->fetchAll('SELECT COUNT(*) AS n FROM station_media sm WHERE ' . implode(' AND ', $where), $params);

        return (int)($rows[0]['n'] ?? 0);
    }

    /**
     * AzuraCast's custom field "intro_end" (shared by all stations), or null if it does not exist.
     *
     * @return ?array{id: int, name: string, auto_assign: ?string}
     */
    public function introField(): ?array
    {
        $rows = $this->sql->fetchAll(
            'SELECT id, name, auto_assign FROM custom_field WHERE short_name = ? ORDER BY id ASC LIMIT 1',
            [Settings::INTRO_FIELD]
        );
        if ($rows === []) {
            return null;
        }
        $autoAssign = trim((string)($rows[0]['auto_assign'] ?? ''));

        return [
            'id' => (int)$rows[0]['id'],
            'name' => (string)$rows[0]['name'],
            'auto_assign' => $autoAssign === '' ? null : $autoAssign,
        ];
    }

    /** Creates the custom field "intro_end" if it does not exist yet. */
    public function createIntroField(): array
    {
        $this->sql->execute(
            'INSERT INTO custom_field (name, short_name, auto_assign) SELECT ?, ?, NULL FROM DUAL'
            . ' WHERE NOT EXISTS (SELECT 1 FROM custom_field WHERE short_name = ?)',
            [Settings::INTRO_FIELD, Settings::INTRO_FIELD, Settings::INTRO_FIELD]
        );

        return $this->introField() ?? throw new \RuntimeException('Le champ « intro_end » n\'a pas pu être créé.');
    }

    /**
     * Writes "intro_end" (text, one decimal: "14.7"), only if the field is still empty for that
     * file and if AzuraCast has not processed the file again meanwhile (same mtime).
     */
    public function writeIntroEnd(int $mediaId, int $mtime, int $fieldId, float $value): bool
    {
        $text = self::number($value);
        $this->sql->ensureConnected();

        // An existing but empty value (field shown and left blank in AzuraCast).
        $updated = $this->sql->execute(
            'UPDATE station_media_custom_field f JOIN station_media sm ON sm.id = f.media_id'
            . " SET f.field_value = ? WHERE f.media_id = ? AND f.field_id = ? AND sm.mtime = ?"
            . " AND (f.field_value IS NULL OR f.field_value = '')",
            [$text, $mediaId, $fieldId, $mtime]
        );
        if ($updated > 0) {
            return true;
        }

        return $this->sql->execute(
            'INSERT INTO station_media_custom_field (media_id, field_id, field_value)'
            . ' SELECT sm.id, ?, ? FROM station_media sm WHERE sm.id = ? AND sm.mtime = ?'
            . ' AND NOT EXISTS (SELECT 1 FROM station_media_custom_field f WHERE f.media_id = sm.id AND f.field_id = ?)',
            [$fieldId, $text, $mediaId, $mtime, $fieldId]
        ) === 1;
    }

    /** Current cue_in of a file (0 if none). */
    public function cueIn(int $mediaId): float
    {
        $rows = $this->sql->fetchAll('SELECT extra_metadata FROM station_media WHERE id = ?', [$mediaId]);
        $data = json_decode((string)($rows[0]['extra_metadata'] ?? ''), true);
        $value = is_array($data) ? ($data['cue_in'] ?? null) : null;

        return is_numeric($value) ? max(0.0, (float)$value) : 0.0;
    }

    /**
     * Current state of some files for the intro: [id => [mtime, has intro_end]] (deleted files missing).
     *
     * @param int[] $ids
     * @return array<string, array{mtime: int, filled: bool}>
     */
    public function introStatus(array $ids, int $fieldId): array
    {
        $list = self::intList($ids);
        if ($list === '') {
            return [];
        }
        $rows = $this->sql->fetchAll(
            'SELECT sm.id, sm.mtime, (SELECT COUNT(*) FROM station_media_custom_field f WHERE f.media_id = sm.id'
            . " AND f.field_id = ? AND f.field_value IS NOT NULL AND f.field_value <> '') AS filled"
            . ' FROM station_media sm WHERE sm.id IN (' . $list . ')',
            [$fieldId]
        );
        $status = [];
        foreach ($rows as $row) {
            $status[(string)$row['id']] = ['mtime' => (int)$row['mtime'], 'filled' => (int)$row['filled'] > 0];
        }

        return $status;
    }

    /** True if none of the six custom cue values is set (raw JSON of station_media.extra_metadata). */
    public static function isEmpty(mixed $rawJson): bool
    {
        if ($rawJson === null || $rawJson === '') {
            return true;
        }
        $data = is_array($rawJson) ? $rawJson : json_decode((string)$rawJson, true);
        if (!is_array($data)) {
            return true;
        }
        foreach (self::FIELDS as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null && $value !== '') {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: string[], 1: array} */
    /**
     * @param ?int $introFieldId Null: files without cue values. Otherwise: files without "intro_end"
     *     (that custom field's ID), at least 60 s long.
     */
    private function conditions(
        int $storageLocationId,
        array $settings,
        bool $existingToo,
        array $skipIds,
        ?int $introFieldId = null
    ): array {
        $where = ['sm.storage_location_id = ?', 'sm.length > ?', 'sm.length <= ?'];
        $params = [$storageLocationId];
        if ($introFieldId === null) {
            $params[] = 0;
            $where[] = self::emptyCondition();
        } else {
            $where[1] = 'sm.length >= ?';
            $params[] = IntroDetector::MIN_DURATION;
            $where[] = self::introEmptyCondition();
        }
        $params[] = Settings::MAX_DURATION;
        if ($introFieldId !== null) {
            $params[] = $introFieldId;
        }

        if (!$existingToo) {
            $where[] = 'sm.uploaded_at >= ?';
            $params[] = max(1, (int)($introFieldId === null ? $settings['activated_at'] : $settings['intro_activated_at']));
        }

        $skip = self::intList($skipIds);
        if ($skip !== '') {
            $where[] = 'sm.id NOT IN (' . $skip . ')';
        }

        // Excluded folders, subfolders included. Compared like AzuraCast's database compares paths
        // (case-insensitive with its default collation).
        foreach (Settings::folders($settings['excluded_folders'] ?? []) as $folder) {
            $where[] = "sm.path NOT LIKE ? ESCAPE '!'";
            $params[] = strtr($folder, ['!' => '!!', '%' => '!%', '_' => '!_']) . '/%';
        }

        return [$where, $params];
    }

    /** No non-empty "intro_end" for the file (the field's ID is the next parameter). */
    private static function introEmptyCondition(): string
    {
        return 'NOT EXISTS (SELECT 1 FROM station_media_custom_field f WHERE f.media_id = sm.id'
            . " AND f.field_id = ? AND f.field_value IS NOT NULL AND f.field_value <> '')";
    }

    private static function emptyCondition(): string
    {
        $checks = array_map(
            static fn(string $field): string => sprintf(
                "COALESCE(JSON_TYPE(JSON_EXTRACT(sm.extra_metadata, '$.%s')), 'NULL') = 'NULL'",
                $field
            ),
            self::FIELDS
        );

        return '(sm.extra_metadata IS NULL OR JSON_TYPE(sm.extra_metadata) <> \'OBJECT\' OR ('
            . implode(' AND ', $checks) . '))';
    }

    private static function intList(array $ids): string
    {
        $ids = array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));

        return implode(',', $ids);
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.1F', $value), '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }
}
