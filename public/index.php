<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use Jonathan\Datapulse\Command\ScrapePurgeCommand;
use Jonathan\Datapulse\Command\ScrapeRunCommand;
use Jonathan\Datapulse\Storage\CsvExporter;
use Jonathan\Datapulse\Storage\MysqlRepository;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

if (file_exists(dirname(__DIR__) . '/.env')) {
    Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

$repo = new MysqlRepository(
    (string) ($_ENV['DB_HOST'] ?? '127.0.0.1'),
    (string) ($_ENV['DB_PORT'] ?? '3306'),
    (string) ($_ENV['DB_NAME'] ?? 'datapulse_db'),
    (string) ($_ENV['DB_USER'] ?? 'root'),
    (string) ($_ENV['DB_PASS'] ?? ''),
);

$cliOutput = null;
$status = null;

if (isset($_GET['action']) && $_GET['action'] === 'download_csv') {
    $exporter = new CsvExporter();
    $filePath = $exporter->export($repo->findAll(), dirname(__DIR__) . '/storage/exports');

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($filePath) . '"');
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $app = new Application('DataPulse Web Runner');
    $app->setAutoExit(false);
    $app->addCommand(new ScrapeRunCommand());
    $app->addCommand(new ScrapePurgeCommand());

    $action = (string) ($_POST['action'] ?? 'scrape');
    $args = [];

    if ($action === 'delete_id' && isset($_POST['id'])) {
        $args = [
            'command' => 'app:scrape:purge',
            '--id' => (string) max(1, (int) $_POST['id']),
        ];
    } elseif ($action === 'delete_source' && trim((string) ($_POST['purge_source'] ?? '')) !== '') {
        $args = [
            'command' => 'app:scrape:purge',
            '--source' => trim((string) $_POST['purge_source']),
        ];
    } elseif ($action === 'purge_all') {
        $args = [
            'command' => 'app:scrape:purge',
            '--all' => true,
        ];
    } elseif (isset($_POST['custom_url']) && trim((string) $_POST['custom_url']) !== '') {
        $args = [
            'command' => 'app:scrape:run',
            '--url' => trim((string) $_POST['custom_url']),
            '--item-selector' => trim((string) ($_POST['item_selector'] ?? '')),
            '--title-selector' => trim((string) ($_POST['title_selector'] ?? '')),
            '--metric-selector' => trim((string) ($_POST['metric_selector'] ?? '')),
        ];
    } else {
        $args = [
            'command' => 'app:scrape:run',
            '--source' => (string) ($_POST['source'] ?? 'all'),
            '--pages' => (string) max(1, min(5, (int) ($_POST['pages'] ?? 2))),
        ];
    }

    $buffer = new BufferedOutput();
    $exitCode = $app->run(new ArrayInput($args), $buffer);

    $cliOutput = $buffer->fetch();
    $status = $exitCode === 0 ? 'success' : 'error';
}

$search = trim((string) ($_GET['q'] ?? ''));
$minRating = max(0, min(5, (int) ($_GET['rating'] ?? 0)));
$filterSource = trim((string) ($_GET['source'] ?? ''));

