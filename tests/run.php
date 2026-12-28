<?php

declare(strict_types=1);

// Standalone tests: php tests/run.php
//  - settings and analysis: always (the analysis needs ffmpeg/ffprobe);
//  - database and background processing: when a MariaDB/MySQL test database is available
//    (TF_TEST_DSN, TF_TEST_USER, TF_TEST_PASSWORD; default: mysql:host=127.0.0.1;dbname=tf, tf/tf).
//    The tables of that database are dropped and recreated.

require __DIR__ . '/stubs.php';
foreach (['Plugin', 'Shell', 'Settings', 'Store', 'Analyzer', 'IntroDetector', 'LrclibUnavailable', 'Lrclib', 'Sql', 'MediaFinder', 'DbalSql', 'Processor'] as $class) {
    require __DIR__ . '/../src/Service/' . $class . '.php';
}

use App\Cache\MediaListCache;
use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\Repository\StorageLocationRepository;
use App\Entity\Station;
use App\Entity\StationBackendConfiguration;
use App\Entity\StorageLocation;
use App\Entity\StorageLocationAdapterKind;
use App\Environment;
use App\Flysystem\ExtendedFilesystemInterface;
use App\MessageQueue\QueueManagerInterface;
use App\MessageQueue\QueueNames;
use Plugin\AzuracastTraitementFichiers\Service\Analyzer;
use Plugin\AzuracastTraitementFichiers\Service\IntroDetector;
use Plugin\AzuracastTraitementFichiers\Service\Lrclib;
use Plugin\AzuracastTraitementFichiers\Service\LrclibUnavailable;
use Plugin\AzuracastTraitementFichiers\Service\MediaFinder;
use Plugin\AzuracastTraitementFichiers\Service\Processor;
use Plugin\AzuracastTraitementFichiers\Service\Settings;
use Plugin\AzuracastTraitementFichiers\Service\Shell;
use Plugin\AzuracastTraitementFichiers\Service\Sql;
use Plugin\AzuracastTraitementFichiers\Service\Store;
use Psr\Log\LoggerInterface;

$failures = 0;
function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual !== $expected) {
        $failures++;
        echo "ÉCHEC  $label\n  attendu : " . var_export($expected, true) . "\n  obtenu  : " . var_export($actual, true) . "\n";
    } else {
        echo "ok     $label\n";
    }
}
function near(string $label, float $actual, float $expected, float $tolerance): void
{
    check($label . " (≈ $expected ± $tolerance, obtenu $actual)", abs($actual - $expected) <= $tolerance, true);
}
function throws(string $label, callable $fn, string $contains = ''): void
{
    try {
        $fn();
        check($label, 'pas d\'exception', 'exception');
    } catch (Throwable $e) {
        check($label . ($contains !== '' ? " [$contains]" : ''), $contains === '' || str_contains($e->getMessage(), $contains), true);
    }
}

$work = sys_get_temp_dir() . '/tf-tests-' . getmypid();
@mkdir($work, 0777, true);
register_shutdown_function(static function () use ($work): void {
    exec('rm -rf ' . escapeshellarg($work));
});

function ffmpeg(string $output, string ...$args): string
{
    global $work;
    $file = $work . '/' . $output;
    $result = Shell::run(['ffmpeg', '-v', 'error', '-y', ...$args, $file], 60);
    if ($result['code'] !== 0) {
        throw new RuntimeException('ffmpeg : ' . $result['err']);
    }

    return $file;
}

/** Pink noise of $seconds after $silence seconds of silence. */
function noise(string $name, float $silence, float $seconds, string $extra = ''): string
{
    $noise = "anoisesrc=d=$seconds:c=pink:a=0.2:r=44100:seed=7";
    if ($silence <= 0) {
        return ffmpeg($name, '-f', 'lavfi', '-i', $noise . $extra, '-ac', '2');
    }

    return ffmpeg(
        $name,
        '-f', 'lavfi', '-i', "anullsrc=r=44100:cl=stereo:d=$silence",
        '-f', 'lavfi', '-i', $noise,
        '-filter_complex', "[1]aformat=channel_layouts=stereo$extra" . "[s];[0][s]concat=n=2:v=0:a=1"
    );
}

/** Wide stereo "instrumental" bed (decorrelated left/right), WAV. */
function bed(string $name, float $seconds, float $level): string
{
    return ffmpeg(
        $name,
        '-f', 'lavfi', '-i', "anoisesrc=d=$seconds:c=pink:a=$level:r=44100:seed=11",
        '-f', 'lavfi', '-i', "anoisesrc=d=$seconds:c=pink:a=$level:r=44100:seed=12",
        '-filter_complex', '[0][1]join=inputs=2:channel_layout=stereo',
        '-c:a', 'pcm_s16le'
    );
}

/** Song: wide bed, and a centred "voice" (sung-like tone with vibrato) from $voiceAt seconds. */
function song(string $name, float $seconds, ?float $voiceAt): string
{
    $bed = bed('bed-' . $seconds . '.wav', $seconds, 0.06);
    if ($voiceAt === null) {
        return $bed;
    }
    $ms = (int)round($voiceAt * 1000);

    return ffmpeg(
        $name,
        '-i', $bed,
        '-f', 'lavfi', '-i', "sine=f=520:d=$seconds:r=44100",
        '-filter_complex', "[1]vibrato=f=5:d=0.5,tremolo=f=3:d=0.4,volume=0.35,aformat=channel_layouts=stereo,adelay=$ms:all=1,atrim=end={$seconds}[v];[0][v]amix=inputs=2:normalize=0",
        '-t', (string)$seconds
    );
}

// --- Settings ---------------------------------------------------------------------------------
$defaults = Settings::defaults();
check('défauts : -28 / -28 / -5, désactivé', [$defaults['cue_in_threshold'], $defaults['cue_out_threshold'], $defaults['cross_threshold'], $defaults['enabled']], [-28.0, -28.0, -5.0, false]);

