<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Scraper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Jonathan\Datapulse\DTO\ScrapedItem;
use Psr\Log\LoggerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class HackerNewsScraper implements ScraperInterface
{
    private Client $httpClient;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $delayMs = 500,
    ) {
        $this->httpClient = new Client([
            'base_uri' => 'https://news.ycombinator.com/',
            'timeout' => 15.0,
            'headers' => [
                'User-Agent' => 'DataPulseBot/2.1 (+https://github.com/jonathan/datapulse; PHP 8.4)',
            ],
        ]);
    }

    public function getSourceKey(): string
    {
        return 'hackernews';
    }

    public function getSourceLabel(): string
    {
        return 'Hacker News (Veille Tech)';
    }

    /**
     * @param callable(int $page, int $count): void|null $onPageScraped
     * @return list<ScrapedItem>
     */
    public function scrapePages(int $maxPages = 2, ?callable $onPageScraped = null): array
    {
        $items = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $uri = $page === 1 ? 'news' : sprintf('news?p=%d', $page);

            try {
                $response = $this->httpClient->get($uri);
                $pageItems = $this->parseHtml((string) $response->getBody());

                foreach ($pageItems as $item) {
                    $items[] = $item;
                }

                if ($onPageScraped !== null) {
                    $onPageScraped($page, count($pageItems));
                }

                if ($page < $maxPages && $this->delayMs > 0) {
                    usleep($this->delayMs * 1000);
                }
            } catch (GuzzleException $e) {
                $this->logger->error('Erreur crawl HackerNews', ['uri' => $uri, 'error' => $e->getMessage()]);
                break;
            }
        }

        return $items;
    }

    /**
     * @return list<ScrapedItem>
     */
    private function parseHtml(string $html): array
    {
        $crawler = new Crawler($html);
        $extracted = [];

        $crawler->filter('tr.athing')->each(function (Crawler $row) use (&$extracted): void {
            $titleLink = $row->filter('span.titleline > a')->first();
            if ($titleLink->count() === 0) {
                return;
            }

            $title = trim($titleLink->text());
            $href = $titleLink->attr('href') ?? '';
            if (!str_starts_with($href, 'http')) {
                $href = 'https://news.ycombinator.com/' . ltrim($href, '/');
            }

            $subtextRow = $row->nextAll()->first();
            $scoreText = $subtextRow->filter('span.score')->count() > 0
                ? $subtextRow->filter('span.score')->text('0 points')
                : '0 points';
            $points = (float) preg_replace('/[^0-9]/', '', $scoreText);

            $rating = match (true) {
                $points >= 300 => 5,
                $points >= 150 => 4,
                $points >= 60 => 3,
                $points >= 20 => 2,
                default => 1,
            };

            $extracted[] = new ScrapedItem(
                sourceKey: $this->getSourceKey(),
                title: $title,
                price: $points,
                metricUnit: 'pts',
                rating: $rating,
                inStock: true,
                category: 'Tech News',
                sourceUrl: $href,
            );
        });

        return $extracted;
    }
}