<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Command;

use Jonathan\Datapulse\Scraper\BooksScraper;
use Jonathan\Datapulse\Scraper\GenericUrlScraper;
use Jonathan\Datapulse\Scraper\HackerNewsScraper;
use Jonathan\Datapulse\Scraper\QuotesScraper;
use Jonathan\Datapulse\Scraper\ScraperInterface;
use Jonathan\Datapulse\Storage\CsvExporter;
use Jonathan\Datapulse\Storage\MysqlRepository;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:scrape:run',
    description: 'Collecte des données depuis les sources intégrées ou depuis une URL personnalisée.'
)]
final class ScrapeRunCommand extends Command
{
    private Logger $logger;

    public function __construct()
    {
        parent::__construct();
        $this->logger = new Logger('datapulse');
        $logPath = dirname(__DIR__, 2) . '/storage/logs/datapulse.log';
        $this->logger->pushHandler(new StreamHandler($logPath, Level::Info));
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', 's', InputOption::VALUE_OPTIONAL, 'Source intégrée (books, hackernews, quotes, all)', 'all')
            ->addOption('url', 'u', InputOption::VALUE_OPTIONAL, 'URL personnalisée à explorer directement', '')
            ->addOption('item-selector', null, InputOption::VALUE_OPTIONAL, 'Sélecteur CSS des blocs (optionnel)', '')
            ->addOption('title-selector', null, InputOption::VALUE_OPTIONAL, 'Sélecteur CSS du titre (optionnel)', '')
            ->addOption('metric-selector', null, InputOption::VALUE_OPTIONAL, 'Sélecteur CSS du prix/score (optionnel)', '')
            ->addOption('pages', 'p', InputOption::VALUE_OPTIONAL, 'Nombre de pages par source', '2')
            ->addOption('export-csv', null, InputOption::VALUE_NONE, 'Générer un fichier CSV après le scraping');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $customUrl = trim((string) $input->getOption('url'));
        $sourceOption = mb_strtolower(trim((string) $input->getOption('source')));
        $maxPages = max(1, (int) $input->getOption('pages'));
        $shouldExport = (bool) $input->getOption('export-csv');
        $delayMs = (int) ($_ENV['SCRAPE_DELAY_MS'] ?? 300);

        $io->title('DataPulse v2 — Moteur de Scraping Universel');

        /** @var list<ScraperInterface> $selectedScrapers */
        $selectedScrapers = [];

        if ($customUrl !== '') {
            if (!filter_var($customUrl, FILTER_VALIDATE_URL)) {
                $io->error('URL invalide : ' . $customUrl);
                return Command::FAILURE;
            }

            $selectedScrapers[] = new GenericUrlScraper(
                targetUrl: $customUrl,
                logger: $this->logger,
                itemSelector: trim((string) $input->getOption('item-selector')),
                titleSelector: trim((string) $input->getOption('title-selector')),
                metricSelector: trim((string) $input->getOption('metric-selector')),
            );
        } else {
            /** @var array<string, ScraperInterface> $availableScrapers */
            $availableScrapers = [
                'books' => new BooksScraper($this->logger, $delayMs),
                'hackernews' => new HackerNewsScraper($this->logger, $delayMs),
                'quotes' => new QuotesScraper($this->logger, $delayMs),
            ];

            $selectedScrapers = $sourceOption === 'all'
                ? array_values($availableScrapers)
                : (isset($availableScrapers[$sourceOption]) ? [$availableScrapers[$sourceOption]] : []);

            if ($selectedScrapers === []) {
                $io->error(sprintf('Source inconnue "%s". Utilisez books, hackernews, quotes, all ou --url.', $sourceOption));
                return Command::FAILURE;
            }
        }

        $allItems = [];
        foreach ($selectedScrapers as $scraper) {
            $io->section(sprintf('Source : %s', $scraper->getSourceLabel()));
            $items = $scraper->scrapePages($maxPages, function (int $page, int $count) use ($io): void {
                $io->text(sprintf('  → Page %d : %d éléments extraits', $page, $count));
            });

            foreach ($items as $item) {
                $allItems[] = $item;
            }
        }

        if ($allItems === []) {
            $io->warning('Aucun élément extrait. Le site est peut-être protégé ou rendu uniquement via JavaScript.');
            return Command::FAILURE;
        }

        $repo = new MysqlRepository(
            (string) ($_ENV['DB_HOST'] ?? '127.0.0.1'),
            (string) ($_ENV['DB_PORT'] ?? '3306'),
            (string) ($_ENV['DB_NAME'] ?? 'datapulse_db'),
            (string) ($_ENV['DB_USER'] ?? 'root'),
            (string) ($_ENV['DB_PASS'] ?? ''),
        );

        $stats = $repo->upsertBatch($allItems);

        $io->section('Bilan synchronisation MySQL');
        $io->table(
            ['Indicateur', 'Valeur'],
            [
                ['Éléments collectés', (string) count($allItems)],
                ['Nouveaux ajouts', (string) $stats['inserted']],
                ['Variations détectées', (string) $stats['price_changed']],
                ['Doublons inchangés', (string) $stats['unchanged']],
            ]
        );

        if ($shouldExport) {
            $exporter = new CsvExporter();
            $csvPath = $exporter->export($repo->findAll(), dirname(__DIR__, 2) . '/storage/exports');
            $io->note('Export CSV généré : ' . $csvPath);
        }

        $io->success('Collecte terminée avec succès.');
        return Command::SUCCESS;
    }
}