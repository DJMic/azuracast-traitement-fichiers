<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use RuntimeException;
use Throwable;

/**
 * Start of the singing from the synchronized lyrics of LRCLIB (https://lrclib.net), a free and open
 * lyrics database, used without an API key.
 *
 * Only the artist, title, album and duration of the file are sent. LRCLIB returns lyrics only if
 * their duration matches the file within 2 seconds, so the timestamps belong to the same version
 * of the song. The start of the singing is the timestamp of the first line holding real words:
 * lines made only of vocables ("la la la", "oh oh", "yeah"…), empty lines, "♪" and credits are
 * skipped.
 */
final class Lrclib
{
    public const string URL = 'https://lrclib.net/api/get';

    /**
     * Pause between two requests: one at a time, and at most about 43 per minute (anonymous
     * clients are allowed about 45 per minute).
     */
    private const float PAUSE = 1.4;

    /**
     * Vocables (sung syllables without meaning). Only interjections that are not common words in
     * French or English: "la", "na", "oh"… are vocables, "tu", "de", "do" or "papa" are not.
     */
    private const array VOCABLES = [
        'la', 'na', 'da', 'ba', 'sha', 'doo', 'dum', 'dee', 'bam', 'bop', 'pam', 'pom', 'tralala',
        'oh', 'ah', 'eh', 'uh', 'ooh', 'aah', 'oho', 'aha', 'ohe', 'hoo', 'woo', 'wooh', 'whoo',
        'yeah', 'yeh', 'yea', 'yah', 'hey', 'hei', 'ho', 'whoa', 'woah', 'wo', 'woh', 'yo', 'ay', 'ey', 'oy',
        'mm', 'mmm', 'hm', 'hmm', 'mhm', 'uhu', 'uhuh', 'aw', 'ow',
    ];

    /** Repeated syllables written as one word: "lalala", "nanana", "ohoh", "dadada", "heyhey". */
    private const string REPEATED = '/^(?:la|na|da|ba|doo|du|di|dee|oh|ah|ho|hey|yeah|wo|woah|whoa|sha|pom|pam|bam)(?:la|na|da|ba|doo|du|di|dee|oh|ah|ho|hey|yeah|wo|woah|whoa|sha|pom|pam|bam)+$/';

    /** Credits written as lyrics lines ("Written by …", "Paroles : …"), not lyrics that contain those words. */
    private const string CREDITS = '/^\s*(?:(?:lyrics|music|words|paroles|musique|texte|auteurs?|compositeurs?|arrangements?|producers?|réalisation)\s*[:：]|(?:written|composed|produced|arranged|lyrics)\s+by\b)|作词|作曲|编曲/iu';

    private ?Client $client = null;
    private float $lastRequest = 0.0;

    /**
     * @param ?callable(array<string, string|int>): array{status: int, body: string, retry_after?: int} $transport
     *     Tests only: replaces the HTTP request (and $pause shortens the wait between requests).
     */
    public function __construct(
        private readonly mixed $transport = null,
        private readonly float $pause = self::PAUSE
    ) {
    }

    /**
     * Looks a file up. The album is tried first (recommended by LRCLIB), then without it, because
     * the album name of a file often differs from LRCLIB's (compilation, "Remastered"…).
     *
     * @return array{found: bool, instrumental: bool, start: ?float, line: ?string}
     *     found = LRCLIB knows the song with synchronized lyrics (or knows it is instrumental);
     *     start = start of the singing in seconds (null for an instrumental).
     *
     * @throws LrclibUnavailable When LRCLIB cannot answer now (network, rate limit, server error).
     */
    public function lookup(string $artist, string $title, string $album, float $duration): array
    {
        $artist = trim($artist);
        $title = trim($title);
        $notFound = ['found' => false, 'instrumental' => false, 'start' => null, 'line' => null];
        if ($artist === '' || $title === '' || $duration < 1 || $duration > 3600) {
            return $notFound;
        }

        $base = ['track_name' => $title, 'artist_name' => $artist, 'duration' => (int)round($duration)];
        $attempts = trim($album) !== '' ? [$base + ['album_name' => trim($album)], $base] : [$base];
        foreach ($attempts as $query) {
            $record = $this->get($query);
            if ($record === null) {
                continue;
            }
            if (!empty($record['instrumental'])) {
                return ['found' => true, 'instrumental' => true, 'start' => null, 'line' => null];
            }
            $synced = $record['syncedLyrics'] ?? null;
            if (!is_string($synced) || trim($synced) === '') {
                continue; // plain lyrics only: no timing
            }
            $first = self::firstSungLine($synced);
            if ($first !== null) {
                return ['found' => true, 'instrumental' => false, 'start' => $first['time'], 'line' => $first['text']];
            }
        }

        return $notFound;
    }

