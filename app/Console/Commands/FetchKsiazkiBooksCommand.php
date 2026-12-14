<?php

namespace App\Console\Commands;

use App\Mail\KsiazkiFetchNotification;
use App\Models\Book;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Throwable;

class FetchKsiazkiBooksCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'books:fetch-ksiazki
                            {--file= : Ścieżka do pliku z listą książek (JSON-LD ItemList lub zapisany HTML) zamiast pobierania ze strony}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Pobiera najnowsze książki z serii Żółty Tygrys ze strony ksiazki.pl (JSON-LD) i dodaje brakujące do bazy';

    /**
     * Listing URL on ksiazki.pl sorted by newest first.
     */
    protected string $listUrl = 'https://ksiazki.pl/2-strona-glowna?q=Serie-%C5%BB%C3%B3%C5%82ty+Tygrys&order=product.date_add.desc';

    /**
     * Recipient email address for notifications.
     */
    protected string $notificationEmail = 'zort@zort.eu';

    /**
     * Last error message recorded while loading the book list.
     */
    protected ?string $lastError = null;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->lastError = null;

        $file = $this->option('file');
        $blocks = is_string($file) && $file !== ''
            ? $this->loadListFromFile($file)
            : $this->loadListFromWebsite();

        if ($blocks === null) {
            $this->sendNotificationEmail(
                errorMessage: $this->lastError ?? 'Nie udało się pobrać listy książek z ksiazki.pl.',
            );

            return Command::FAILURE;
        }

        $itemList = $this->findJsonLdByType($blocks, 'ItemList');

        if ($itemList === null || ! isset($itemList['itemListElement']) || ! is_array($itemList['itemListElement'])) {
            $errorMessage = 'Nie znaleziono poprawnego bloku JSON-LD ItemList z listą książek.';
            $this->error($errorMessage);
            $this->sendNotificationEmail(errorMessage: $errorMessage);

            return Command::FAILURE;
        }

        $items = $itemList['itemListElement'];
        $this->info('Znaleziono '.count($items).' pozycji na liście ksiazki.pl.');

        $existingTitles = [];
        $existingUrls = [];

        foreach (Book::query()->get(['title', 'book_url']) as $dbBook) {
            $existingTitles[$this->normalizeTitle($dbBook->title)] = true;

            if (! empty($dbBook->book_url)) {
                $existingUrls[trim($dbBook->book_url)] = true;
            }
        }

        $imageDir = public_path('images/books');

        if (! is_dir($imageDir)) {
            mkdir($imageDir, 0755, true);
        }

        /** @var list<Book> $addedBooks */
        $addedBooks = [];
        /** @var list<string> $warnings */
        $warnings = [];
        $isBlockedByCloudflare = false;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $listTitle = $this->decodeText((string) ($item['name'] ?? ''));
            $itemUrl = trim((string) ($item['url'] ?? ''));

            if ($listTitle === '') {
                continue;
            }

            $normalizedTitle = $this->normalizeTitle($listTitle);

            if (isset($existingTitles[$normalizedTitle]) || ($itemUrl !== '' && isset($existingUrls[$itemUrl]))) {
                continue;
            }

            $this->info("Znaleziono nową książkę na ksiazki.pl: „{$listTitle}” – pobieranie szczegółów...");

            $title = $listTitle;
            $author = 'Wydawnictwo Bellona';
            $description = null;
            $bookUrl = $itemUrl !== '' ? $itemUrl : null;
            $imageUrl = null;
            $imagePath = null;
            $sku = null;

            if ($itemUrl !== '' && ! $isBlockedByCloudflare) {
                try {
                    $productResponse = $this->httpClient()->get($itemUrl);

                    if ($productResponse->successful()) {
                        $productHtml = $productResponse->body();
                        $product = $this->findJsonLdByType($this->extractJsonLdBlocks($productHtml), 'Product');

                        if ($product !== null) {
                            $productName = $this->decodeText((string) ($product['name'] ?? ''));

                            if ($productName !== '') {
                                $title = $productName;
                            }

                            $productDesc = $this->decodeText(strip_tags((string) ($product['description'] ?? '')));

                            if ($productDesc !== '') {
                                $description = $productDesc;
                            }

                            $offerUrl = is_array($product['offers'] ?? null)
                                ? trim((string) ($product['offers']['url'] ?? ''))
                                : '';

                            if ($offerUrl !== '') {
                                $bookUrl = $offerUrl;
                            }

                            $sku = trim((string) ($product['sku'] ?? $product['gtin13'] ?? '')) ?: null;
                            $imageUrl = $this->extractImageUrl($product);
                            $author = $this->extractAuthor($product, $productHtml);
                        } else {
                            $author = $this->extractAuthor([], $productHtml);
                        }
                    } elseif ($this->isCloudflareChallenge($productResponse)) {
                        $isBlockedByCloudflare = true;
                        $warning = "Strona produktu „{$listTitle}” zablokowana przez Cloudflare (HTTP {$productResponse->status()}) – kolejne książki zostaną zapisane tylko z danymi z listy.";
                        $warnings[] = $warning;
                        $this->warn($warning);
                    } else {
                        $warning = "Nie udało się pobrać strony produktu dla „{$listTitle}” (HTTP {$productResponse->status()}).";
                        $warnings[] = $warning;
                        $this->warn($warning);
                    }
                } catch (Throwable $e) {
                    $warning = "Błąd pobierania szczegółów dla „{$listTitle}”: {$e->getMessage()}";
                    $warnings[] = $warning;
                    $this->warn($warning);
                }
            }

            // Re-check normalized title in case Product JSON-LD had a slightly different name
            $finalNormalizedTitle = $this->normalizeTitle($title);

            if (isset($existingTitles[$finalNormalizedTitle]) || ($bookUrl !== null && isset($existingUrls[$bookUrl]))) {
                continue;
            }

            if ($imageUrl !== null) {
                $imagePath = $this->downloadImage($imageUrl, $imageDir, $sku, $title);
            }

            $newBook = Book::create([
                'title' => $title,
                'author' => $author,
                'details' => now()->format('Y-m-d'),
                'description' => $description,
                'book_url' => $bookUrl,
                'image_path' => $imagePath,
                'image_url' => $imageUrl,
                'is_purchased' => false,
            ]);

            $existingTitles[$normalizedTitle] = true;
            $existingTitles[$finalNormalizedTitle] = true;

            if ($bookUrl !== null) {
                $existingUrls[$bookUrl] = true;
            }

            $addedBooks[] = $newBook;
            $this->info(" ✓ Dodano do bazy: „{$newBook->title}” (Autor: {$newBook->author}, Data w details: {$newBook->details})");
        }

        if ($addedBooks !== []) {
            $this->info('Zakończono! Dodano '.count($addedBooks).' nowych książek z ksiazki.pl.');
            $this->sendNotificationEmail(addedBooks: $addedBooks, warnings: $warnings);
        } else {
            $this->info('Brak nowych książek na ksiazki.pl (wszystkie pozycje są już w bazie).');
        }

        return Command::SUCCESS;
    }

    /**
     * Send a notification email via the sendmail transport.
     *
     * @param  list<Book>  $addedBooks
     * @param  list<string>  $warnings
     */
    protected function sendNotificationEmail(array $addedBooks = [], ?string $errorMessage = null, array $warnings = []): void
    {
        $subject = $errorMessage !== null
            ? '[Żółty Tygrys] Błąd pobierania książek z ksiazki.pl'
            : '[Żółty Tygrys] Dodano nowe książki z ksiazki.pl ('.count($addedBooks).')';

        $mailer = Mail::getFacadeRoot() instanceof MailFake
            ? 'sendmail'
            : (app()->runningUnitTests() ? (string) config('mail.default', 'array') : 'sendmail');

        try {
            Mail::mailer($mailer)
                ->to($this->notificationEmail)
                ->send(new KsiazkiFetchNotification(
                    notificationSubject: $subject,
                    addedBooks: $addedBooks,
                    errorMessage: $errorMessage,
                    warnings: $warnings,
                ));
        } catch (Throwable $e) {
            $this->warn("Nie udało się wysłać powiadomienia e-mail: {$e->getMessage()}");
        }
    }

    /**
     * Load JSON-LD blocks from the ksiazki.pl listing page.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function loadListFromWebsite(): ?array
    {
        $this->info("Pobieranie listy książek z ksiazki.pl: {$this->listUrl}");

        try {
            $response = $this->httpClient()->get($this->listUrl);
        } catch (Throwable $e) {
            $this->lastError = "Wystąpił wyjątek podczas pobierania listy z ksiazki.pl: {$e->getMessage()}";
            $this->error($this->lastError);

            return null;
        }

        if ($this->isCloudflareChallenge($response)) {
            $this->lastError = "Strona ksiazki.pl zablokowała zapytanie przez ochronę antybotową Cloudflare (HTTP {$response->status()}).";
            $this->error($this->lastError);
            $this->line('Zapisz listę z przeglądarki do pliku i uruchom: php artisan books:fetch-ksiazki --file=ksiazki.json');

            return null;
        }

        if (! $response->successful()) {
            $this->lastError = "Błąd pobierania strony ksiazki.pl. Status HTTP: {$response->status()}";
            $this->error($this->lastError);

            return null;
        }

        return $this->extractJsonLdBlocks($response->body());
    }

    /**
     * Load JSON-LD blocks from a local file containing raw JSON-LD or saved HTML.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function loadListFromFile(string $file): ?array
    {
        $path = is_file($file) ? $file : base_path($file);

        if (! is_file($path) || ! is_readable($path)) {
            $this->lastError = "Nie znaleziono pliku: {$file}";
            $this->error($this->lastError);

            return null;
        }

        $this->info("Wczytywanie listy książek z pliku: {$path}");

        $content = (string) file_get_contents($path);
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $decoded = json_decode($content, true);

        return is_array($decoded)
            ? $this->flattenJsonLd($decoded)
            : $this->extractJsonLdBlocks($content);
    }

    /**
     * Build a pre-configured HTTP client for ksiazki.pl requests.
     */
    protected function httpClient(): PendingRequest
    {
        return Http::withOptions(['verify' => false])
            ->connectTimeout(5)
            ->timeout(15)
            ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
            ->withHeaders([
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'pl-PL,pl;q=0.9,en-US;q=0.8,en;q=0.7',
            ])
            ->withOptions([
                'curl' => [
                    CURLOPT_RESOLVE => [
                        'ksiazki.pl:443:94.152.206.200',
                        'ksiazki.pl:80:94.152.206.200',
                    ],
                    // CURLOPT_DNS_USE_GLOBAL_CACHE => false,
                ],
            ]);
    }

    /**
     * Determine whether the response is a Cloudflare bot-protection block.
     */
    protected function isCloudflareChallenge(Response $response): bool
    {
        if (! in_array($response->status(), [403, 429, 503], true)) {
            return false;
        }

        if (strtolower($response->header('cf-mitigated')) === 'challenge') {
            return true;
        }

        $body = $response->body();

        return str_contains($body, '/cdn-cgi/challenge-platform/')
            || str_contains($body, 'cf-chl-')
            || str_contains($body, '<title>Just a moment...</title>');
    }

    /**
     * Extract and decode all JSON-LD blocks from an HTML document.
     *
     * @return list<array<string, mixed>>
     */
    protected function extractJsonLdBlocks(string $html): array
    {
        if (preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches) === false) {
            return [];
        }

        $blocks = [];

        foreach ($matches[1] as $raw) {
            $trimmed = trim($raw);

            if ($trimmed === '') {
                continue;
            }

            $decoded = json_decode($trimmed, true);

            if (! is_array($decoded)) {
                $sanitized = preg_replace('/[\x00-\x1F]/u', ' ', $trimmed);
                $decoded = is_string($sanitized) ? json_decode($sanitized, true) : null;
            }

            if (! is_array($decoded)) {
                continue;
            }

            array_push($blocks, ...$this->flattenJsonLd($decoded));
        }

        return $blocks;
    }

    /**
     * Flatten a decoded JSON-LD document (single node, list or @graph) into a list of nodes.
     *
     * @param  array<mixed>  $decoded
     * @return list<array<string, mixed>>
     */
    protected function flattenJsonLd(array $decoded): array
    {
        $nodes = isset($decoded['@graph']) && is_array($decoded['@graph'])
            ? $decoded['@graph']
            : (array_is_list($decoded) ? $decoded : [$decoded]);

        return array_values(array_filter($nodes, 'is_array'));
    }

    /**
     * Find the first JSON-LD block matching the given @type.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, mixed>|null
     */
    protected function findJsonLdByType(array $blocks, string $type): ?array
    {
        foreach ($blocks as $block) {
            $blockType = $block['@type'] ?? null;

            if ($blockType === $type || (is_array($blockType) && in_array($type, $blockType, true))) {
                return $block;
            }
        }

        return null;
    }

    /**
     * Extract the highest-resolution cover image URL from a Product JSON-LD block.
     *
     * @param  array<string, mixed>  $product
     */
    protected function extractImageUrl(array $product): ?string
    {
        $offerImages = is_array($product['offers'] ?? null) ? ($product['offers']['image'] ?? null) : null;

        if (is_array($offerImages) && ! empty($offerImages[0]) && is_string($offerImages[0])) {
            return trim($offerImages[0]);
        }

        if (is_string($offerImages) && trim($offerImages) !== '') {
            return trim($offerImages);
        }

        $image = $product['image'] ?? null;

        if (is_array($image) && ! empty($image[0]) && is_string($image[0])) {
            return trim($image[0]);
        }

        if (is_string($image) && trim($image) !== '') {
            return trim($image);
        }

        return null;
    }

    /**
     * Extract the author name from Product JSON-LD or product page HTML.
     *
     * @param  array<string, mixed>  $product
     */
    protected function extractAuthor(array $product, string $html): string
    {
        $jsonAuthor = $product['author'] ?? null;

        if (is_string($jsonAuthor) && trim($jsonAuthor) !== '') {
            return $this->decodeText($jsonAuthor);
        }

        if (is_array($jsonAuthor)) {
            if (isset($jsonAuthor['name']) && is_string($jsonAuthor['name']) && trim($jsonAuthor['name']) !== '') {
                return $this->decodeText($jsonAuthor['name']);
            }

            if (isset($jsonAuthor[0]['name']) && is_string($jsonAuthor[0]['name']) && trim($jsonAuthor[0]['name']) !== '') {
                return $this->decodeText($jsonAuthor[0]['name']);
            }
        }

        if (preg_match('/<dt[^>]*>\s*Autor(?:zy)?\s*:?\s*<\/dt>\s*<dd[^>]*>(.*?)<\/dd>/isu', $html, $match)) {
            $parsed = $this->decodeText(strip_tags($match[1]));

            if ($parsed !== '') {
                return $parsed;
            }
        }

        if (preg_match('/<a[^>]+href=["\'][^"\']*autor[^"\']*["\'][^>]*>([^<]+)<\/a>/isu', $html, $match)) {
            $parsed = $this->decodeText($match[1]);

            if ($parsed !== '') {
                return $parsed;
            }
        }

        $brand = is_array($product['brand'] ?? null) ? trim((string) ($product['brand']['name'] ?? '')) : '';

        return $brand !== '' ? $this->decodeText($brand) : 'Wydawnictwo Bellona';
    }

    /**
     * Download the book cover image to public/images/books.
     */
    protected function downloadImage(string $imageUrl, string $imageDir, ?string $sku, string $title): ?string
    {
        $urlPath = parse_url($imageUrl, PHP_URL_PATH);
        $ext = is_string($urlPath) ? (pathinfo($urlPath, PATHINFO_EXTENSION) ?: 'jpg') : 'jpg';
        $baseName = $sku !== null ? 'ksiazki_'.preg_replace('/[^A-Za-z0-9_-]/', '', $sku) : 'ksiazki_'.Str::slug($title);
        $filename = "{$baseName}.{$ext}";
        $destination = "{$imageDir}/{$filename}";

        if (file_exists($destination) && filesize($destination) > 0) {
            return "/images/books/{$filename}";
        }

        try {
            $imgResponse = $this->httpClient()->get($imageUrl);

            if ($imgResponse->successful() && $imgResponse->body() !== '') {
                file_put_contents($destination, $imgResponse->body());

                return "/images/books/{$filename}";
            }
        } catch (Throwable $e) {
            $this->warn("Nie udało się pobrać okładki dla „{$title}”: {$e->getMessage()}");
        }

        return null;
    }

    /**
     * Decode HTML entities and normalize whitespace.
     */
    protected function decodeText(string $text): string
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $decoded));
    }

    /**
     * Normalize book title for deduplication comparisons.
     */
    protected function normalizeTitle(string $text): string
    {
        $normalized = mb_strtolower($this->decodeText($text), 'UTF-8');
        $normalized = (string) preg_replace('/[„”"\'’\-–—:.,!?]/u', '', $normalized);

        return trim((string) preg_replace('/\s+/u', ' ', $normalized));
    }
}
