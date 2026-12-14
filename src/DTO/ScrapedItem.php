<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\DTO;

final readonly class ScrapedItem
{
    public string $fingerprint;

    public function __construct(
        public string $sourceKey,
        public string $title,
        public float $price,
        public string $metricUnit,
        public int $rating,
        public bool $inStock,
        public string $category,
        public string $sourceUrl,
    ) {
        $this->fingerprint = hash('sha256', $this->sourceKey . '|' . mb_strtolower(trim($this->title)) . '|' . $this->sourceUrl);
    }
}