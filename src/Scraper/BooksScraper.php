<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Scraper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Jonathan\Datapulse\DTO\ScrapedItem;
use Psr\Log\LoggerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class BooksScraper implements ScraperInterface
{
    private Client $httpClient;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $delayMs = 300,
        private readonly string $baseUrl = 'https://books.toscrape.com',
    ) {
        $this->httpClient = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'timeout' => 15.0,
            'headers' => [
                'User-Agent' => 'DataPulseBot/2.1 (+https://github.com/jonathan/datapulse; PHP 8.4)',
                'Accept' => 'text/html,application/xhtml+xml',
            ],
        ]);
    }

    public function getSourceKey(): string
    {
        return 'books';
    }

    public function getSourceLabel(): string
    {
        return 'Books to Scrape (E-Commerce)';
    }

    /**
     * @param callable(int $page, int $count): void|null $onPageScraped
     * @return list<ScrapedItem>
     */
    public function scrapePages(int $maxPages = 3, ?callable $onPageScraped = null): array
    {
        $items = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $uri = $page === 1 ? 'index.html' : sprintf('catalogue/page-%d.html', $page);

            try {
                $response = $this->httpClient->get($uri);
                $pageItems = $this->parseHtml((string) $response->getBody(), $uri);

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
                $this->logger->error('Erreur crawl Books', ['uri' => $uri, 'error' => $e->getMessage()]);
                break;
            }
        }

        return $items;
    }

    /**
     * @return list<ScrapedItem>
     */
    private function parseHtml(string $html, string $currentUri): array
    {
        $crawler = new Crawler($html);
        $extracted = [];

        $crawler->filter('article.product_pod')->each(function (Crawler $node) use (&$extracted, $currentUri): void {
            $titleNode = $node->filter('h3 a');
            $title = $titleNode->attr('title') ?? trim($titleNode->text());
            $href = $titleNode->attr('href') ?? '';

            $rawPrice = $node->filter('.price_color')->text('0');
            $price = (float) preg_replace('/[^0-9.]/', '', $rawPrice);

            $ratingClass = $node->filter('p.star-rating')->attr('class') ?? '';
            $rating = match (true) {
                str_contains($ratingClass, 'One') => 1,
                str_contains($ratingClass, 'Two') => 2,
                str_contains($ratingClass, 'Three') => 3,
                str_contains($ratingClass, 'Four') => 4,
                str_contains($ratingClass, 'Five') => 5,
                default => 0,
            };

            $availabilityText = trim($node->filter('.instock.availability')->text(''));
            $inStock = str_contains(mb_strtolower($availabilityText), 'in stock');

            $fullUrl = rtrim($this->baseUrl, '/') . '/' . ltrim(str_replace('../', '', $href), '/');
            if (!str_contains($fullUrl, 'catalogue/') && $currentUri !== 'index.html') {
                $fullUrl = rtrim($this->baseUrl, '/') . '/catalogue/' . ltrim(str_replace('../', '', $href), '/');
            }

            $extracted[] = new ScrapedItem(
                sourceKey: $this->getSourceKey(),
                title: $title,
                price: $price,
                metricUnit: '£',
                rating: $rating,
                inStock: $inStock,
                category: 'Livres',
                sourceUrl: $fullUrl,
            );
        });

        return $extracted;
    }
}