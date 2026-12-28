<?php

declare(strict_types=1);

namespace Plugin\AzuracastTraitementFichiers\Console;

use App\Container\EntityManagerAwareTrait;
use App\Entity\Station;
use App\Entity\StationMedia;
use Plugin\AzuracastTraitementFichiers\Service\Analyzer;
use Plugin\AzuracastTraitementFichiers\Service\IntroDetector;
use Plugin\AzuracastTraitementFichiers\Service\Lrclib;
use Plugin\AzuracastTraitementFichiers\Service\MediaFinder;
use Plugin\AzuracastTraitementFichiers\Service\Processor;
use Plugin\AzuracastTraitementFichiers\Service\Settings;
use Plugin\AzuracastTraitementFichiers\Service\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * docker compose exec web azuracast_cli traitement-fichiers:analyser <station> <média>
 *
 * Analyses one file with the station's settings and shows the values, cue points and end of the
 * intro, without saving anything (unless --enregistrer, and only where the file's values are empty). <média> is the ID of the
 * file or its path in the station's media.
 */
#[AsCommand(
    name: self::NAME,
    description: 'Traitement Fichiers : analyse un fichier et affiche ses points de cue et la fin de son intro (essai, sans enregistrer).'
)]
final class AnalyseCommand extends Command
{
    use EntityManagerAwareTrait;

    public const string NAME = 'traitement-fichiers:analyser';

