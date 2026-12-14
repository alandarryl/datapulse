<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Command;

use Jonathan\Datapulse\Storage\MysqlRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:scrape:purge',
    description: 'Supprime des éléments collectés (par ID, par source/domaine ou vide toute la table).'
)]
final class ScrapePurgeCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_OPTIONAL, 'Supprimer un enregistrement par son ID')
            ->addOption('source', 's', InputOption::VALUE_OPTIONAL, 'Supprimer tous les éléments d\'une source/domaine', '')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Vider entièrement la table scraped_items');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $repo = new MysqlRepository(
            (string) ($_ENV['DB_HOST'] ?? '127.0.0.1'),
            (string) ($_ENV['DB_PORT'] ?? '3306'),
            (string) ($_ENV['DB_NAME'] ?? 'datapulse_db'),
            (string) ($_ENV['DB_USER'] ?? 'root'),
            (string) ($_ENV['DB_PASS'] ?? ''),
        );

        $idOption = $input->getOption('id');
        $sourceOption = trim((string) $input->getOption('source'));
        $allOption = (bool) $input->getOption('all');

        if ($idOption !== null && (int) $idOption > 0) {
            $id = (int) $idOption;
            $repo->deleteById($id);
            $io->success(sprintf('Élément #%d supprimé.', $id));
            return Command::SUCCESS;
        }

        if ($sourceOption !== '') {
            $deleted = $repo->deleteBySource($sourceOption);
            $io->success(sprintf('%d élément(s) supprimé(s) pour la source "%s".', $deleted, $sourceOption));
            return Command::SUCCESS;
        }

        if ($allOption) {
            $deleted = $repo->purgeAll();
            $io->success(sprintf('Base nettoyée : %d élément(s) supprimé(s).', $deleted));
            return Command::SUCCESS;
        }

        $io->warning('Précisez --id=12, --source=php.net ou --all pour lancer une suppression.');
        return Command::INVALID;
    }
}