$saved = Settings::fromInput(
    ['enabled' => true, 'cue_in_threshold' => '-30,5', 'cue_out_threshold' => -40, 'cross_threshold' => '-6', 'excluded_folders' => ['/JINGLES/', 'jingles/Noël', 'Pubs', 5, '../x', '']],
    $defaults,
    1000
);
check('saisie : virgule acceptée', $saved['cue_in_threshold'], -30.5);
check('saisie : répertoires nettoyés, sous-répertoires d\'un répertoire exclu retirés', $saved['excluded_folders'], ['JINGLES', 'Pubs']);
check('première activation mémorisée', $saved['activated_at'], 1000);
$again = Settings::fromInput(['enabled' => false, 'cue_in_threshold' => -28, 'cue_out_threshold' => -28, 'cross_threshold' => -5], $saved, 2000);
$again = Settings::fromInput(['enabled' => true, 'cue_in_threshold' => -28, 'cue_out_threshold' => -28, 'cross_threshold' => -5], $again, 3000);
check('réactivation : la date de première activation est gardée', $again['activated_at'], 1000);
throws('seuil hors limites refusé', fn() => Settings::fromInput(['cue_in_threshold' => -80, 'cue_out_threshold' => -28, 'cross_threshold' => -5], $defaults, 1), 'entre');
throws('seuil non numérique refusé', fn() => Settings::fromInput(['cue_in_threshold' => 'abc', 'cue_out_threshold' => -28, 'cross_threshold' => -5], $defaults, 1), 'nombre');
throws('seuil de fondu sous le seuil de fin refusé', fn() => Settings::fromInput(['cue_in_threshold' => -28, 'cue_out_threshold' => -28, 'cross_threshold' => -30], $defaults, 1), 'plus élevé');
check('intro : désactivée par défaut, marge 0,5 s, LRCLIB activé, points de cue activés', [$defaults['intro_enabled'], $defaults['intro_margin'], $defaults['intro_lrclib'], $defaults['cue_enabled']], [false, 0.5, true, true]);
check('intro : pas de date d\'activation tant qu\'elle est éteinte', $saved['intro_activated_at'], 0);
$withIntro = Settings::fromInput(['enabled' => true, 'cue_enabled' => false, 'intro_enabled' => true, 'intro_margin' => '1,5', 'cue_in_threshold' => -28, 'cue_out_threshold' => -28, 'cross_threshold' => -5], $saved, 5000);
check('intro : activée, marge à virgule, points de cue éteints', [$withIntro['intro_enabled'], $withIntro['intro_margin'], $withIntro['cue_enabled'], $withIntro['intro_activated_at'], $withIntro['activated_at']], [true, 1.5, false, 5000, 1000]);
throws('marge hors limites refusée', fn() => Settings::fromInput(['intro_margin' => 9, 'cue_in_threshold' => -28, 'cue_out_threshold' => -28, 'cross_threshold' => -5], $defaults, 1), 'Marge');
check('fichier abîmé : valeurs par défaut', Settings::withDefaults(['cue_in_threshold' => 'n', 'excluded_folders' => 'x'])['cue_in_threshold'], -28.0);

// --- Store ------------------------------------------------------------------------------------
$store = new Store();
$configDir = $work . '/station1/config';
check('réglages absents : défauts', $store->readSettings($configDir), $defaults);
$store->writeSettings($configDir, $saved);
check('réglages relus', $store->readSettings($configDir), $saved);
$store->updateState($configDir, fn(array $s): array => ['backfill' => true, 'failures' => ['12' => ['mtime' => 5, 'count' => 1, 'next_at' => 9, 'error' => 'x']]] + $s);
check('état relu', $store->readState($configDir)['failures']['12']['count'], 1);
check('blocage : échec récent', Processor::blockedIds($store->readState($configDir), 5), [12]);
check('blocage : délai passé', Processor::blockedIds($store->readState($configDir), 10), []);

// --- Analysis ---------------------------------------------------------------------------------
$settings = Settings::defaults();
$analyzer = new Analyzer();

// Precise cue_in: where the sound crosses the threshold, to 10 ms, whatever the leading silence
// (including within the first 0.4 s, and after a long silent intro).
// Written with one decimal, rounded down: never after the start of the sound.
foreach ([[0.0, 0.0], [0.15, 0.1], [0.27, 0.2], [0.5, 0.5], [1.0, 1.0], [2.0, 2.0], [33.33, 33.3]] as [$silence, $expected]) {
    $file = noise("silence-$silence.mp3", $silence, $silence > 30 ? 5 : 20);
    $result = $analyzer->analyse($file, $settings, 4.0, null);
    check("cue_in après $silence s de silence, arrondi vers le bas", $result['values']['cue_in'], $expected);
    check("une seule décimale partout ($silence s)", array_filter($result['values'], static fn(float $v): bool => abs($v * 10 - round($v * 10)) > 1e-9), []);
    check("cue_in après $silence s : jamais après le début du son, au plus 0,09 s avant", $result['values']['cue_in'] <= $silence + 0.005 && $silence - $result['values']['cue_in'] < 0.1, true);
    check("fade_in = 0 ($silence s)", $result['values']['fade_in'], 0.0);
}

// Loudness and gain: -14 LUFS target, one decimal.
$file = noise('gain.flac', 0, 30);
$result = $analyzer->analyse($file, $settings, 4.0, null);
$reference = Shell::run(['ffmpeg', '-nostdin', '-hide_banner', '-i', $file, '-af', 'ebur128', '-f', 'null', '-'], 60)['err'];
preg_match_all('/I:\s+(-?[\d.]+) LUFS/', $reference, $m);
$integrated = (float)end($m[1]);
near('sonie mesurée = sonie intégrée EBU R128 de FFmpeg', $result['lufs'], $integrated, 0.15);
check('amplify = -14 - sonie, arrondi à 0,1 dB', $result['values']['amplify'], round(-14.0 - $result['lufs'], 1));
check('amplify : un chiffre après la virgule', round($result['values']['amplify'], 1) === $result['values']['amplify'], true);

// Gradual start (3 s fade-in): cue_in where the fade crosses the threshold, not at the first sample.
$fadeIn = $analyzer->analyse(noise('fade-in.flac', 1.0, 20, ',afade=t=in:d=3'), $settings, 4.0, null)['values']['cue_in'];
check("début progressif : cue_in pendant la montée ($fadeIn s)", $fadeIn > 1.05 && $fadeIn < 2.0, true);

// 10 ms blocks: a single loud block after silence.
$pcm = str_repeat(pack('g', 0.0), 480 * 2 * 7) . str_repeat(pack('g2', 0.5, -0.5), 480) . str_repeat(pack('g', 0.0), 480 * 2 * 3);
near('blocs de 10 ms : premier bloc fort à 0,07 s', (float)Analyzer::firstBlockAbove($pcm, 2, -30.0), 0.07, 0.0001);
check('blocs de 10 ms : rien au-dessus du seuil', Analyzer::firstBlockAbove(str_repeat(pack('g', 0.0), 9600), 2, -30.0), null);

