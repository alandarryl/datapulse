# 📊 DataPulse — Moteur de Web Scraping Multi-Sources & Veille Analytique (PHP 8.4)

**DataPulse** est une plateforme hybride (CLI + Tableau de bord Web) développée en **PHP 8.4**. Elle permet d'extraire, normaliser et analyser des données provenant aussi bien de **connecteurs spécialisés pré-configurés** (*Hacker News*, *Books to Scrape*, *Quotes to Scrape*) que de **n'importe quelle URL publique libre** (via auto-détection DOM ou sélecteurs CSS personnalisés).

---

## 🎯 Architecture & Fonctionnement

Le moteur repose sur le **Design Pattern Strategy (`ScraperInterface`)** : chaque source web est encapsulée dans son propre adaptateur HTTP/DOM, mais toutes produisent le même DTO immuable (`ScrapedItem`).

1. **Double mode de collecte :**
   * **Sources pré-configurées :** Gestion de la pagination multi-pages, *rate-limiting* configurable et extraction de métriques métiers (prix en `£`, points de popularité `pts`, tags).
   * **Connecteur Universel (`GenericUrlScraper`) :** Accepte n'importe quelle URL (`https://...`), résout automatiquement les liens relatifs et extrait les articles principaux en mode auto-détection ou via sélecteurs CSS (`--item-selector`, `--title-selector`, `--metric-selector`).
2. **Déduplication SHA-256 & Suivi historique (`MysqlRepository`) :** Chaque enregistrement reçoit une empreinte cryptographique unique. À chaque passage, DataPulse distingue les **nouveaux ajouts**, les **variations de valeur/score** (`previous_price`) et les **doublons inchangés**.
3. **Visualisation & Export (`Chart.js` + `League CSV`) :** Dashboard analytique temps réel avec graphiques interactifs, filtres dynamiques par domaine et export CSV (`UTF-8 BOM`).

---

## 🏗️ Structure du projet

```text
datapulse/
├── bin/
│   └── console                         # Point d'entrée CLI (Symfony Console)
├── public/
│   └── index.php                       # Dashboard Web (KPIs, Graphiques Chart.js, Lanceur CLI)
├── src/
│   ├── Command/
│   │   └── ScrapeRunCommand.php        # Commande CLI multi-sources et URL libre
│   ├── DTO/
│   │   └── ScrapedItem.php             # DTO PHP 8.4 readonly + hash SHA-256
│   ├── Scraper/
│   │   ├── ScraperInterface.php        # Contrat commun des extracteurs (Strategy Pattern)
│   │   ├── BooksScraper.php            # Adaptateur catalogue e-commerce
│   │   ├── HackerNewsScraper.php       # Adaptateur veille technologique (Hacker News)
│   │   ├── QuotesScraper.php           # Adaptateur citations & auteurs
│   │   └── GenericUrlScraper.php       # Extracteur universel (Auto-détection & CSS custom)
│   └── Storage/
│       ├── MysqlRepository.php         # Auto-migration SQL, upsert et agrégations KPIs
│       └── CsvExporter.php             # Génération d'exports CSV (League CSV)
├── storage/
│   ├── exports/                        # Fichiers CSV horodatés
│   └── logs/                           # Journaux Monolog
├── .env.example                        # Modèle de configuration environnementale
└── README.md                           # Documentation du projet



💻 Guide d'utilisation
En ligne de commande (CLI)
Bash
# 1. Aspirer toutes les sources intégrées (Books, Hacker News, Quotes) sur 2 pages
php bin/console app:scrape:run --source=all --pages=2

# 2. Aspirer une source spécifique et générer un fichier CSV
php bin/console app:scrape:run --source=hackernews --pages=2 --export-csv

# 3. Aspirer n'importe quelle URL publique en mode auto-détection
php bin/console app:scrape:run --url="[https://www.php.net/](https://www.php.net/)"

# 4. Aspirer une URL avec des sélecteurs CSS personnalisés
php bin/console app:scrape:run --url="[https://exemple.com](https://exemple.com)" --item-selector="article" --title-selector="h2 a"
Via le Dashboard Web
Bash
php -S localhost:8001 -t public
Ouvrez ensuite http://localhost:8001 dans votre navigateur pour lancer des collectes, explorer les graphiques et exporter vos données.

🧪 Qualité de code
Bash
vendor/bin/phpstan analyse src bin/console public/index.php --level=6 --memory-limit=51