    /**
     * First line of LRC lyrics holding real words (at least two), with its time in seconds.
     *
     * @return ?array{time: float, text: string}
     */
    public static function firstSungLine(string $lrc): ?array
    {
        $offset = 0.0;
        if (preg_match('/^\[offset:\s*([+-]?\d+)\s*\]/mi', $lrc, $m)) {
            $offset = (int)$m[1] / 1000; // positive: lyrics shown earlier
        }

        $lines = [];
        foreach (preg_split('/\R/u', $lrc) ?: [] as $raw) {
            if (!preg_match_all('/\[(\d{1,3}):(\d{1,2}(?:[.:]\d{1,3})?)\]/', $raw, $stamps, PREG_SET_ORDER)) {
                continue;
            }
            $text = trim((string)preg_replace('/\[[^\]]*\]|<\d{1,3}:\d{1,2}(?:[.:]\d{1,3})?>/', '', $raw));
            foreach ($stamps as $stamp) {
                $time = (int)$stamp[1] * 60 + (float)str_replace(':', '.', $stamp[2]) - $offset;
                $lines[] = ['time' => max(0.0, $time), 'text' => $text];
            }
        }
        usort($lines, static fn(array $a, array $b): int => $a['time'] <=> $b['time']);

        foreach ($lines as $i => $line) {
            if (self::realWords($line['text']) < 2) {
                continue;
            }
            // Title or credits put at 0:00 by some contributors, before the real lyrics.
            if (preg_match(self::CREDITS, $line['text'])) {
                continue;
            }
            if ($line['time'] < 0.5 && isset($lines[$i + 1]) && $lines[$i + 1]['time'] > 5.0
                && (str_contains($line['text'], ' - ') || str_contains($line['text'], ' – '))) {
                continue;
            }

            return ['time' => round($line['time'], 2), 'text' => $line['text']];
        }

        return null;
    }

    /** Number of real (non-vocable) words in a line; words in parentheses (backing vocals) excluded. */
    public static function realWords(string $text): int
    {
        $text = (string)preg_replace('/\([^)]*\)/u', ' ', $text);
        $count = 0;
        foreach (preg_split('/[^\p{L}\p{N}\']+/u', mb_strtolower($text)) ?: [] as $word) {
            $word = trim($word, "'");
            if ($word === '' || !preg_match('/\p{L}/u', $word)) {
                continue;
            }
            if (!self::isVocable($word)) {
                $count++;
            }
        }

        return $count;
    }

    public static function isVocable(string $word): bool
    {
        $plain = self::withoutAccents(mb_strtolower($word));
        if (in_array($plain, self::VOCABLES, true) || preg_match(self::REPEATED, $plain)) {
            return true;
        }
        // Stretched syllables: "ooooh", "laaaa", "yeaaah", "mmmmm" (a letter written 3 times or more).
        if (preg_match('/(.)\1\1/u', $plain)) {
            $collapsed = (string)preg_replace('/(.)\1+/u', '$1', $plain);

            return in_array($collapsed, self::VOCABLES, true) || in_array($collapsed, ['o', 'a', 'm', 'oh', 'ah'], true)
                || (bool)preg_match(self::REPEATED, $collapsed);
        }

        return false;
    }

    private static function withoutAccents(string $text): string
    {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return is_string($converted) && $converted !== '' ? strtolower($converted) : $text;
    }

    /** @return ?array<string, mixed> The record, or null if LRCLIB does not know the song. */
    private function get(array $query): ?array
    {
        $wait = $this->lastRequest + $this->pause - microtime(true);
        if ($wait > 0) {
            usleep((int)($wait * 1_000_000));
        }
        $this->lastRequest = microtime(true);

        $response = $this->transport !== null ? ($this->transport)($query) : $this->http($query);
        if ($response['status'] === 404) {
            return null;
        }
        if ($response['status'] === 429 || $response['status'] >= 500 || $response['status'] === 0) {
            throw new LrclibUnavailable(
                'LRCLIB indisponible pour l\'instant (code ' . $response['status'] . ').',
                (int)($response['retry_after'] ?? 0)
            );
        }
        if ($response['status'] !== 200) {
            return null; // 400 (bad parameters)…: treated as "not found"
        }
        $data = json_decode($response['body'], true);

        return is_array($data) ? $data : null;
    }

    /** @return array{status: int, body: string, retry_after: int} */
    private function http(array $query): array
    {
        $this->client ??= new Client([
            'timeout' => 15,
            'connect_timeout' => 5,
            'http_errors' => false,
            'headers' => [
                // LRCLIB asks clients to name themselves.
                'User-Agent' => 'AzuraCast Traitement Fichiers ' . Plugin::version()
                    . ' (https://github.com/DJMic/azuracast-traitement-fichiers)',
                'Accept' => 'application/json',
            ],
        ]);
        try {
            $response = $this->client->get(self::URL, ['query' => $query]);
        } catch (ConnectException | RequestException $e) {
            return ['status' => 0, 'body' => '', 'retry_after' => 0];
        } catch (Throwable $e) {
            throw new RuntimeException('LRCLIB : ' . $e->getMessage(), 0, $e);
        }

        return [
            'status' => $response->getStatusCode(),
            'body' => (string)$response->getBody(),
            'retry_after' => (int)$response->getHeaderLine('Retry-After'),
        ];
    }
}
