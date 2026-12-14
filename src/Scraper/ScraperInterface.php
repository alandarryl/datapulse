<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Scraper;

use Jonathan\Datapulse\DTO\ScrapedItem;

interface ScraperInterface
{
    public function getSourceKey(): string;

    public function getSourceLabel(): string;

    /**
     * @param callable(int $page, int $count): void|null $onPageScraped
     * @return list<ScrapedItem>
     */
    public function scrapePages(int $maxPages = 3, ?callable $onPageScraped = null): array;
}