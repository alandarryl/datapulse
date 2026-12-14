<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Scraper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Jonathan\Datapulse\DTO\ScrapedItem;
use Psr\Log\LoggerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class QuotesScraper implements ScraperInterface
{
    private Client $httpClient;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $delayMs = 300,
    ) {
        $this->httpClient = new Client([
            'base_uri' => 'https://quotes.toscrape.com/',
            'timeout' => 15.0,
            'headers' => [
                'User-Agent' => 'DataPulseBot/2.1 (+https://github.com/jonathan/datapulse; PHP 8.4)',
            ],
        ]);
    }

    public function getSourceKey(): string
    {
        return 'quotes';
    }

    public function getSourceLabel(): string
    {
        return 'Quotes to Scrape (Culture)';
    }

    /**
     * @param callable(int $page, int $count): void|null $onPageScraped
     * @return list<ScrapedItem>
     */
    public function scrapePages(int $maxPages = 2, ?callable $onPageScraped = null): array
    {
        $items = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $uri = sprintf('page/%d/', $page);

            try {
                $response = $this->httpClient->get($uri);
                $pageItems = $this->parseHtml((string) $response->getBody(), $uri);

                if ($pageItems === []) {
                    break;
                }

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
                $this->logger->error('Erreur crawl Quotes', ['uri' => $uri, 'error' => $e->getMessage()]);
                break;
            }
        }

        return $items;
    }

    /**
     * @return list<ScrapedItem>
     */
    private function parseHtml(string $html, string $uri): array
    {
        $crawler = new Crawler($html);
        $extracted = [];

        $crawler->filter('div.quote')->each(function (Crawler $node) use (&$extracted, $uri): void {
            $quoteText = trim($node->filter('span.text')->text(''), "“”\" \t\n\r");
            $author = trim($node->filter('small.author')->text('Inconnu'));
            $tagsCount = $node->filter('div.tags a.tag')->count();
            $authorHref = $node->filter('span a')->attr('href') ?? $uri;

            $title = sprintf('[%s] %s', $author, mb_strimwidth($quoteText, 0, 140, '…'));

            $extracted[] = new ScrapedItem(
                sourceKey: $this->getSourceKey(),
                title: $title,
                price: (float) $tagsCount,
                metricUnit: 'tags',
                rating: min(5, max(1, $tagsCount)),
                inStock: true,
                category: $author,
                sourceUrl: 'https://quotes.toscrape.com/' . ltrim($authorHref, '/'),
            );
        });

        return $extracted;
    }
}