// Fade-out: a long fade at the end, capped by the station's crossfade duration.
$file = noise('fade.mp3', 0.0, 40, ',afade=t=out:st=28:d=12');
$result = $analyzer->analyse($file, $settings, 4.0, null);
$v = $result['values'];
check('point de fondu trouvé', $result['cross_found'], true);
check('fade_out plafonné à 4 s', $v['fade_out'], 4.0);
near('cross_start_next = cue_out - fade_out', $v['cross_start_next'], $v['cue_out'] - $v['fade_out'], 0.011);
check('cue_out avant la fin du fichier', $v['cue_out'] < 40.0, true);
$wide = $analyzer->analyse($file, $settings, 30.0, null)['values'];
check('sans plafond, le fondu est plus long', $wide['fade_out'] > 4.0, true);

// Abrupt end: no fade.
$file = noise('abrupt.mp3', 0.0, 20);
$v = $analyzer->analyse($file, $settings, 4.0, null)['values'];
check('fin franche : cue_out ≈ fin du son', abs($v['cue_out'] - 20.0) < 0.5, true);
check('fin franche : cross_start_next ≤ cue_out', $v['cross_start_next'] <= $v['cue_out'], true);

// Duration known by AzuraCast shorter than the computed cue_out: cue_out is clamped.
$clamped = Analyzer::toValues(['cue_in' => 0.4, 'cue_out' => 200.6, 'fade_out' => 4.0, 'amplify' => -4.66], 200.0);
check('cue_out ramené à la durée connue d\'AzuraCast', [$clamped['cue_out'], $clamped['fade_out'], $clamped['cross_start_next']], [200.0, 3.4, 196.6]);
check('arrondis', [$clamped['cue_in'], $clamped['amplify']], [0.4, -4.7]);
$rounded = Analyzer::toValues(['cue_in' => 0.37, 'cue_out' => 180.21, 'fade_out' => 3.98, 'amplify' => 2.04], 190.0);
check('cue_in vers le bas, cue_out vers le haut, fondu vers le bas', [$rounded['cue_in'], $rounded['cue_out'], $rounded['fade_out'], $rounded['cross_start_next'], $rounded['amplify']], [0.3, 180.3, 3.9, 176.4, 2.0]);
$exact = Analyzer::toValues(['cue_in' => 0.3, 'cue_out' => 180.2, 'fade_out' => 4.0, 'amplify' => 2.0], 190.0);
check('valeurs déjà au dixième inchangées', [$exact['cue_in'], $exact['cue_out'], $exact['fade_out']], [0.3, 180.2, 4.0]);
$atEnd = Analyzer::toValues(['cue_in' => 0.0, 'cue_out' => 200.6, 'fade_out' => 4.0, 'amplify' => 0.0], 200.03);
check('cue_out jamais au-delà de la durée d\'AzuraCast (200,03 → 200,0)', [$atEnd['cue_out'], $atEnd['fade_out'], $atEnd['cross_start_next']], [200.0, 3.4, 196.6]);

// Silence and unreadable files.
throws('fichier silencieux refusé', fn() => $analyzer->analyse(ffmpeg('silent.mp3', '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo:d=10'), $settings, 4.0, null), 'silencieux');
file_put_contents($work . '/broken.mp3', str_repeat('not audio', 1000));
throws('fichier illisible refusé', fn() => $analyzer->analyse($work . '/broken.mp3', $settings, 4.0, null));

// Same algorithm as Liquidsoap on a crafted frame list (100 ms frames, integrated -10 LUFS).
$frames = [];
for ($i = 0; $i < 100; $i++) {
    $t = round($i / 10, 1);
    $level = match (true) {
        $i < 3 => -120.691,  // FFmpeg placeholders
        $i < 12 => -70.0,    // silence until 1.2 s
        $i < 80 => -10.0,    // music
        $i < 90 => -25.0,    // fading: below cross (-15) but above cue_out (-38)
        default => -80.0,    // silence
    };
    $frames[] = ['t' => $t, 'M' => $level, 'I' => -10.0];
}
$computed = Analyzer::compute($frames, 10.0, $settings, 6.0);
check('liste construite : cue_in = mesure précédant le son', $computed['cue_in'], 1.1);
check('liste construite : cue_out = mesure suivant le dernier son', $computed['cue_out'], 9.0);
check('liste construite : point de fondu après la dernière mesure forte', $computed['cross_start_next'], 8.0);
check('liste construite : fade_out', $computed['fade_out'], 1.0);
check('liste construite : amplify', $computed['amplify'], -4.0);

// --- Intro detection ------------------------------------------------------------------------------
$detector = new IntroDetector();
foreach ([[3.25, 3.25], [8.0, 8.0], [15.5, 15.5], [31.0, 31.0]] as [$at, $expected]) {
    near("début de la voix à $at s", (float)$detector->detect(song("voice-$at.mp3", 70, $at)), $expected, 0.26);
}
check('voix dès le début : début à 0', $detector->detect(song('voice-0.mp3', 70, 0.0)), 0.0);
check('fichier très calme dans la bande de la voix : aucune voix', $detector->detect(bed('quiet.wav', 70, 0.06)), null);
$silentStart = ffmpeg('silence2-voice8.mp3', '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo:d=2', '-i', song('voice-8b.mp3', 68, 8.0), '-filter_complex', '[0][1]concat=n=2:v=0:a=1');
near('analyse depuis le début du fichier (2 s de silence + voix à 8 s)', (float)$detector->detect($silentStart), 10.0, 0.26);
$mono = ffmpeg('voice-8-mono.mp3', '-i', song('voice-8c.mp3', 70, 8.0), '-ac', '1');
near('fichier mono', (float)$detector->detect($mono), 8.0, 0.26);
check('intro_end = voix - marge, au dixième vers le bas', IntroDetector::introEnd(15.5, 0.8, 0.0), 14.7);
check('intro_end jamais avant le cue_in', IntroDetector::introEnd(3.0, 0.8, 4.3), 4.3);
check('intro_end jamais négatif', IntroDetector::introEnd(0.25, 0.8, 0.0), 0.0);
throws('moins de 2 s analysées : refusé', fn() => IntroDetector::onset(array_fill(0, 5, ['mid' => 0.1, 'side' => 0.0, 'zcr' => 0.1])), 'trop court');

// Short vocal bursts in the intro (1.2 s at 4, 7 and 10 s), real singing from 20 s.
$bed = bed('bed-bursts.wav', 80, 0.06);
$bursts = ffmpeg(
    'bursts.mp3',
    '-i', $bed,
    '-f', 'lavfi', '-i', 'sine=f=520:d=80:r=44100',
    '-filter_complex', "[1]vibrato=f=5:d=0.5,tremolo=f=3:d=0.4,volume=0.35,aformat=channel_layouts=stereo,"
        . "volume='if(between(t,4,5.2)+between(t,7,8.2)+between(t,10,11.2)+gte(t,20),1,0)':eval=frame[v];[0][v]amix=inputs=2:normalize=0",
    '-t', '80'
);
near('apparitions brèves ignorées : le chant continu commence à 20 s', (float)$detector->detect($bursts), 20.0, 0.26);
near('voix tardive (52 s) trouvée dans les 75 s analysées', (float)$detector->detect(song('voice-52.mp3', 80, 52.0)), 52.0, 0.26);

