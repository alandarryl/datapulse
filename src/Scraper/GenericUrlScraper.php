<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Scraper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Jonathan\Datapulse\DTO\ScrapedItem;
use Psr\Log\LoggerInterface;
use Symfony\Component\DomCrawler\Crawler;

final class GenericUrlScraper implements ScraperInterface
{
    private Client $httpClient;
    private string $sourceKey;

    public function __construct(
        private readonly string $targetUrl,
        private readonly LoggerInterface $logger,
        private readonly string $itemSelector = '',
        private readonly string $titleSelector = '',
        private readonly string $metricSelector = '',
    ) {
        $host = parse_url($this->targetUrl, PHP_URL_HOST) ?: 'custom-web';
        $this->sourceKey = preg_replace('/^www\./', '', (string) $host) ?: 'custom-web';

        $this->httpClient = new Client([
            'timeout' => 15.0,
            'headers' => [
                'User-Agent' => 'DataPulseBot/2.1 (+https://github.com/jonathan/datapulse; PHP 8.4)',
                'Accept' => 'text/html,application/xhtml+xml',
            ],
        ]);
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    public function getSourceLabel(): string
    {
        return sprintf('URL Personnalisée (%s)', $this->sourceKey);
    }

    /**
     * @param callable(int $page, int $count): void|null $onPageScraped
     * @return list<ScrapedItem>
     */
    public function scrapePages(int $maxPages = 1, ?callable $onPageScraped = null): array
    {
        try {
            $response = $this->httpClient->get($this->targetUrl);
            $html = (string) $response->getBody();
            $items = $this->parseHtml($html);

            if ($onPageScraped !== null) {
                $onPageScraped(1, count($items));
            }

            return $items;
        } catch (GuzzleException $e) {
            $this->logger->error('Erreur crawl URL personnalisée', [
                'url' => $this->targetUrl,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }
    

    /**
     * @return list<ScrapedItem>
     */
    private function parseHtml(string $html): array
    {
        $crawler = new Crawler($html);
        $extracted = [];

        // Mode 1 : L'utilisateur a fourni ses propres sélecteurs CSS
        if ($this->itemSelector !== '') {
            $crawler->filter($this->itemSelector)->each(function (Crawler $node) use (&$extracted): void {
                $titleNode = $this->titleSelector !== '' ? $node->filter($this->titleSelector)->first() : $node;
                if ($titleNode->count() === 0) {
                    return;
                }

                $title = trim($titleNode->attr('title') ?? $titleNode->text(''));
                if ($title === '') {
                    return;
                }

                $linkNode = $titleNode->nodeName() === 'a' ? $titleNode : $node->filter('a')->first();
                $href = $linkNode->count() > 0 ? ($linkNode->attr('href') ?? $this->targetUrl) : $this->targetUrl;
                $fullUrl = $this->resolveUrl($href);

                $metricValue = 0.0;
                $metricUnit = 'val';
                if ($this->metricSelector !== '' && $node->filter($this->metricSelector)->count() > 0) {
                    $rawMetric = $node->filter($this->metricSelector)->first()->text('0');
                    $metricValue = (float) preg_replace('/[^0-9.]/', '', $rawMetric);
                    $metricUnit = str_contains($rawMetric, '€') ? '€' : (str_contains($rawMetric, '$') ? '$' : (str_contains($rawMetric, '£') ? '£' : 'val'));
                }

                $extracted[] = new ScrapedItem(
                    sourceKey: $this->sourceKey,
                    title: mb_strimwidth($title, 0, 220, '…'),
                    price: $metricValue,
                    metricUnit: $metricUnit,
                    rating: $metricValue > 0 ? 4 : 3,
                    inStock: true,
                    category: 'Custom CSS',
                    sourceUrl: $fullUrl,
                );
            });

            return $extracted;
        }

        // Mode 2 : Auto-détection intelligente des titres/articles principaux de la page
        $seenTitles = [];
        $crawler->filter('article a, h1 a, h2 a, h3 a, .title a, .post-title a')->each(function (Crawler $link) use (&$extracted, &$seenTitles): void {
            $title = trim(preg_replace('/\s+/', ' ', $link->text('')) ?? '');
            $href = trim((string) ($link->attr('href') ?? ''));

            // Ignorer les liens trop courts (menus, boutons "Lire la suite") ou ancres
            if (mb_strlen($title) < 18 || $href === '' || str_starts_with($href, '#') || str_starts_with($href, 'javascript:')) {
                return;
            }

            $normalizedKey = mb_strtolower($title);
            if (isset($seenTitles[$normalizedKey])) {
                return;
            }
            $seenTitles[$normalizedKey] = true;

            $wordCount = count(explode(' ', $title));
            $rating = match (true) {
                $wordCount >= 10 => 5,
                $wordCount >= 7 => 4,
                $wordCount >= 4 => 3,
                default => 2,
            };

            $extracted[] = new ScrapedItem(
                sourceKey: $this->sourceKey,
                title: mb_strimwidth($title, 0, 220, '…'),
                price: (float) $wordCount,
                metricUnit: 'mots',
                rating: $rating,
                inStock: true,
                category: 'Auto-Détection',
                sourceUrl: $this->resolveUrl($href),
            );
        });

        return array_slice($extracted, 0, 40);
    }

    private function resolveUrl(string $href): string
    {
        if (str_starts_with($href, 'http://') || str_starts_with($href, 'https://')) {
            return $href;
        }

        $parts = parse_url($this->targetUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';

        return sprintf('%s://%s/%s', $scheme, $host, ltrim($href, '/'));
    }
}