    public function __construct(
        private readonly Analyzer $analyzer,
        private readonly IntroDetector $introDetector,
        private readonly Lrclib $lrclib,
        private readonly Store $store,
        private readonly Processor $processor
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('station', InputArgument::REQUIRED, 'ID ou nom court de la station')
            ->addArgument('media', InputArgument::REQUIRED, 'ID du fichier, ou son chemin dans les médias de la station')
            ->addOption('enregistrer', null, InputOption::VALUE_NONE, 'Enregistrer les valeurs là où celles du fichier sont vides');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $key = (string)$input->getArgument('station');
        $repo = $this->em->getRepository(Station::class);
        $station = ctype_digit($key) ? $repo->find((int)$key) : $repo->findOneBy(['short_name' => $key]);
        if (!$station instanceof Station) {
            $io->error('Station introuvable : ' . $key);

            return 1;
        }

        $storageLocation = $station->media_storage_location;
        $mediaKey = (string)$input->getArgument('media');
        $mediaRepo = $this->em->getRepository(StationMedia::class);
        $media = ctype_digit($mediaKey)
            ? $mediaRepo->findOneBy(['id' => (int)$mediaKey, 'storage_location' => $storageLocation])
            : $mediaRepo->findOneBy(['path' => $mediaKey, 'storage_location' => $storageLocation]);
        if (!$media instanceof StationMedia) {
            $io->error('Fichier introuvable dans les médias de cette station : ' . $mediaKey);

            return 1;
        }

        $owner = $this->processor->settingsOwner($station) ?? $station;
        $settings = $this->store->readSettings($owner->getRadioConfigDir());
        $maxOverlap = Processor::maxOverlap($owner);
        $io->writeln(sprintf(
            'Seuils : début %s dB, fin %s dB, fondu %s dB · fondu de sortie maximal %s s · cible %s LUFS',
            $settings['cue_in_threshold'],
            $settings['cue_out_threshold'],
            $settings['cross_threshold'],
            $maxOverlap,
            Settings::TARGET_LUFS
        ));
        if ($media->length > Settings::MAX_DURATION) {
            $io->note('Ce fichier dure plus de 8 minutes : le traitement automatique l\'ignore.');
        }

        try {
            [$result, $onset] = $this->processor->withFile(
                $storageLocation,
                $media->path,
                fn(string $path): array => [
                    $this->analyzer->analyse($path, $settings, $maxOverlap, $media->length),
                    $media->length >= IntroDetector::MIN_DURATION ? $this->introDetector->detect($path) : false,
                ]
            );
        } catch (Throwable $e) {
            $io->error($e->getMessage());

            return 1;
        }

        $finder = $this->processor->finder();
        $current = $media->extra_metadata->toArray() ?? [];
        $empty = MediaFinder::isEmpty($current);
        $cueIn = $empty ? $result['values']['cue_in'] : $finder->cueIn((int)$media->id);
        $margin = (float)$settings['intro_margin'];

        // LRCLIB first (as the background processing does), the audio otherwise. Both are shown.
        $lyrics = null;
        $lyricsText = 'non interrogé (fichier de moins de 60 s)';
        if ($onset !== false) {
            try {
                $lyrics = $this->lrclib->lookup((string)$media->artist, (string)$media->title, (string)$media->album, (float)$media->length);
                $lyricsText = match (true) {
                    !$lyrics['found'] => 'titre introuvable (ou sans paroles synchronisées)',
                    $lyrics['instrumental'] => 'titre instrumental : intro_end resterait vide',
                    default => sprintf(
                        '%s (chant à %s s : « %s »)',
                        IntroDetector::introEnd($lyrics['start'], $margin, $cueIn),
                        $lyrics['start'],
                        mb_strimwidth((string)$lyrics['line'], 0, 60, '…')
                    ),
                };
            } catch (Throwable $e) {
                $lyricsText = 'indisponible : ' . $e->getMessage();
            }
        }
        $audioText = match (true) {
            $onset === false => 'non analysé (fichier de moins de 60 s)',
            $onset === null => sprintf('vide : aucune voix continue trouvée dans les %d premières secondes', (int)IntroDetector::ANALYSED_SECONDS),
            default => sprintf('%s (voix à %s s)', IntroDetector::introEnd($onset, $margin, $cueIn), $onset),
        };

        if ($lyrics !== null && $lyrics['found'] && $settings['intro_lrclib']) {
            $introEnd = $lyrics['instrumental'] ? null : IntroDetector::introEnd($lyrics['start'], $margin, $cueIn);
            $used = 'LRCLIB';
        } else {
            $introEnd = is_float($onset) ? IntroDetector::introEnd($onset, $margin, $cueIn) : null;
            $used = 'analyse audio';
        }

        $io->writeln(sprintf('Sonie intégrée : %.1f LUFS%s', $result['lufs'], $result['cross_found'] ? '' : ' (aucun point de fondu trouvé)'));
        $rows = array_map(
            static fn(string $field, float $value): array => [$field, $value],
            array_keys($result['values']),
            array_values($result['values'])
        );
        $rows[] = [Settings::INTRO_FIELD . ' (LRCLIB)', $settings['intro_lrclib'] ? $lyricsText : 'LRCLIB désactivé dans l\'onglet'];
        $rows[] = [Settings::INTRO_FIELD . ' (audio)', $audioText];
        $io->table(['Champ', 'Valeur'], $rows);
        if ($onset !== false) {
            $io->writeln(sprintf(
                'intro_end retenu : %s (%s, marge %s s).',
                $introEnd === null ? 'vide' : $introEnd,
                $used,
                $margin
            ));
        }

        if (!$empty) {
            $io->writeln('Valeurs actuelles dans AzuraCast : ' . json_encode(array_filter($current, static fn($v) => $v !== null)));
        }
        $field = $finder->introField();
        $introFilled = $field !== null && $finder->introStatus([(int)$media->id], $field['id'])[(string)$media->id]['filled'];
        if ($introFilled) {
            $io->writeln('intro_end a déjà une valeur dans AzuraCast.');
        }

        if (!$input->getOption('enregistrer')) {
            $io->note('Essai : rien n\'a été enregistré (option --enregistrer pour enregistrer).');

            return 0;
        }

        $code = 0;
        if (!$empty) {
            $io->warning('Points de cue : le fichier a déjà des valeurs, elles ne sont pas remplacées.');
            $code = 1;
        } elseif ($finder->write((int)$media->id, (int)$media->mtime, $result['values'])) {
            $io->success('Points de cue enregistrés.');
        } else {
            $io->warning('Points de cue non enregistrés : le fichier a été modifié entre-temps.');
            $code = 1;
        }

        if ($introEnd !== null) {
            if ($field === null) {
                $io->warning('intro_end non enregistré : le champ personnalisé « intro_end » n\'existe pas.');
                $code = 1;
            } elseif ($introFilled) {
                $io->warning('intro_end : le fichier a déjà une valeur, elle n\'est pas remplacée.');
                $code = 1;
            } elseif ($finder->writeIntroEnd((int)$media->id, (int)$media->mtime, $field['id'], $introEnd)) {
                $io->success('intro_end enregistré.');
            } else {
                $io->warning('intro_end non enregistré : le fichier a été modifié entre-temps.');
                $code = 1;
            }
        }

        return $code;
    }
}