// --- LRCLIB ------------------------------------------------------------------------------------
check('vocalises : « la la la », « oh oh oh, yeah », « Nananana, hey! », « Ooooh, laaaa »', array_map([Lrclib::class, 'realWords'], ['La la la la', 'Oh oh oh, yeah', 'Nananana, hey!', 'Ooooh, laaaa']), [0, 0, 0, 0]);
check('vrais mots courts gardés : « Tu es là », « Do you love me », « Papa was a rolling stone »', array_map([Lrclib::class, 'realWords'], ['Tu es là', 'Do you love me', 'Papa was a rolling stone']), [2, 4, 5]);
check('chœurs entre parenthèses ignorés', Lrclib::realWords('Mmmm (baby, baby) yeah'), 0);
$lrc = "[ar:Artiste]\n[offset:+200]\n[00:00.00] Artiste - Titre\n[00:12.40] Oh oh oh\n[00:15.10] (La la) la la la\n[00:18.75] Tu es là, mon amour\n[00:22.00] Encore une fois";
check('première ligne chantée : vocalises, titre à 0:00 et décalage LRC pris en compte', Lrclib::firstSungLine($lrc), ['time' => 18.55, 'text' => 'Tu es là, mon amour']);
check('lignes ♪ et vides ignorées, horodatages multiples triés', Lrclib::firstSungLine("[00:00.00] ♪\n[00:03.00]\n[01:02.5][02:30.10] Refrain plus tard\n[00:44.20] Première vraie phrase chantée")['time'], 44.2);
check('crédits ignorés', Lrclib::firstSungLine("[00:01.00] Written by: Someone Else\n[00:02.00] Paroles : Quelqu'un\n[00:09.12] Hello darkness my old friend")['time'], 9.12);
check('paroles contenant « paroles » gardées', Lrclib::firstSungLine("[00:31.50] Paroles, paroles, paroles\n[00:40.00] Encore des mots")['time'], 31.5);
check('aucune vraie parole : rien', Lrclib::firstSungLine("[00:10.00] La la la\n[00:20.00] Oh oh"), null);

$calls = [];
$fake = static function (array $query) use (&$calls): array {
    $calls[] = $query;
    $json = static fn(array $data): array => ['status' => 200, 'body' => json_encode($data)];

    return match ($query['track_name']) {
        'Avec album' => isset($query['album_name'])
            ? $json(['instrumental' => false, 'syncedLyrics' => "[00:21.30] Les vraies paroles commencent"])
            : ['status' => 404, 'body' => ''],
        'Sans album' => isset($query['album_name'])
            ? ['status' => 404, 'body' => '']
            : $json(['instrumental' => false, 'syncedLyrics' => "[00:05.00] Na na na\n[00:12.30] Voici le premier couplet"]),
        'Paroles simples' => $json(['instrumental' => false, 'syncedLyrics' => null, 'plainLyrics' => 'Pas de minutage']),
        'Instru' => $json(['instrumental' => true, 'syncedLyrics' => null, 'plainLyrics' => null]),
        'Panne' => ['status' => 429, 'body' => '', 'retry_after' => 30],
        default => ['status' => 404, 'body' => ''],
    };
};
$lrclib = new Lrclib($fake, 0.0);
check('LRCLIB : trouvé avec l\'album', $lrclib->lookup('Artiste', 'Avec album', 'Album', 200.4), ['found' => true, 'instrumental' => false, 'start' => 21.3, 'line' => 'Les vraies paroles commencent']);
check('LRCLIB : durée envoyée en secondes entières', $calls[0]['duration'], 200);
check('LRCLIB : trouvé sans l\'album (2e essai)', $lrclib->lookup('Artiste', 'Sans album', 'Compilation', 200)['start'], 12.3);
check('LRCLIB : paroles non synchronisées = introuvable', $lrclib->lookup('Artiste', 'Paroles simples', '', 200)['found'], false);
check('LRCLIB : instrumental', $lrclib->lookup('Artiste', 'Instru', '', 200), ['found' => true, 'instrumental' => true, 'start' => null, 'line' => null]);
check('LRCLIB : introuvable', $lrclib->lookup('Artiste', 'Inconnu', '', 200)['found'], false);
$before = count($calls);
check('LRCLIB : sans artiste, aucune requête', [$lrclib->lookup('', 'Titre', '', 200)['found'], count($calls) - $before], [false, 0]);
throws('LRCLIB : limite de débit = indisponible (réessayer plus tard)', fn() => $lrclib->lookup('Artiste', 'Panne', '', 200), 'indisponible');

// --- Database and background processing ---------------------------------------------------------
final class PdoSql implements Sql
{
    public function __construct(public PDO $pdo)
    {
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute(array_values($params));

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute(array_values($params));

        return $statement->rowCount();
    }

    public function ensureConnected(): void
    {
    }
}

