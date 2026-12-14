<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Storage;

use Jonathan\Datapulse\DTO\ScrapedItem;
use PDO;

final class MysqlRepository
{
    private PDO $pdo;

    public function __construct(
        string $host,
        string $port,
        string $dbName,
        string $user,
        string $pass,
    ) {
        $serverDsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port);
        $rootPdo = new PDO($serverDsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $rootPdo->exec(sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            str_replace('`', '', $dbName)
        ));

        $dbDsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $dbName);
        $this->pdo = new PDO($dbDsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $this->migrate();
    }

    private function migrate(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS scraped_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            fingerprint CHAR(64) NOT NULL UNIQUE,
            source_key VARCHAR(50) NOT NULL DEFAULT 'books',
            title VARCHAR(255) NOT NULL,
            price DECIMAL(10, 2) NOT NULL,
            metric_unit VARCHAR(16) NOT NULL DEFAULT '£',
            previous_price DECIMAL(10, 2) NULL,
            rating TINYINT UNSIGNED NOT NULL DEFAULT 0,
            in_stock TINYINT(1) NOT NULL DEFAULT 1,
            category VARCHAR(100) NOT NULL,
            source_url VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_source (source_key),
            INDEX idx_rating (rating)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL;

        $this->pdo->exec($sql);

        $columns = $this->pdo->query('SHOW COLUMNS FROM scraped_items')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('source_key', $columns, true)) {
            $this->pdo->exec("ALTER TABLE scraped_items ADD COLUMN source_key VARCHAR(50) NOT NULL DEFAULT 'books' AFTER fingerprint");
        }
        if (!in_array('metric_unit', $columns, true)) {
            $this->pdo->exec("ALTER TABLE scraped_items ADD COLUMN metric_unit VARCHAR(16) NOT NULL DEFAULT '£' AFTER price");
        }
    }

    /**
     * @param list<ScrapedItem> $items
     * @return array{inserted: int, price_changed: int, unchanged: int}
     */
    public function upsertBatch(array $items): array
    {
        $stats = ['inserted' => 0, 'price_changed' => 0, 'unchanged' => 0];

        $selectStmt = $this->pdo->prepare('SELECT id, price FROM scraped_items WHERE fingerprint = :fp LIMIT 1');
        $insertStmt = $this->pdo->prepare(
            'INSERT INTO scraped_items (fingerprint, source_key, title, price, metric_unit, rating, in_stock, category, source_url)
             VALUES (:fp, :source_key, :title, :price, :metric_unit, :rating, :in_stock, :category, :url)'
        );
        $updatePriceStmt = $this->pdo->prepare(
            'UPDATE scraped_items
             SET previous_price = price, price = :new_price, in_stock = :in_stock, rating = :rating
             WHERE id = :id'
        );
        $touchStmt = $this->pdo->prepare(
            'UPDATE scraped_items SET in_stock = :in_stock, rating = :rating WHERE id = :id'
        );

        foreach ($items as $item) {
            $selectStmt->execute(['fp' => $item->fingerprint]);
            /** @var array{id: int, price: string}|false $existing */
            $existing = $selectStmt->fetch();

            if ($existing === false) {
                $insertStmt->execute([
                    'fp' => $item->fingerprint,
                    'source_key' => $item->sourceKey,
                    'title' => $item->title,
                    'price' => $item->price,
                    'metric_unit' => $item->metricUnit,
                    'rating' => $item->rating,
                    'in_stock' => $item->inStock ? 1 : 0,
                    'category' => $item->category,
                    'url' => $item->sourceUrl,
                ]);
                $stats['inserted']++;
                continue;
            }

            $oldPrice = (float) $existing['price'];
            if (abs($oldPrice - $item->price) > 0.001) {
                $updatePriceStmt->execute([
                    'new_price' => $item->price,
                    'in_stock' => $item->inStock ? 1 : 0,
                    'rating' => $item->rating,
                    'id' => $existing['id'],
                ]);
                $stats['price_changed']++;
            } else {
                $touchStmt->execute([
                    'in_stock' => $item->inStock ? 1 : 0,
                    'rating' => $item->rating,
                    'id' => $existing['id'],
                ]);
                $stats['unchanged']++;
            }
        }

        return $stats;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(string $search = '', int $minRating = 0, string $source = ''): array
    {
        $conditions = [];
        $params = [];

        if ($search !== '') {
            $conditions[] = 'title LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($minRating > 0) {
            $conditions[] = 'rating >= :min_rating';
            $params['min_rating'] = $minRating;
        }

        if ($source !== '') {
            $conditions[] = 'source_key = :source';
            $params['source'] = $source;
        }

        $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $stmt = $this->pdo->prepare("SELECT * FROM scraped_items {$where} ORDER BY updated_at DESC, id DESC");
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();
        return $rows;
    }

    /**
     * @return array{
     *     total: int,
     *     sources_count: int,
     *     price_changes: int,
     *     five_stars: int,
     *     by_source: array<string, int>,
     *     by_rating: array<int, int>
     * }
     */
    public function getAnalytics(): array
    {
        $row = $this->pdo->query(
            'SELECT
                COUNT(*) AS total,
                COUNT(DISTINCT source_key) AS sources_count,
                SUM(CASE WHEN previous_price IS NOT NULL THEN 1 ELSE 0 END) AS price_changes,
                SUM(CASE WHEN rating = 5 THEN 1 ELSE 0 END) AS five_stars
             FROM scraped_items'
        )->fetch();

        $bySource = [];
        foreach ($this->pdo->query('SELECT source_key, COUNT(*) AS cnt FROM scraped_items GROUP BY source_key')->fetchAll() as $s) {
            $bySource[(string) $s['source_key']] = (int) $s['cnt'];
        }

        $byRating = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ($this->pdo->query('SELECT rating, COUNT(*) AS cnt FROM scraped_items GROUP BY rating')->fetchAll() as $r) {
            $rat = (int) $r['rating'];
            if (isset($byRating[$rat])) {
                $byRating[$rat] = (int) $r['cnt'];
            }
        }

        return [
            'total' => (int) ($row['total'] ?? 0),
            'sources_count' => (int) ($row['sources_count'] ?? 0),
            'price_changes' => (int) ($row['price_changes'] ?? 0),
            'five_stars' => (int) ($row['five_stars'] ?? 0),
            'by_source' => $bySource,
            'by_rating' => $byRating,
        ];
    }

    public function deleteById(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM scraped_items WHERE id = :id');
        return $stmt->execute(['id' => $id]);
    }

    public function deleteBySource(string $sourceKey): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM scraped_items WHERE source_key = :source');
        $stmt->execute(['source' => $sourceKey]);
        return $stmt->rowCount();
    }

    public function purgeAll(): int
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM scraped_items')->fetchColumn();
        $this->pdo->exec('TRUNCATE TABLE scraped_items');
        return $count;
    }
}