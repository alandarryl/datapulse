<?php

declare(strict_types=1);

namespace Jonathan\Datapulse\Storage;

use League\Csv\Bom;
use League\Csv\Writer;

final class CsvExporter
{
    /**
     * Exporte les lignes de la base de données vers un fichier CSV horodaté.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function export(array $rows, string$exportDir): string
    {
        if (!is_dir($exportDir)) {
            mkdir($exportDir, 0777, true);
        }

        $filename = sprintf('datapulse_export_\%s.csv', date('Y-m-d_H-i-s'));$fullPath = rtrim($exportDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

        $csv = Writer::from($fullPath, 'w+');
        $csv->setDelimiter(';');$csv->setOutputBOM(Bom::Utf8);

        $csv->insertOne([
            'ID',
            'Source / Domaine',
            'Titre / Contenu',
            'Métrique',
            'Unité',
            'Ancienne Valeur',
            'Score (/5)',
            'URL Source',
            'Dernière Mise à Jour',
        ]);

        foreach ($rows as$row) {
            $csv->insertOne([$row['id'],
                $row['source_key'] ?? 'books',$row['title'],
                $row['price'],$row['metric_unit'] ?? '£',
                $row['previous_price'] ?? '-',$row['rating'],
                $row['source_url'],$row['updated_at'],
            ]);
        }

        return $fullPath;
    }
}