try {
    $pdo = new PDO(
        getenv('TF_TEST_DSN') ?: 'mysql:host=127.0.0.1;dbname=tf;charset=utf8mb4',
        getenv('TF_TEST_USER') ?: 'tf',
        getenv('TF_TEST_PASSWORD') ?: 'tf',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    $pdo = null;
    echo "--     base de données de test indisponible : tests de la base ignorés (" . $e->getMessage() . ")\n";
}

if ($pdo !== null) {
    $sql = new PdoSql($pdo);
    // Same columns as AzuraCast's tables (only those the plugin uses).
    $pdo->exec('DROP TABLE IF EXISTS station_playlist_media, station_media, station');
    // AzuraCast's default collation: paths are compared without regard to case.
    $pdo->exec('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $pdo->exec('CREATE TABLE station (id INT PRIMARY KEY, is_enabled TINYINT(1) NOT NULL)');
    $pdo->exec('CREATE TABLE station_media (id INT AUTO_INCREMENT PRIMARY KEY, storage_location_id INT NOT NULL,
        path VARCHAR(500) NOT NULL, length DOUBLE NOT NULL, size BIGINT NOT NULL, mtime INT NOT NULL,
        uploaded_at INT NOT NULL, extra_metadata LONGTEXT NULL CHECK (extra_metadata IS NULL OR JSON_VALID(extra_metadata)),
        artist VARCHAR(255) NULL, title VARCHAR(255) NULL, album VARCHAR(255) NULL)');
    // AzuraCast's custom fields (shared by all stations) and their values per file.
    $pdo->exec('DROP TABLE IF EXISTS station_media_custom_field, custom_field');
    $pdo->exec('CREATE TABLE custom_field (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL,
        short_name VARCHAR(100) NOT NULL, auto_assign VARCHAR(100) DEFAULT NULL)');
    $pdo->exec('CREATE TABLE station_media_custom_field (id INT AUTO_INCREMENT PRIMARY KEY, media_id INT NOT NULL,
        field_id INT NOT NULL, field_value VARCHAR(255) DEFAULT NULL)');
    $pdo->exec("INSERT INTO custom_field (name, short_name, auto_assign) VALUES ('Humeur', 'mood', NULL)");
    $pdo->exec('INSERT INTO station VALUES (1, 1), (2, 1), (3, 0)');

    $now = time();
    $activated = $now - 86400;
    $mediaDir = $work . '/media';
    @mkdir($mediaDir . '/MP3', 0777, true);
    $song = noise('song.mp3', 0.5, 20, ',afade=t=out:st=14:d=6');
    copy($song, $mediaDir . '/MP3/new.mp3');
    copy($song, $mediaDir . '/MP3/nulls.mp3');
    copy($song, $mediaDir . '/MP3/old.mp3');
    @mkdir($mediaDir . '/PUBS 50x-off');
    copy($song, $mediaDir . '/PUBS 50x-off/pub.mp3');
    file_put_contents($mediaDir . '/MP3/broken.mp3', str_repeat('x', 5000));
    $nullsJson = json_encode(array_fill_keys(MediaFinder::FIELDS, null));
    $rows = [
        // path, length, size, mtime, uploaded_at, extra_metadata, location
        ['MP3/new.mp3', 20.5, filesize($song), $now - 120, $now - 130, null, 1],
        ['MP3/tagged.mp3', 20.5, 100, $now - 120, $now - 130, '{"cue_in":0.5}', 1],
        ['MP3/old.mp3', 20.5, filesize($song), $now - 9000, $activated - 100, null, 1],
        ['MP3/long.mp3', 600.0, 100, $now - 120, $now - 130, null, 1],
        ['MP3/fresh.mp3', 20.5, 100, $now - 10, $now - 10, null, 1],
        ['Jingles/Noël/jingle.mp3', 5.0, 100, $now - 120, $now - 130, null, 1],
        ['PUBS 50%_off/pub.mp3', 15.0, 100, $now - 120, $now - 130, null, 1],
        ['PUBS 50x-off/pub.mp3', 20.5, filesize($song), $now - 9000, $activated - 200, null, 1],
        ['MP3/nulls.mp3', 20.5, filesize($song), $now - 120, $now - 130, $nullsJson, 1],
        ['MP3/broken.mp3', 20.5, 5000, $now - 120, $now - 130, null, 1],
        ['MP3/amplify-only.mp3', 20.5, 100, $now - 120, $now - 130, '{"amplify":-3.2}', 1],
        ['S3/remote.mp3', 20.5, filesize($song), $now - 120, $now - 130, null, 2],
    ];
    $insert = $pdo->prepare('INSERT INTO station_media (path, length, size, mtime, uploaded_at, extra_metadata, storage_location_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $ids = [];
    foreach ($rows as $row) {
        $insert->execute($row);
        $ids[$row[0]] = (int)$pdo->lastInsertId();
    }

    $finder = new MediaFinder($sql);
    $paths = static fn(array $list): array => array_map(static fn(array $m): string => $m['path'], $list);
    check('répertoires des médias, en arbre, avec le nombre de fichiers', $finder->folders(1), [
        ['path' => 'Jingles', 'files' => 1],
        ['path' => 'Jingles/Noël', 'files' => 1],
        ['path' => 'MP3', 'files' => 8],
        ['path' => 'PUBS 50%_off', 'files' => 1],
        ['path' => 'PUBS 50x-off', 'files' => 1],
    ]);
    $excluded = ['JINGLES', 'PUBS 50%_off'];
    $settings = ['activated_at' => $activated, 'excluded_folders' => $excluded] + Settings::defaults();
    check(
        'répertoires exclus : majuscules ignorées, % et _ pris à la lettre',
        array_values(array_filter($paths($finder->candidates(1, $settings, true, $now)), static fn(string $p): bool => !str_starts_with($p, 'MP3/'))),
        ['PUBS 50x-off/pub.mp3']
    );

    check(
        'candidats : nouveaux fichiers sans valeurs (sauf longs, récents, exclus, déjà renseignés)',
        $paths($finder->candidates(1, $settings, false, $now)),
        ['MP3/new.mp3', 'MP3/nulls.mp3', 'MP3/broken.mp3']
    );
    check('candidats : fichiers existants inclus sur demande', in_array('MP3/old.mp3', $paths($finder->candidates(1, $settings, true, $now)), true), true);
    check('candidats : fichiers bloqués écartés', $paths($finder->candidates(1, $settings, false, $now, [$ids['MP3/broken.mp3']])), ['MP3/new.mp3', 'MP3/nulls.mp3']);
    check('comptage des nouveaux (récent inclus)', $finder->count(1, $settings, false), 4);
    check('isEmpty : toutes les valeurs nulles', MediaFinder::isEmpty($nullsJson), true);
    check('isEmpty : une seule valeur suffit à bloquer', MediaFinder::isEmpty('{"amplify":-3.2}'), false);
    check('isEmpty : 0 est une valeur', MediaFinder::isEmpty('{"fade_in":0}'), false);

    $values = ['cue_in' => 0.4, 'cue_out' => 19.9, 'fade_in' => 0.0, 'fade_out' => 2.1, 'cross_start_next' => 17.8, 'amplify' => 15.3];
    check('écriture refusée si le fichier a été retraité (mtime différent)', $finder->write($ids['MP3/new.mp3'], $now - 1, $values), false);
    check('écriture refusée si une valeur existe déjà', $finder->write($ids['MP3/tagged.mp3'], $now - 120, $values), false);
    check('fichier renseigné intact', $sql->fetchAll('SELECT extra_metadata FROM station_media WHERE id = ?', [$ids['MP3/tagged.mp3']])[0]['extra_metadata'], '{"cue_in":0.5}');

    // Background processing with a local storage (1) and a remote one (2, like S3).
    $localFs = new class($mediaDir) implements ExtendedFilesystemInterface {
        public function __construct(private string $root)
        {
        }

        public function fileExists(string $path): bool
        {
            return is_file($this->root . '/' . $path);
        }

        public function fileSize(string $path): int
        {
            return (int)filesize($this->root . '/' . $path);
        }

        public function readStream(string $path)
        {
            throw new LogicException('stockage local : pas de téléchargement attendu');
        }

        public function getLocalPath(string $path): string
        {
            return $this->root . '/' . $path;
        }
    };
    $remoteFs = new class($song) implements ExtendedFilesystemInterface {
        public int $reportedSize = 10; // upload in progress
        public int $downloads = 0;

        public function __construct(private string $source)
        {
        }

        public function fileExists(string $path): bool
        {
            return true;
        }

        public function fileSize(string $path): int
        {
            return $this->reportedSize;
        }

        public function readStream(string $path)
        {
            $this->downloads++;

            return fopen($this->source, 'rb');
        }

        public function getLocalPath(string $path): string
        {
            throw new LogicException('AzuraCast\'s shared temporary copy must not be used');
        }
    };

    $configs = [1 => $work . '/st1/config', 2 => $work . '/st2/config', 3 => $work . '/st3/config'];
    $stations = [
        1 => new Station(1, 'Locale', new StorageLocation(1, new StorageLocationAdapterKind(true)), new StationBackendConfiguration(4.0, 'normal', true), $configs[1]),
        2 => new Station(2, 'S3', new StorageLocation(2, new StorageLocationAdapterKind(false)), new StationBackendConfiguration(2.0, 'none'), $configs[2]),
        3 => new Station(3, 'Arrêtée', new StorageLocation(1, new StorageLocationAdapterKind(true)), new StationBackendConfiguration(), $configs[3]),
    ];
    foreach ([1, 2, 3] as $id) {
        $store->writeSettings($configs[$id], ['enabled' => true, 'activated_at' => $activated, 'excluded_folders' => $excluded] + Settings::defaults());
    }
    $em = new class($stations) implements ReloadableEntityManagerInterface {
        public function __construct(private array $stations)
        {
        }

        public function find(string $class, mixed $id): ?object
        {
            return $this->stations[(int)$id] ?? null;
        }
    };
    $queue = new class implements QueueManagerInterface {
        public int $count = 0;

        public function getQueueCount(QueueNames $queue): int
        {
            return $this->count;
        }
    };
    $logger = new class implements LoggerInterface {
        public array $lines = [];

        public function info(string|Stringable $message, array $context = []): void
        {
            $this->lines[] = 'info: ' . $message;
        }

        public function warning(string|Stringable $message, array $context = []): void
        {
            $this->lines[] = 'warning: ' . $message;
        }

        public function error(string|Stringable $message, array $context = []): void
        {
            $this->lines[] = 'error: ' . $message;
        }
    };
    $cache = new MediaListCache();
    $temp = $work . '/tmp';
    @mkdir($temp);
    $processor = new Processor(
        $em,
        new StorageLocationRepository([1 => $localFs, 2 => $remoteFs]),
        $queue,
        $cache,
        new Environment($temp),
        $logger,
        new Analyzer(),
        new IntroDetector(),
        new Lrclib(static fn(array $query): array => throw new LogicException('LRCLIB ne doit pas être appelé'), 0.0),
        $store,
        $sql
    );
    $metadata = static function (string $path) use ($sql, &$ids): ?array {
        $raw = $sql->fetchAll('SELECT extra_metadata FROM station_media WHERE id = ?', [$ids[$path]])[0]['extra_metadata'];

        return $raw === null ? null : json_decode($raw, true);
    };

    $queue->count = 2;
    $stats = $processor->run();
    check('file « media » d\'AzuraCast occupée : rien n\'est fait', [$stats['analysed'], $metadata('MP3/new.mp3')], [0, null]);

    $queue->count = 0;
    check('stations retenues : une par stockage, station arrêtée ignorée', array_map(static fn(Station $s): int => $s->id, $processor->stationsByStorage()), [1, 2]);
    $stats = $processor->run();
    check('1er passage : 2 analysés, 1 échec, 1 en attente (S3 incomplet)', [$stats['analysed'], $stats['failed'], $stats['waiting']], [2, 1, 1]);

    $new = $metadata('MP3/new.mp3');
    check('valeurs écrites : les six champs', array_keys(array_filter($new, static fn($v) => $v !== null)), ['cue_in', 'cue_out', 'fade_in', 'fade_out', 'cross_start_next', 'amplify']);
    check('cue_in précis (0,5 s de silence), arrondi vers le bas', in_array((float)$new['cue_in'], [0.4, 0.5], true), true);
    check('fade_out plafonné au fondu enchaîné de la station (4 s, même avec AutoCue activé)', (float)$new['fade_out'] <= 4.0, true);
    check('nombres JSON (pas de texte)', [is_string($new['cue_out']), is_string($new['amplify']), $new['amplify']], [false, false, $new['amplify']]);
    check('mtime inchangé (AzuraCast ne retraite pas le fichier)', (int)$sql->fetchAll('SELECT mtime FROM station_media WHERE id = ?', [$ids['MP3/new.mp3']])[0]['mtime'], $now - 120);
    check('valeurs nulles remplacées', $metadata('MP3/nulls.mp3')['cue_out'] !== null, true);
    check('fichier déjà renseigné intact', $metadata('MP3/tagged.mp3'), ['cue_in' => 0.5]);
    check('gain seul intact', $metadata('MP3/amplify-only.mp3'), ['amplify' => -3.2]);
    check('fichier long ignoré', $metadata('MP3/long.mp3'), null);
    check('fichier d\'un sous-répertoire exclu ignoré', $metadata('Jingles/Noël/jingle.mp3'), null);
    check('fichier d\'un répertoire exclu ignoré', $metadata('PUBS 50%_off/pub.mp3'), null);
    check('fichier existant ignoré sans demande', $metadata('MP3/old.mp3'), null);
    check('fichier tout juste traité par AzuraCast : attend', $metadata('MP3/fresh.mp3'), null);
    check('S3 incomplet : pas de téléchargement', $remoteFs->downloads, 0);
    check('échec mémorisé', $store->readState($configs[1])['failures'][(string)$ids['MP3/broken.mp3']]['count'] ?? null, 1);
    check('échec dans le journal', count(array_filter($logger->lines, static fn($l) => str_starts_with($l, 'warning:') && str_contains($l, 'broken.mp3'))), 1);
    check('cache de la liste des médias vidé', $cache->cleared >= 2, true);

    // Second pass: the S3 upload is complete; the broken file is not retried before 24 h.
    $remoteFs->reportedSize = filesize($song);
    $stats = $processor->run();
    check('2e passage : le fichier S3 est analysé, l\'échec n\'est pas retenté', [$stats['analysed'], $stats['failed']], [1, 0]);
    check('S3 : téléchargé une fois', $remoteFs->downloads, 1);
    check('S3 : fondu enchaîné désactivé → plafond de 6 s', (float)$metadata('S3/remote.mp3')['fade_out'] <= 6.0, true);
    check('S3 : copie temporaire supprimée', glob($temp . '/traitement-fichiers-*'), []);

    // AzuraCast processes the broken file again (new mtime): the failure is forgotten.
    $pdo->exec('UPDATE station_media SET mtime = mtime + 1 WHERE id = ' . $ids['MP3/broken.mp3']);
    $processor->run();
    check('fichier retraité par AzuraCast : nouvel essai immédiat', $store->readState($configs[1])['failures'][(string)$ids['MP3/broken.mp3']]['count'] ?? null, 1);
    check('nouvel échec avec le nouveau mtime', $store->readState($configs[1])['failures'][(string)$ids['MP3/broken.mp3']]['mtime'] ?? null, $now - 119);

    // The "existing files" pass.
    $store->updateState($configs[1], static fn(array $s): array => ['backfill' => true] + $s);
    $stats = $processor->run();
    check('fichiers existants : les deux fichiers anciens sont analysés', [$stats['analysed'], $metadata('MP3/old.mp3') !== null, $metadata('PUBS 50x-off/pub.mp3') !== null], [2, true, true]);
    $processor->run();
    check('fichiers existants : terminé automatiquement', $store->readState($configs[1])['backfill'], false);

    // Nothing left: a pass does nothing.
    $stats = $processor->run();
    check('plus rien à faire', [$stats['analysed'], $stats['failed']], [0, 0]);

    // Deleted file: its failure is forgotten.
    $pdo->exec('DELETE FROM station_media WHERE id = ' . $ids['MP3/broken.mp3']);
    $processor->run();
    check('fichier supprimé : échec oublié', $store->readState($configs[1])['failures'], []);

    // --- End of the intro: custom field "intro_end" ----------------------------------------------
    check('champ intro_end absent', $finder->introField(), null);
    $field = $finder->createIntroField();
    check('champ intro_end créé, sans attribution automatique', [$field['name'], $field['auto_assign']], ['intro_end', null]);
    check('création idempotente', $finder->createIntroField()['id'], $field['id']);
    $fieldId = $field['id'];

    // Station 4: its own (remote, S3-like) storage, cue points and intro both on.
    $voice8 = song('voice8.mp3', 70, 8.0);
    $quiet = ffmpeg('quiet.mp3', '-i', bed('quiet2.wav', 70, 0.06));
    $sources = [
        'Titres/voix8.mp3' => $voice8,
        'Titres/instrumental.mp3' => $quiet,
        'Titres/deja-cue.mp3' => $voice8,
        'Titres/deja-intro.mp3' => $voice8,
        'Titres/intro-vide.mp3' => $voice8,
        'Titres/court.mp3' => $song,
        'Exclu/voix.mp3' => $voice8,
    ];
    $s3 = new class($sources) implements ExtendedFilesystemInterface {
        public array $downloads = [];

        public function __construct(private array $sources)
        {
        }

        public function fileExists(string $path): bool
        {
            return isset($this->sources[$path]);
        }

        public function fileSize(string $path): int
        {
            return (int)filesize($this->sources[$path]);
        }

        public function readStream(string $path)
        {
            $this->downloads[$path] = ($this->downloads[$path] ?? 0) + 1;

            return fopen($this->sources[$path], 'rb');
        }

        public function getLocalPath(string $path): string
        {
            throw new LogicException('AzuraCast\'s shared temporary copy must not be used');
        }
    };
    $cueDone = json_encode(['cue_in' => 9.5, 'cue_out' => 69.0, 'fade_in' => 0, 'fade_out' => 3.0, 'cross_start_next' => 66.0, 'amplify' => -2.0]);
    foreach ([
        ['Titres/voix8.mp3', 70.0, null],
        ['Titres/instrumental.mp3', 70.0, null],
        ['Titres/deja-cue.mp3', 70.0, $cueDone],
        ['Titres/deja-intro.mp3', 70.0, null],
        ['Titres/intro-vide.mp3', 70.0, null],
        ['Titres/court.mp3', 20.5, null],
        ['Exclu/voix.mp3', 70.0, null],
    ] as [$path, $length, $json]) {
        $insert->execute([$path, $length, filesize($sources[$path]), $now - 120, $now - 130, $json, 3]);
        $ids[$path] = (int)$pdo->lastInsertId();
    }
    $pdo->exec("INSERT INTO station_media_custom_field (media_id, field_id, field_value) VALUES
        ({$ids['Titres/deja-intro.mp3']}, $fieldId, '12.0'), ({$ids['Titres/intro-vide.mp3']}, $fieldId, ''),
        ({$ids['Titres/voix8.mp3']}, 1, 'joyeux')");

    $introSettings = ['activated_at' => $activated, 'intro_activated_at' => $activated, 'excluded_folders' => ['Exclu']] + Settings::defaults();
    check(
        'candidats intro : 60 s minimum, champ vide, dossier exclu écarté',
        $paths($finder->introCandidates(3, $fieldId, $introSettings, false, $now)),
        ['Titres/voix8.mp3', 'Titres/instrumental.mp3', 'Titres/deja-cue.mp3', 'Titres/intro-vide.mp3']
    );
    // Files known to LRCLIB (artist and title set): lyrics found, instrumental, outage.
    $withTags = $pdo->prepare('INSERT INTO station_media (path, length, size, mtime, uploaded_at, extra_metadata, storage_location_id, artist, title, album) VALUES (?, ?, ?, ?, ?, ?, 3, ?, ?, ?)');
    foreach ([
        ['Titres/lrclib.mp3', null, 'Sans album', 'Compilation'],
        ['Titres/lrclib-cue.mp3', $cueDone, 'Avec album', 'Album'],
        ['Titres/instru.mp3', null, 'Instru', ''],
        ['Titres/panne.mp3', $cueDone, 'Panne', ''],
    ] as [$path, $json, $title, $album]) {
        $sources[$path] = $voice8;
        $withTags->execute([$path, 70.0, filesize($voice8), $now - 120, $now - 130, $json, 'Artiste', $title, $album]);
        $ids[$path] = (int)$pdo->lastInsertId();
    }
    check('intro : avant l\'activation de l\'option, rien', $finder->countIntro(3, $fieldId, ['intro_activated_at' => $now + 10] + $introSettings, false), 0);

    foreach (['Titres/lrclib.mp3', 'Titres/lrclib-cue.mp3', 'Titres/instru.mp3', 'Titres/panne.mp3'] as $path) {
        (fn() => $this->sources[$path] = $voice8)->call($s3);
    }
    $pdo->exec('INSERT INTO station VALUES (4, 1)');
    $configs[4] = $work . '/st4/config';
    $stations[4] = new Station(4, 'Intro', new StorageLocation(3, new StorageLocationAdapterKind(false)), new StationBackendConfiguration(4.0, 'normal'), $configs[4]);
    $store->writeSettings($configs[4], ['enabled' => true, 'intro_enabled' => true] + $introSettings);
    $processor = new Processor(
        new class($stations) implements ReloadableEntityManagerInterface {
            public function __construct(private array $stations)
            {
            }

            public function find(string $class, mixed $id): ?object
            {
                return $this->stations[(int)$id] ?? null;
            }
        },
        new StorageLocationRepository([1 => $localFs, 2 => $remoteFs, 3 => $s3]),
        $queue,
        $cache,
        new Environment($temp),
        $logger,
        new Analyzer(),
        new IntroDetector(),
        new Lrclib(static function (array $query) use (&$calls, $fake): array {
            return $fake($query);
        }, 0.0),
        $store,
        $sql
    );
    $intro = static function (string $path) use ($sql, &$ids, $fieldId): ?string {
        $rows = $sql->fetchAll('SELECT field_value FROM station_media_custom_field WHERE media_id = ? AND field_id = ?', [$ids[$path], $fieldId]);

        return $rows === [] ? null : $rows[0]['field_value'];
    };

    $stats = $processor->run();
    check(
        'passage : points de cue (7), intro (5 écrites dont 2 par LRCLIB, 2 sans chant)',
        [$stats['analysed'], $stats['intro'], $stats['intro_lrclib'], $stats['intro_none'], $stats['failed']],
        [7, 5, 2, 2, 0]
    );
    check('intro_end par l\'audio : voix à 8 s - 0,5 s', $intro('Titres/voix8.mp3'), '7.5');
    check('intro_end par LRCLIB : chant à 12,3 s - 0,5 s (l\'audio aurait dit 7,5)', $intro('Titres/lrclib.mp3'), '11.8');
    check('intro_end par LRCLIB, points de cue déjà là', $intro('Titres/lrclib-cue.mp3'), '20.8');
    check('instrumental selon LRCLIB : vide', [$intro('Titres/instru.mp3'), isset($store->readState($configs[4])['intro_none'][$ids['Titres/instru.mp3']])], [null, true]);
    check('LRCLIB indisponible : reporté d\'une heure', [$intro('Titres/panne.mp3'), $store->readState($configs[4])['lrclib_wait'][$ids['Titres/panne.mp3']]['count'] ?? null], [null, 1]);
    check('intro_end jamais avant le cue_in existant (9,5 s)', $intro('Titres/deja-cue.mp3'), '9.5');
    check('valeur intro_end vide complétée', $intro('Titres/intro-vide.mp3'), '7.5');
    check('valeur intro_end existante intacte', $intro('Titres/deja-intro.mp3'), '12.0');
    check('aucune voix : intro_end laissé vide', $intro('Titres/instrumental.mp3'), null);
    check('fichier court : pas d\'intro', $intro('Titres/court.mp3'), null);
    check('dossier exclu : rien', [$intro('Exclu/voix.mp3'), $metadata('Exclu/voix.mp3')], [null, null]);
    check('autre champ personnalisé intact', $sql->fetchAll('SELECT field_value FROM station_media_custom_field WHERE media_id = ? AND field_id = 1', [$ids['Titres/voix8.mp3']])[0]['field_value'], 'joyeux');
    check('points de cue existants intacts', $metadata('Titres/deja-cue.mp3')['cue_in'], 9.5);
    $downloads = $s3->downloads;
    ksort($downloads);
    check(
        'un seul téléchargement par fichier, aucun quand LRCLIB suffit',
        $downloads,
        ['Titres/court.mp3' => 1, 'Titres/deja-cue.mp3' => 1, 'Titres/deja-intro.mp3' => 1, 'Titres/instru.mp3' => 1, 'Titres/instrumental.mp3' => 1, 'Titres/intro-vide.mp3' => 1, 'Titres/lrclib.mp3' => 1, 'Titres/voix8.mp3' => 1]
    );
    check('« sans chant » mémorisé', array_keys($store->readState($configs[4])['intro_none']), [$ids['Titres/instrumental.mp3'], $ids['Titres/instru.mp3']]);

    $resetPause = fn() => $this->lrclibPausedUntil = 0;
    $resetPause->call($processor);
    $stats = $processor->run();
    check('2e passage : rien à refaire (sans chant pas réanalysé, LRCLIB pas redemandé avant 1 h)', [$stats['analysed'], $stats['intro'], $stats['intro_none']], [0, 0, 0]);

    // LRCLIB still down: asked again (count 2), then the 3rd time the audio is used.
    foreach ([2, 3] as $attempt) {
        $store->updateState($configs[4], static function (array $state) use ($ids): array {
            $state['lrclib_wait'][(string)$ids['Titres/panne.mp3']]['next_at'] = 0;

            return $state;
        });
        $resetPause->call($processor);
        $processor->run();
    }
    $resetPause->call($processor); // each real pass runs in a new process
    check('LRCLIB indisponible 3 fois : analyse audio à la place', [$intro('Titres/panne.mp3'), $s3->downloads['Titres/panne.mp3'] ?? 0, $store->readState($configs[4])['lrclib_wait']], ['9.5', 1, []]);
    $pdo->exec('UPDATE station_media SET mtime = mtime + 1 WHERE id = ' . $ids['Titres/instrumental.mp3']);
    $stats = $processor->run();
    check('fichier retraité par AzuraCast : intro réanalysée', $stats['intro_none'], 1);

    // Intro only (cue points off), on a new file.
    $store->writeSettings($configs[4], ['enabled' => true, 'intro_enabled' => true, 'cue_enabled' => false] + $introSettings);
    $insert->execute(['Titres/nouveau.mp3', 70.0, filesize($voice8), $now - 120, $now - 100, null, 3]);
    $ids['Titres/nouveau.mp3'] = (int)$pdo->lastInsertId();
    (fn() => $this->sources['Titres/nouveau.mp3'] = $voice8)->call($s3);
    $stats = $processor->run();
    check('points de cue éteints : intro seule', [$stats['analysed'], $stats['intro'], $metadata('Titres/nouveau.mp3'), $intro('Titres/nouveau.mp3')], [0, 1, null, '7.5']);

    // Field with automatic assignment from tags: AzuraCast would erase the values (reported in the tab).
    $pdo->exec("UPDATE custom_field SET auto_assign = 'intro_end' WHERE id = $fieldId");
    check('attribution automatique détectée', $finder->introField()['auto_assign'], 'intro_end');
}

echo $failures === 0 ? "\nTous les tests sont passés.\n" : "\n$failures test(s) en échec.\n";
exit($failures === 0 ? 0 : 1);