$analytics = $repo->getAnalytics();
$items = $repo->findAll($search, $minRating, $filterSource);
$knownSources = array_keys($analytics['by_source']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DataPulse v2 — Moteur de Scraping Universel</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen font-sans">
    <div class="max-w-7xl mx-auto px-6 py-8">
        <!-- Header -->
        <header class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 border-b border-slate-800 pb-6 mb-8">
            <div>
                <div class="flex items-center gap-2">
                    <span class="px-2.5 py-1 text-xs font-semibold rounded-full bg-indigo-500/20 text-indigo-400 border border-indigo-500/30">
                        PHP 8.4 • Multi-Adapters & Auto-Discovery
                    </span>
                </div>
                <h1 class="text-3xl font-bold tracking-tight mt-2 text-white">📊 DataPulse Analytics</h1>
                <p class="text-slate-400 text-sm mt-1">Collectez, filtrez, nettoyez et exportez vos données de veille web.</p>
            </div>

            <a href="?action=download_csv" class="self-start md:self-auto bg-emerald-600/20 hover:bg-emerald-600/30 text-emerald-400 border border-emerald-500/40 text-sm font-medium px-4 py-2.5 rounded-xl transition">
                📥 Exporter la base (CSV)
            </a>
        </header>

        <!-- Double panneau de lancement : Sources intégrées OU URL libre -->
        <section class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <h2 class="text-sm font-semibold text-indigo-400 uppercase tracking-wider mb-1">Option A • Sources Pré-configurées</h2>
                <p class="text-xs text-slate-400 mb-4">Extracteurs spécialisés avec pagination et règles métier dédiées.</p>
                <form method="POST" class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="action" value="scrape">
                    <select name="source" class="flex-1 min-w-[180px] bg-slate-950 text-white text-sm rounded-lg px-3 py-2 border border-slate-700 focus:outline-none">
                        <option value="all">🌐 Toutes les sources intégrées</option>
                        <option value="hackernews">🔥 Hacker News (Veille Tech)</option>
                        <option value="books">📚 Books to Scrape (E-Commerce)</option>
                        <option value="quotes">💬 Quotes to Scrape (Culture)</option>
                    </select>
                    <select name="pages" class="bg-slate-950 text-white text-sm rounded-lg px-3 py-2 border border-slate-700 focus:outline-none">
                        <option value="1">1 page</option>
                        <option value="2" selected>2 pages</option>
                        <option value="3">3 pages</option>
                    </select>
                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-500 text-white text-sm font-medium px-4 py-2 rounded-lg transition cursor-pointer">
                        🚀 Lancer
                    </button>
                </form>
            </div>

            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <h2 class="text-sm font-semibold text-amber-400 uppercase tracking-wider mb-1">Option B • Scraper une URL Libre</h2>
                <p class="text-xs text-slate-400 mb-4">Entrez n'importe quelle URL publique (auto-détection ou sélecteurs CSS).</p>
                <form method="POST" class="space-y-3">
                    <input type="hidden" name="action" value="scrape">
                    <div class="flex gap-2">
                        <input
                            type="url"
                            name="custom_url"
                            required
                            placeholder="https://www.php.net/ ou https://symfony.com/blog/"
                            class="flex-1 bg-slate-950 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-amber-500"
                        >
                        <button type="submit" class="bg-amber-600 hover:bg-amber-500 text-white text-sm font-medium px-4 py-2 rounded-lg transition cursor-pointer">
                            🔍 Extraire
                        </button>
                    </div>
                    <details class="text-xs text-slate-400">
                        <summary class="cursor-pointer hover:text-slate-200">Options avancées : Sélecteurs CSS personnalisés (optionnel)</summary>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 mt-2 pt-2 border-t border-slate-800">
                            <input type="text" name="item_selector" placeholder="Bloc (ex: article.post)" class="bg-slate-950 border border-slate-700 rounded px-2.5 py-1.5 text-white">
                            <input type="text" name="title_selector" placeholder="Titre (ex: h2 a)" class="bg-slate-950 border border-slate-700 rounded px-2.5 py-1.5 text-white">
                            <input type="text" name="metric_selector" placeholder="Prix/Score (ex: .price)" class="bg-slate-950 border border-slate-700 rounded px-2.5 py-1.5 text-white">
                        </div>
                    </details>
                </form>
            </div>
        </section>

        <!-- Barre de nettoyage / maintenance de la base -->
        <section class="bg-slate-900/70 border border-slate-800 rounded-xl px-5 py-3.5 mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <form method="POST" class="flex flex-wrap items-center gap-2" onsubmit="return confirm('Supprimer toutes les données de la source sélectionnée ?');">
                <input type="hidden" name="action" value="delete_source">
                <span class="text-xs text-slate-400">🧹 Purger une source :</span>
                <select name="purge_source" class="bg-slate-950 border border-slate-700 rounded-lg px-3 py-1.5 text-xs text-white focus:outline-none">
                    <?php foreach ($knownSources as $src): ?>
                        <option value="<?= htmlspecialchars($src) ?>">
                            <?= htmlspecialchars($src) ?> (<?= $analytics['by_source'][$src] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="bg-slate-800 hover:bg-rose-600/30 hover:text-rose-300 hover:border-rose-500/40 border border-slate-700 text-slate-300 text-xs font-medium px-3 py-1.5 rounded-lg transition cursor-pointer">
                    Supprimer la source
                </button>
            </form>

            <form method="POST" onsubmit="return confirm('Vider entièrement toute la base scraped_items ?');">
                <input type="hidden" name="action" value="purge_all">
                <button type="submit" class="bg-rose-600/15 hover:bg-rose-600/30 text-rose-400 border border-rose-500/30 text-xs font-medium px-3.5 py-1.5 rounded-lg transition cursor-pointer">
                    ⚠️ Vider toute la base (<?= $analytics['total'] ?>)
                </button>
            </form>
        </section>

        <?php if ($cliOutput !== null): ?>
            <section class="mb-8 bg-slate-900 rounded-xl border <?= $status === 'success' ? 'border-emerald-500/50' : 'border-rose-500/50' ?> overflow-hidden">
                <div class="px-4 py-2 bg-slate-950 border-b border-slate-800 flex justify-between items-center">
                    <span class="text-xs font-mono text-slate-400">Journal d'exécution DataPulse</span>
                    <span class="text-xs font-semibold <?= $status === 'success' ? 'text-emerald-400' : 'text-rose-400' ?>">
                        <?= $status === 'success' ? '● Opération réussie' : '● Échec' ?>
                    </span>
                </div>
                <pre class="p-4 text-xs font-mono text-slate-300 overflow-x-auto"><?= htmlspecialchars($cliOutput) ?></pre>
            </section>
        <?php endif; ?>

        <!-- KPIs -->
        <section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <p class="text-xs uppercase tracking-wider text-slate-400">Total Collecté</p>
                <p class="text-3xl font-bold text-white mt-2"><?= $analytics['total'] ?></p>
                <p class="text-xs text-slate-500 mt-1">Empreintes SHA-256 uniques</p>
            </div>
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <p class="text-xs uppercase tracking-wider text-slate-400">Domaines / Sources</p>
                <p class="text-3xl font-bold text-indigo-400 mt-2"><?= $analytics['sources_count'] ?></p>
                <p class="text-xs text-slate-500 mt-1">Sites indexés en base</p>
            </div>
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <p class="text-xs uppercase tracking-wider text-slate-400">Variations détectées</p>
                <p class="text-3xl font-bold text-amber-400 mt-2"><?= $analytics['price_changes'] ?></p>
                <p class="text-xs text-slate-500 mt-1">Changements de prix ou score</p>
            </div>
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <p class="text-xs uppercase tracking-wider text-slate-400">Score Max (5 ★)</p>
                <p class="text-3xl font-bold text-emerald-400 mt-2"><?= $analytics['five_stars'] ?></p>
                <p class="text-xs text-slate-500 mt-1">Éléments à forte pertinence</p>
            </div>
        </section>

        <!-- Graphiques -->
        <section class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <h2 class="text-sm font-semibold text-slate-300 mb-4">Répartition des données par domaine / source</h2>
                <div class="h-56">
                    <canvas id="sourceChart"></canvas>
                </div>
            </div>
            <div class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                <h2 class="text-sm font-semibold text-slate-300 mb-4">Distribution des scores de pertinence</h2>
                <div class="h-56">
                    <canvas id="ratingChart"></canvas>
                </div>
            </div>
        </section>

        <!-- Filtres dynamiques -->
        <section class="bg-slate-900 border border-slate-800 rounded-xl p-4 mb-6">
            <form method="GET" class="flex flex-col sm:flex-row gap-3">
                <input
                    type="text"
                    name="q"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="Rechercher dans les données extraites..."
                    class="flex-1 bg-slate-950 border border-slate-700 rounded-lg px-4 py-2 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-indigo-500"
                >
                <select name="source" class="bg-slate-950 border border-slate-700 rounded-lg px-4 py-2 text-sm text-white focus:outline-none">
                    <option value="">Toutes les sources (<?= count($knownSources) ?>)</option>
                    <?php foreach ($knownSources as $src): ?>
                        <option value="<?= htmlspecialchars($src) ?>" <?= $filterSource === $src ? 'selected' : '' ?>>
                            <?= htmlspecialchars($src) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="rating" class="bg-slate-950 border border-slate-700 rounded-lg px-4 py-2 text-sm text-white focus:outline-none">
                    <option value="0" <?= $minRating === 0 ? 'selected' : '' ?>>Toutes les notes</option>
                    <option value="5" <?= $minRating === 5 ? 'selected' : '' ?>>★★★★★ (5)</option>
                    <option value="4" <?= $minRating === 4 ? 'selected' : '' ?>>★★★★☆ (4+)</option>
                    <option value="3" <?= $minRating === 3 ? 'selected' : '' ?>>★★★☆☆ (3+)</option>
                </select>
                <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-white text-sm font-medium px-5 py-2 rounded-lg transition cursor-pointer">
                    Filtrer (<?= count($items) ?>)
                </button>
                <?php if ($search !== '' || $minRating > 0 || $filterSource !== ''): ?>
                    <a href="index.php" class="text-xs text-slate-400 hover:text-white self-center px-2">Réinitialiser</a>
                <?php endif; ?>
            </form>
        </section>

        <!-- Tableau -->
        <section class="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-slate-950 border-b border-slate-800 text-xs uppercase text-slate-400">
                            <th class="py-3.5 px-4">Domaine / Source</th>
                            <th class="py-3.5 px-4">Titre / Contenu</th>
                            <th class="py-3.5 px-4">Métrique</th>
                            <th class="py-3.5 px-4">Score</th>
                            <th class="py-3.5 px-4">Collecté le</th>
                            <th class="py-3.5 px-4 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800 text-sm">
                        <?php foreach ($items as $row): ?>
                            <?php
                            $sKey = (string) ($row['source_key'] ?? 'books');
                            $badgeStyle = match ($sKey) {
                                'hackernews' => 'bg-orange-500/15 text-orange-400 border-orange-500/30',
                                'quotes' => 'bg-purple-500/15 text-purple-400 border-purple-500/30',
                                'books' => 'bg-sky-500/15 text-sky-400 border-sky-500/30',
                                default => 'bg-amber-500/15 text-amber-400 border-amber-500/30',
                            };
                            $unit = (string) ($row['metric_unit'] ?? '£');
                            ?>
                            <tr class="hover:bg-slate-800/50 transition">
                                <td class="py-3 px-4">
                                    <span class="px-2 py-0.5 text-xs font-medium rounded-md border <?= $badgeStyle ?>">
                                        <?= htmlspecialchars($sKey) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-4 font-medium text-white max-w-md truncate" title="<?= htmlspecialchars((string) $row['title']) ?>">
                                    <?= htmlspecialchars((string) $row['title']) ?>
                                </td>
                                <td class="py-3 px-4 font-mono">
                                    <span class="text-indigo-300 font-semibold">
                                        <?= $unit === '£' ? '£' . number_format((float) $row['price'], 2) : (int) $row['price'] . ' ' . htmlspecialchars($unit) ?>
                                    </span>
                                    <?php if ($row['previous_price'] !== null): ?>
                                        <span class="text-xs text-amber-400 ml-1">
                                            (ex: <?= $unit === '£' ? '£' . number_format((float) $row['previous_price'], 2) : (int) $row['previous_price'] ?>)
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-4 text-amber-400">
                                    <?= str_repeat('★', (int) $row['rating']) . str_repeat('☆', 5 - (int) $row['rating']) ?>
                                </td>
                                <td class="py-3 px-4 text-xs text-slate-400 font-mono">
                                    <?= htmlspecialchars((string) $row['updated_at']) ?>
                                </td>
                                <td class="py-3 px-4 text-right whitespace-nowrap">
                                    <a href="<?= htmlspecialchars((string) $row['source_url']) ?>" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-400 hover:underline mr-3">
                                        Ouvrir ↗
                                    </a>
                                    <form method="POST" class="inline" onsubmit="return confirm('Supprimer cet élément ?');">
                                        <input type="hidden" name="action" value="delete_id">
                                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                        <button type="submit" class="text-xs text-rose-400 hover:text-rose-300 cursor-pointer" title="Supprimer">
                                            🗑️
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <script>
        const sourceData = <?= json_encode($analytics['by_source']) ?>;
        const ratingData = <?= json_encode(array_values($analytics['by_rating'])) ?>;

        new Chart(document.getElementById('sourceChart'), {
            type: 'doughnut',
            data: {
                labels: Object.keys(sourceData),
                datasets: [{
                    data: Object.values(sourceData),
                    backgroundColor: ['#38bdf8', '#fb923c', '#c084fc', '#fbbf24', '#34d399', '#f472b6'],
                    borderColor: '#0f172a',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: '#cbd5e1' } } }
            }
        });

        new Chart(document.getElementById('ratingChart'), {
            type: 'bar',
            data: {
                labels: ['1 ★', '2 ★', '3 ★', '4 ★', '5 ★'],
                datasets: [{
                    label: 'Éléments',
                    data: ratingData,
                    backgroundColor: '#6366f1',
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { ticks: { color: '#94a3b8' }, grid: { display: false } },
                    y: { ticks: { color: '#94a3b8' }, grid: { color: '#1e293b' } }
                }
            }
        });
    </script>
</body>
</html>