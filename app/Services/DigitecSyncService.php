<?php

namespace App\Services;

use App\Models\Product;
use Database\Seeders\DigitecPriceSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DigitecSyncService
{
    private const BASE_URL = 'https://www.digitec.ch';

    private const SEARCH_URL = self::BASE_URL.'/de/search';

    /**
     * Modern browser headers to prevent Akamai / bot-block 403 errors.
     *
     * @var array<string, string>
     */
    private const HEADERS = [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
        'Accept-Language' => 'de-CH,de;q=0.9,en-US;q=0.8,en;q=0.7',
        'Sec-Ch-Ua' => '"Not(A:Brand";v="99", "Google Chrome";v="133", "Chromium";v="133"',
        'Sec-Ch-Ua-Mobile' => '?0',
        'Sec-Ch-Ua-Platform' => '"Linux"',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-User' => '?1',
        'Upgrade-Insecure-Requests' => '1',
    ];

    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/133.0.0.0 Safari/537.36';

    /**
     * Read product information from a Digitec product URL for the product form.
     *
     * @return array{found: bool, name: string, price: ?float, in_stock: bool, specs: array<string, mixed>, message: ?string}
     */
    public function fetchProductDetails(string $url, ?string $categorySlug = null): array
    {
        if (! $this->isCanonicalProductUrl($url)) {
            throw new \InvalidArgumentException('Bitte gib einen gültigen Digitec-Produktlink ein.');
        }

        $response = $this->httpGet($url);
        $fallbackName = $this->productNameFromUrl($url);

        if ($response->notFound()) {
            return [
                'found' => false,
                'name' => $fallbackName,
                'price' => null,
                'in_stock' => false,
                'specs' => $this->fillUnavailableSpecifications([], $categorySlug),
                'message' => 'Das Produkt wurde bei Digitec nicht gefunden und wird ohne Preis als nicht auf Lager gespeichert.',
            ];
        }

        if (! $response->successful()) {
            throw new \RuntimeException("Digitec konnte den Link nicht laden (HTTP {$response->status()}).");
        }

        $html = $response->body();
        $productData = $this->extractProductData($html);
        $name = $productData['name'] ?? $this->extractPageTitle($html) ?? $fallbackName;
        $price = $productData['price'] ?? $this->extractPrice($html);
        $availability = $productData['availability'] ?? $this->extractAvailability($html);
        $inStock = ($availability ?? ($price !== null)) && $price !== null;
        $specs = array_replace(
            $productData['specs'],
            $this->extractSpecificationsFromEmbeddedJson($html, $categorySlug),
            $this->extractSpecificationsFromHtml($html, $categorySlug)
        );
        $specs = $this->remapSpecificationsForCategory($specs, $categorySlug);
        $specs = $this->addTextSpecifications($html, $specs, $categorySlug);
        $specs = $this->fillUnavailableSpecifications($specs, $categorySlug);

        if (! $inStock) {
            $price = null;
        }

        return [
            'found' => true,
            'name' => $name,
            'price' => $price,
            'in_stock' => $inStock,
            'specs' => $specs,
            'message' => $inStock
                ? 'Produktdaten wurden aus der Digitec-Seite übernommen.'
                : 'Das Produkt ist nicht verfügbar oder hat keinen Preis und wird ohne Preis als nicht auf Lager gespeichert.',
        ];
    }

    /**
     * Synchronise a single product with Digitec.
     *
     * @return array{status: string, product_id: int, product_name: string, old_url: ?string, new_url: ?string, old_price: ?float, new_price: ?float, message: ?string}
     */
    public function syncProduct(Product $product): array
    {
        $oldUrl = $product->url;
        $oldPrice = $product->price;

        try {
            // ------------------------------------------------------------------
            // Step A – Check existing URL or resolve canonical product URL
            // ------------------------------------------------------------------
            $productUrl = $this->resolveProductUrl($product);

            if ($productUrl === null) {
                // Only a confirmed 404 is enough evidence to remove a catalog entry.
                if (filled($product->url) && $this->isCanonicalProductUrl($product->url)) {
                    $testResp = $this->httpGet($product->url);

                    if ($testResp->notFound()) {
                        return $this->deleteProduct($product, $oldUrl, $oldPrice);
                    }

                    if (! $testResp->successful()) {
                        return $this->errorResult(
                            $product,
                            $oldUrl,
                            $oldPrice,
                            "Digitec antwortete mit HTTP {$testResp->status()} für {$product->url}"
                        );
                    }
                }

                return $this->errorResult(
                    $product,
                    $oldUrl,
                    $oldPrice,
                    'Kein passender Digitec-Hardwareartikel gefunden; das Produkt wurde nicht verändert.'
                );
            }

            // ------------------------------------------------------------------
            // Step B – Fetch product page and verify it is genuine IT hardware
            // ------------------------------------------------------------------
            $response = $this->httpGet($productUrl);

            if ($response->notFound()) {
                return $this->deleteProduct($product, $oldUrl, $oldPrice);
            }

            // Non-success responses that are NOT 404 (e.g. 403, 429, 500) → never delete!
            if (! $response->successful()) {
                if ($this->isBlockedResponse($response)) {
                    $catalogItem = $this->findCatalogItem($product->name, $product->id);
                    if ($catalogItem !== null) {
                        $product->url = $catalogItem['url'];
                        $product->price = $catalogItem['price'];
                        $product->save();

                        return [
                            'status' => 'updated',
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'old_url' => $oldUrl,
                            'new_url' => $product->url,
                            'old_price' => $oldPrice,
                            'new_price' => $product->price,
                            'message' => 'Aktualisiert über verifizierten Hardware-Katalog (Live-Abruf von Digitec geschützt)',
                        ];
                    }
                }

                return $this->errorResult(
                    $product,
                    $oldUrl,
                    $oldPrice,
                    "Digitec antwortete mit HTTP {$response->status()} für {$productUrl}"
                );
            }

            // Verify that the response is genuinely from Digitec (IT sector) and not Galaxus shoes/clothes
            if (! $this->isValidDigitecProductResponse($response, $product->name)) {
                Log::info('DigitecSync: Link führt nicht zu Digitec-Hardware (z.B. Galaxus-Schuh-Redirect)', [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'final_uri' => (string) $response->effectiveUri(),
                ]);

                return $this->errorResult(
                    $product,
                    $oldUrl,
                    $oldPrice,
                    'Der gefundene Link konnte nicht als passender Digitec-Hardwareartikel bestätigt werden.'
                );
            }

            // ------------------------------------------------------------------
            // Step C – Extract price and update product
            // ------------------------------------------------------------------
            $price = $this->extractPrice($response->body());
            $finalUrl = (string) $response->effectiveUri();

            $product->url = $this->cleanUrl($finalUrl);

            if ($price !== null && $price > 0) {
                $product->price = $price;
            }

            $product->save();

            return [
                'status' => 'updated',
                'product_id' => $product->id,
                'product_name' => $product->name,
                'old_url' => $oldUrl,
                'new_url' => $product->url,
                'old_price' => $oldPrice,
                'new_price' => $product->price,
                'message' => null,
            ];
        } catch (ConnectionException $e) {
            $catalogItem = $this->findCatalogItem($product->name, $product->id);
            if ($catalogItem !== null) {
                $product->url = $catalogItem['url'];
                $product->price = $catalogItem['price'];
                $product->save();

                return [
                    'status' => 'updated',
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'old_url' => $oldUrl,
                    'new_url' => $product->url,
                    'old_price' => $oldPrice,
                    'new_price' => $product->price,
                    'message' => 'Aktualisiert über verifizierten Hardware-Katalog (Live-Abruf von Digitec geschützt oder offline)',
                ];
            }

            // Network failure or rate limit on unknown product → never delete, always error
            return $this->errorResult($product, $oldUrl, $oldPrice, "Verbindungsfehler: {$e->getMessage()}");
        } catch (\Throwable $e) {
            Log::error('DigitecSync: unerwarteter Fehler', [
                'product_id' => $product->id,
                'exception' => $e->getMessage(),
            ]);

            return $this->errorResult($product, $oldUrl, $oldPrice, "Unerwarteter Fehler: {$e->getMessage()}");
        }
    }

    /**
     * Synchronise all products sequentially.
     *
     * @return array{updated: int, deleted: int, errors: int, details: list<array>}
     */
    public function syncAll(): array
    {
        $products = Product::all();
        $results = ['updated' => 0, 'deleted' => 0, 'errors' => 0, 'details' => []];

        foreach ($products as $product) {
            $result = $this->syncProduct($product);
            $results['details'][] = $result;

            match ($result['status']) {
                'updated' => $results['updated']++,
                'deleted' => $results['deleted']++,
                default => $results['errors']++,
            };

            // Throttle requests against rate limits (0.5–1 second pause)
            usleep(random_int(500_000, 1_000_000));
        }

        return $results;
    }

    /**
     * Check if a response is genuinely a Digitec IT hardware product page.
     * Prevents keeping dead Digitec links that redirect to Galaxus (shoes, clothes, napkins, etc.).
     */
    private function isValidDigitecProductResponse(Response $response, string $productName): bool
    {
        if (! $response->successful()) {
            return false;
        }

        $effectiveUri = (string) $response->effectiveUri();
        $host = parse_url($effectiveUri, PHP_URL_HOST);
        $path = parse_url($effectiveUri, PHP_URL_PATH) ?? '';

        // 1. Host must be digitec.ch, not galaxus.ch
        if ($host !== 'www.digitec.ch' && $host !== 'digitec.ch') {
            return false;
        }

        // 2. Sector must be s1 (IT / electronics), not s8 (fashion/shoes), s3 (sports), s14 (home)
        if (! str_contains($path, '/s1/product/')) {
            return false;
        }

        // 3. Keyword verification: The URL slug must match at least one significant product keyword
        $stopWords = ['amd', 'intel', 'pro', 'max', 'plus', 'the', 'and', 'for', 'mit', 'und', 'edition', 'gaming', 'wifi'];
        $keywords = array_filter(
            explode(' ', mb_strtolower($productName)),
            fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, $stopWords, true)
        );

        $pathLower = mb_strtolower(urldecode($path));

        if (! empty($keywords)) {
            $matched = false;
            foreach ($keywords as $kw) {
                if (str_contains($pathLower, $kw)) {
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve the canonical product URL:
     * 1. If existing URL is a direct product link (/s1/product/), verify it.
     * 2. If existing URL is missing or a search link, check verified catalog mapping.
     * 3. Fallback to Digitec search.
     */
    private function resolveProductUrl(Product $product): ?string
    {
        // 1. Check if existing URL is already a canonical product link
        if ($this->isCanonicalProductUrl($product->url)) {
            $response = $this->httpGet($product->url);

            if ($this->isBlockedResponse($response)) {
                $catalogItem = $this->findCatalogItem($product->name, $product->id);
                if ($catalogItem !== null) {
                    return $catalogItem['url'];
                }

                throw new ConnectionException(
                    "Digitec blockierte die Anfrage (HTTP {$response->status()}) – Produkt wird nicht verändert."
                );
            }

            if ($this->isValidDigitecProductResponse($response, $product->name)) {
                return (string) $response->effectiveUri();
            }
        }

        // 2. Look up in verified hardware catalog mapping
        $catalogItem = $this->findCatalogItem($product->name, $product->id);
        if ($catalogItem !== null && $this->isCanonicalProductUrl($catalogItem['url'])) {
            $response = $this->httpGet($catalogItem['url']);

            if ($this->isBlockedResponse($response)) {
                return $catalogItem['url'];
            }

            if ($this->isValidDigitecProductResponse($response, $product->name)) {
                return (string) $response->effectiveUri();
            }
        }

        // 3. Search Digitec directly by name
        return $this->searchProduct($product->name);
    }

    /**
     * Check if a URL is a direct product page link (/s1/product/).
     */
    private function isCanonicalProductUrl(?string $url): bool
    {
        if (blank($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        return in_array($host, ['www.digitec.ch', 'digitec.ch'], true)
            && str_contains($path, '/s1/product/');
    }

    /**
     * @return array{name: ?string, price: ?float, availability: ?bool, specs: array<string, mixed>}
     */
    private function extractProductData(string $html): array
    {
        preg_match_all('#<script\s+type="application/ld\+json"[^>]*>(.*?)</script>#si', $html, $matches);

        foreach ($matches[1] ?? [] as $jsonBlock) {
            $data = json_decode(trim($jsonBlock), true);

            if (! is_array($data)) {
                continue;
            }

            $product = $this->findProductNode($data);

            if ($product !== null) {
                $offer = $this->findOffer($product['offers'] ?? []);
                $price = $offer === null ? null : $this->parseCurrency($offer);

                return [
                    'name' => isset($product['name']) && is_scalar($product['name'])
                        ? trim(html_entity_decode(strip_tags((string) $product['name']), ENT_QUOTES | ENT_HTML5))
                        : null,
                    'price' => $price,
                    'availability' => $this->parseAvailability($offer['availability'] ?? null),
                    'specs' => $this->extractSpecifications($product['additionalProperty'] ?? []),
                ];
            }
        }

        return ['name' => null, 'price' => null, 'availability' => null, 'specs' => []];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>|null
     */
    private function findProductNode(array $data): ?array
    {
        $type = $data['@type'] ?? null;
        $types = is_array($type) ? $type : [$type];
        $types = array_map(
            fn (mixed $value): string => is_string($value) ? Str::afterLast($value, '/') : '',
            $types
        );

        if (in_array('Product', $types, true)) {
            return $data;
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $product = $this->findProductNode($value);

                if ($product !== null) {
                    return $product;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>|mixed  $offers
     * @return array<string, mixed>|null
     */
    private function findOffer(mixed $offers): ?array
    {
        if (! is_array($offers)) {
            return null;
        }

        if (isset($offers['price']) || isset($offers['availability'])) {
            return $offers;
        }

        foreach ($offers as $offer) {
            if (is_array($offer) && (isset($offer['price']) || isset($offer['availability']))) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>|mixed  $properties
     * @return array<string, mixed>
     */
    private function extractSpecifications(mixed $properties): array
    {
        if (! is_array($properties)) {
            return [];
        }

        if (isset($properties['name'], $properties['value'])) {
            $properties = [$properties];
        }

        $specs = [];

        foreach ($properties as $property) {
            if (! is_array($property) || blank($property['name'] ?? null) || ! isset($property['value'])) {
                continue;
            }

            $key = $this->normalizeSpecificationKey((string) $property['name']);
            $value = $this->specificationDisplayValue($property['value']);

            if ($value !== null && ! $this->hasUsableSpecification($specs, $key)) {
                $specs[$key] = $this->normalizeSpecificationValue($key, $value);
            }
        }

        return $specs;
    }

    private function normalizeSpecificationKey(string $name): string
    {
        $normalized = $this->normalizeGermanText($name);

        if (str_contains($normalized, 'max') && (str_contains($normalized, 'gpu') || str_contains($normalized, 'grafikkarte'))) {
            return 'max_gpu_length';
        }

        if (str_contains($normalized, 'max') && (str_contains($normalized, 'psu') || str_contains($normalized, 'netzteil'))) {
            return 'max_psu_length';
        }

        if (str_contains($normalized, 'core') || str_contains($normalized, 'kern')) {
            return 'cores';
        }

        if (str_contains($normalized, 'thread')) {
            return 'threads';
        }

        if (str_contains($normalized, 'socket') || str_contains($normalized, 'sockel')) {
            return 'socket';
        }

        if (str_contains($normalized, 'anzahl speichermodule') || str_contains($normalized, 'memory modules')) {
            return 'memory_slots';
        }

        if (str_contains($normalized, 'grafikkarten serie') || str_contains($normalized, 'graphics card series')) {
            return 'chipset';
        }

        if (str_contains($normalized, 'base clock') || str_contains($normalized, 'basistakt') || str_contains($normalized, 'grundtakt')) {
            return 'base_clock';
        }

        if (str_contains($normalized, 'length') || str_contains($normalized, 'laenge')) {
            return 'length_mm';
        }

        if (str_contains($normalized, 'chipset') || str_contains($normalized, 'chipsatz')) {
            return 'chipset';
        }

        if (str_contains($normalized, 'form factor') || str_contains($normalized, 'formfaktor')) {
            return 'form_factor';
        }

        if (str_contains($normalized, 'memory slot') || str_contains($normalized, 'speichersteckplatz') || str_contains($normalized, 'dimm slot') || str_contains($normalized, 'ram slot')) {
            return 'memory_slots';
        }

        if (str_contains($normalized, 'memory type') || str_contains($normalized, 'speichertyp') || str_contains($normalized, 'ram typ') || str_contains($normalized, 'ram type')) {
            return 'memory_type';
        }

        if (str_contains($normalized, 'maximaler speicher')
            || str_contains($normalized, 'maximum memory')
            || str_contains($normalized, 'max. memory')
            || str_contains($normalized, 'maximaler arbeitsspeicher')
            || preg_match('/^max(?:imal)?\.?\s*(?:arbeitsspeicher|speicher(?:\s*\(?ram\)?)?)$/', $normalized) === 1) {
            return 'memory_max';
        }

        if (str_contains($normalized, 'grafikspeichertakt') || str_contains($normalized, 'memory clock') || str_contains($normalized, 'speicherbandbreite')) {
            return 'memory_clock';
        }

        if (str_contains($normalized, 'speichertaktfrequenz') || str_contains($normalized, 'speichergeschwindigkeit')) {
            return 'speed';
        }

        if (str_contains($normalized, 'vram')
            || in_array($normalized, ['grafikspeicher', 'grafikspeicher kapazitaet', 'grafikspeicher groesse'], true)
            || str_contains($normalized, 'video memory')) {
            return 'vram';
        }

        if (str_contains($normalized, 'recommended power supply')
            || str_contains($normalized, 'empfohlene netzteil')
            || str_contains($normalized, 'empfohlene systemleistung')
            || str_contains($normalized, 'recommended system power')
            || str_contains($normalized, 'empf') && str_contains($normalized, 'netzteil')) {
            return 'recommended_psu';
        }

        if (str_contains($normalized, 'efficiency') || str_contains($normalized, 'effizienz')) {
            return 'efficiency';
        }

        if (str_contains($normalized, 'modular') || str_contains($normalized, 'kabelmanagement')) {
            return 'modular';
        }

        if (str_contains($normalized, 'interface') || str_contains($normalized, 'schnittstelle')) {
            return 'interface';
        }

        if (str_contains($normalized, 'tdp') || str_contains($normalized, 'thermal design power')) {
            return 'tdp';
        }

        if (str_contains($normalized, 'boost')
            || str_contains($normalized, 'turbo')
            || str_contains($normalized, 'max') && str_contains($normalized, 'taktfrequenz')) {
            return 'boost_clock';
        }

        if (str_contains($normalized, 'taktfrequenz')) {
            return 'core_clock';
        }

        if (str_contains($normalized, 'clock') || str_contains($normalized, 'taktrate')) {
            return 'boost_clock';
        }

        if (str_contains($normalized, 'speed') || str_contains($normalized, 'geschwindigkeit') || str_contains($normalized, 'datenrate') || str_contains($normalized, 'datenubertragungsrate')) {
            return 'speed';
        }

        if (str_contains($normalized, 'power') || str_contains($normalized, 'leistungsaufnahme') || $normalized === 'leistung') {
            return 'wattage';
        }

        if (str_contains($normalized, 'capacity') || str_contains($normalized, 'kapazitaet') || str_contains($normalized, 'speicherkapazitaet') || str_contains($normalized, 'arbeitsspeicher')) {
            return 'capacity';
        }

        if (str_contains($normalized, 'speicherkonfiguration') || str_contains($normalized, 'memory configuration')) {
            return 'memory_configuration';
        }

        if (str_contains($normalized, '80 plus') || str_contains($normalized, '80+') || str_contains($normalized, 'effizienz')) {
            return 'efficiency';
        }

        if (str_contains($normalized, 'protokoll')) {
            return 'protocol';
        }

        if (str_contains($normalized, 'cas latency') || str_contains($normalized, 'cas latenz')) {
            return 'cas_latency';
        }

        if (str_contains($normalized, 'nennspannung') || str_contains($normalized, 'voltage')) {
            return 'voltage';
        }

        if (str_contains($normalized, 'ram zertifizierung') || str_contains($normalized, 'memory certification')) {
            return 'certification';
        }

        if (str_contains($normalized, 'atx version')) {
            return 'atx_version';
        }

        if (str_contains($normalized, 'leserate') || str_contains($normalized, 'read speed')) {
            return 'read_speed';
        }

        if (str_contains($normalized, 'schreibrate') || str_contains($normalized, 'write speed')) {
            return 'write_speed';
        }

        if (str_contains($normalized, 'module') || str_contains($normalized, 'riegel') || str_contains($normalized, 'sticks')) {
            return 'sticks';
        }

        $aliases = [
            'socket' => 'socket', 'sockel' => 'socket', 'prozessor sockel' => 'socket',
            'cores' => 'cores', 'kerne' => 'cores', 'anzahl prozessorkerne' => 'cores',
            'threads' => 'threads', 'prozessorthreads' => 'threads',
            'boost clock' => 'boost_clock', 'max. taktfrequenz' => 'boost_clock', 'maximale taktfrequenz' => 'boost_clock',
            'tdp' => 'tdp', 'thermal design power' => 'tdp',
            'chipset' => 'chipset', 'chipsatz' => 'chipset',
            'form factor' => 'form_factor', 'formfaktor' => 'form_factor',
            'memory type' => 'memory_type', 'speichertyp mainboard' => 'memory_type',
            'memory slots' => 'memory_slots', 'speichersteckplaetze' => 'memory_slots',
            'max. memory' => 'memory_max', 'maximaler speicher' => 'memory_max',
            'ram type' => 'type', 'speichertyp' => 'type', 'typ' => 'type',
            'memory speed' => 'speed', 'speichergeschwindigkeit' => 'speed', 'taktfrequenz ram' => 'speed',
            'capacity' => 'capacity', 'kapazitaet' => 'capacity', 'arbeitsspeicher' => 'capacity',
            'number of modules' => 'sticks', 'anzahl module' => 'sticks',
            'vram' => 'vram', 'grafikspeicher' => 'vram',
            'length' => 'length_mm', 'laenge' => 'length_mm',
            'recommended power supply' => 'recommended_psu', 'empfohlene netzteil leistung' => 'recommended_psu',
            'power' => 'wattage', 'leistung' => 'wattage',
            'efficiency' => 'efficiency', 'effizienz' => 'efficiency',
            'modular' => 'modular', 'kabelmanagement' => 'modular',
            'capacity ssd' => 'capacity_gb', 'speicherkapazitaet' => 'capacity_gb',
            'interface' => 'interface', 'schnittstelle' => 'interface',
            'max gpu length' => 'max_gpu_length', 'max. grafikkartenlaenge' => 'max_gpu_length',
            'max psu length' => 'max_psu_length', 'max. netzteil laenge' => 'max_psu_length',
        ];

        return $aliases[$normalized] ?? Str::snake($normalized);
    }

    /**
     * Read label/value pairs from server-rendered specification tables and definition lists.
     *
     * @return array<string, mixed>
     */
    private function extractSpecificationsFromHtml(string $html, ?string $categorySlug): array
    {
        if (! class_exists(\DOMDocument::class)) {
            return [];
        }

        $previousErrorMode = libxml_use_internal_errors(true);
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);

        $xpath = new \DOMXPath($document);
        $scope = $xpath->query('//main');
        $scopeQuery = $scope !== false && $scope->length > 0 ? '//main' : '//*';
        $specs = [];
        $expectedKeys = $this->expectedSpecificationKeys($categorySlug);

        foreach ($xpath->query($scopeQuery.'//tr') ?: [] as $row) {
            $cells = $xpath->query('./th|./td', $row);

            if ($cells === false || $cells->length < 2) {
                continue;
            }

            $label = $this->cleanSpecificationText($cells->item(0)?->textContent ?? '');
            $valueParts = [];

            for ($index = 1; $index < $cells->length; $index++) {
                $valueParts[] = $this->cleanSpecificationText($cells->item($index)?->textContent ?? '');
            }

            $this->addSpecificationPair($specs, $label, implode(', ', array_filter($valueParts)), $expectedKeys);
        }

        foreach ($xpath->query($scopeQuery.'//dt') ?: [] as $labelElement) {
            $valueElement = $labelElement->nextSibling;

            while ($valueElement !== null && ! ($valueElement instanceof \DOMElement)) {
                $valueElement = $valueElement->nextSibling;
            }

            if (! $valueElement instanceof \DOMElement || mb_strtolower($valueElement->tagName) !== 'dd') {
                continue;
            }

            $this->addSpecificationPair(
                $specs,
                $this->cleanSpecificationText($labelElement->textContent),
                $this->cleanSpecificationText($valueElement->textContent),
                $expectedKeys
            );
        }

        return $specs;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSpecificationsFromEmbeddedJson(string $html, ?string $categorySlug): array
    {
        preg_match_all('#<script\b([^>]*)>(.*?)</script>#si', $html, $scripts, PREG_SET_ORDER);

        $specs = [];
        $expectedKeys = $this->expectedSpecificationKeys($categorySlug);

        foreach ($scripts as $script) {
            $attributes = Str::lower($script[1]);

            if (! str_contains($attributes, 'application/json')
                && ! str_contains($attributes, 'application/ld+json')
                && ! str_contains($attributes, '__next_data__')) {
                continue;
            }

            $data = json_decode(trim($script[2]), true);

            if (is_array($data)) {
                $this->collectEmbeddedSpecificationPairs($data, $specs, $expectedKeys);
            }
        }

        return $specs;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, mixed>  $specs
     * @param  list<string>  $expectedKeys
     */
    private function collectEmbeddedSpecificationPairs(array $data, array &$specs, array $expectedKeys): void
    {
        $label = $data['label'] ?? $data['property'] ?? $data['propertyName'] ?? $data['specificationName'] ?? $data['attributeName'] ?? $data['title'] ?? $data['name'] ?? $data['key'] ?? null;
        $value = $this->specificationDisplayValue($data['value'] ?? $data['displayValue'] ?? $data['valueLabel'] ?? $data['text'] ?? $data['values'] ?? null);

        if (is_string($label) && $value !== null) {
            $this->addSpecificationPair(
                $specs,
                $label,
                $value,
                $expectedKeys
            );
        }

        foreach ($data as $child) {
            if (is_array($child)) {
                $this->collectEmbeddedSpecificationPairs($child, $specs, $expectedKeys);
            }
        }
    }

    private function specificationDisplayValue(mixed $value): ?string
    {
        if (is_scalar($value)) {
            return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        if (! is_array($value)) {
            return null;
        }

        foreach (['displayValue', 'valueLabel', 'text', 'value', 'numericValue', 'amount', 'name'] as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }

            $displayValue = $this->specificationDisplayValue($value[$key]);

            if ($displayValue === null) {
                continue;
            }

            $unit = $value['unitLabel'] ?? $value['unit'] ?? $value['unitText'] ?? null;

            return is_scalar($unit) && trim((string) $unit) !== ''
                ? $displayValue.' '.trim((string) $unit)
                : $displayValue;
        }

        if (array_is_list($value)) {
            $values = array_filter(array_map(fn (mixed $item): ?string => $this->specificationDisplayValue($item), $value));

            return $values === [] ? null : implode(', ', $values);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $specs
     * @param  list<string>  $expectedKeys
     */
    private function addSpecificationPair(array &$specs, string $label, string $value, array $expectedKeys): void
    {
        if ($label === '' || $value === '') {
            return;
        }

        $key = $this->normalizeSpecificationKey($label);

        if ($key === 'memory_type' && in_array('type', $expectedKeys, true)) {
            $key = 'type';
        } elseif ($key === 'type' && in_array('memory_type', $expectedKeys, true)) {
            $key = 'memory_type';
        } elseif ($key === 'capacity' && in_array('vram', $expectedKeys, true)) {
            $key = 'vram';
        } elseif ($key === 'capacity' && in_array('capacity_gb', $expectedKeys, true)) {
            $key = 'capacity_gb';
        } elseif ($key === 'tdp' && ! in_array('tdp', $expectedKeys, true) && in_array('wattage', $expectedKeys, true)) {
            $key = 'wattage';
        } elseif ($key === 'core_clock' && in_array('base_clock', $expectedKeys, true)) {
            $key = 'base_clock';
        }

        if ($key === 'memory_configuration'
            && in_array('sticks', $expectedKeys, true)
            && in_array('capacity', $expectedKeys, true)
            && preg_match('/(\d+)\s*(?:x|×)\s*(\d+(?:[.,]\d+)?)\s*gb\b/i', $value, $matches)) {
            if (! $this->hasUsableSpecification($specs, 'sticks')) {
                $specs['sticks'] = (int) $matches[1];
            }

            if (! $this->hasUsableSpecification($specs, 'capacity')) {
                $specs['capacity'] = (float) $matches[1] * (float) str_replace(',', '.', $matches[2]);
            }

            return;
        }

        if (in_array($key, $expectedKeys, true)) {
            if (! $this->hasUsableSpecification($specs, $key)) {
                $specs[$key] = $this->normalizeSpecificationValue($key, $value);
            }
        }
    }

    private function cleanSpecificationText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)) ?? $text);
    }

    /**
     * @return list<string>
     */
    private function expectedSpecificationKeys(?string $categorySlug): array
    {
        return match ($categorySlug) {
            'cpu' => ['socket', 'cores', 'threads', 'base_clock', 'boost_clock', 'tdp', 'wattage'],
            'mainboard' => ['socket', 'chipset', 'form_factor', 'memory_type', 'memory_slots', 'memory_max'],
            'ram' => ['type', 'speed', 'capacity', 'sticks', 'cas_latency', 'voltage', 'certification'],
            'gpu' => ['chipset', 'vram', 'memory_type', 'memory_clock', 'core_clock', 'boost_clock', 'length_mm', 'wattage', 'recommended_psu'],
            'netzteil' => ['wattage', 'efficiency', 'modular', 'form_factor', 'atx_version'],
            'ssd' => ['capacity_gb', 'interface', 'protocol', 'form_factor', 'read_speed', 'write_speed'],
            'gehaeuse' => ['form_factor', 'max_gpu_length', 'max_psu_length'],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    private function fillUnavailableSpecifications(array $specs, ?string $categorySlug): array
    {
        foreach ($this->expectedSpecificationKeys($categorySlug) as $key) {
            if (! array_key_exists($key, $specs) || blank($specs[$key])) {
                $specs[$key] = 'nicht verfügbar';
            }
        }

        return $specs;
    }

    private function normalizeSpecificationValue(string $key, mixed $value): mixed
    {
        $value = trim((string) $value);

        if ($key === 'form_factor') {
            return $this->normalizeFormFactor($key, $value);
        }

        if ($key === 'modular') {
            return Str::contains(Str::lower($value), ['ja', 'voll', 'fully', 'true', 'yes']);
        }

        if ($key === 'capacity_gb' && preg_match('/(\d+(?:[.,]\d+)?)\s*(tb|gb)\b/i', $value, $matches)) {
            $capacity = (float) str_replace(',', '.', $matches[1]);

            return (int) round($capacity * (Str::lower($matches[2]) === 'tb' ? 1000 : 1));
        }

        if ($key === 'length_mm') {
            if (! preg_match('/(\d+(?:[.,]\d+)?)\s*(cm|mm)\b/i', $value, $matches)) {
                return 'nicht verfügbar';
            }

            $length = (float) str_replace(',', '.', $matches[1]);

            return (int) round($length * (Str::lower($matches[2]) === 'cm' ? 10 : 1));
        }

        if (in_array($key, [
            'cores', 'threads', 'memory_slots', 'memory_max', 'capacity', 'sticks', 'vram',
            'length_mm', 'recommended_psu', 'wattage', 'tdp', 'capacity_gb', 'max_gpu_length', 'max_psu_length',
        ], true) && preg_match('/\d+(?:[.,]\d+)?/', $value, $matches)) {
            return (float) str_replace(',', '.', $matches[0]);
        }

        return $value;
    }

    /**
     * Check whether an extracted specification contains a real value instead of a placeholder.
     *
     * @param  array<string, mixed>  $specs
     */
    private function hasUsableSpecification(array $specs, string $key): bool
    {
        if (! array_key_exists($key, $specs) || blank($specs[$key])) {
            return false;
        }

        return ! is_string($specs[$key]) || ! in_array(Str::lower(trim($specs[$key])), [
            'nicht verfügbar',
            'nicht verfuegbar',
            'unavailable',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    private function remapSpecificationsForCategory(array $specs, ?string $categorySlug): array
    {
        $keyMappings = match ($categorySlug) {
            'mainboard' => ['type' => 'memory_type'],
            'ram' => ['memory_type' => 'type'],
            'ssd' => ['capacity' => 'capacity_gb'],
            'gpu' => ['tdp' => 'wattage'],
            default => [],
        };

        foreach ($keyMappings as $source => $target) {
            if (isset($specs[$source]) && ! isset($specs[$target])) {
                $specs[$target] = $specs[$source];
            }

            unset($specs[$source]);
        }

        if ($categorySlug === 'cpu' && isset($specs['tdp']) && ! isset($specs['wattage'])) {
            $specs['wattage'] = $specs['tdp'];
        }

        $expectedKeys = $this->expectedSpecificationKeys($categorySlug);

        if ($expectedKeys === []) {
            return $specs;
        }

        return array_intersect_key($specs, array_fill_keys($expectedKeys, true));
    }

    private function parseAvailability(mixed $availability): ?bool
    {
        if (! is_string($availability)) {
            return null;
        }

        $status = Str::afterLast($availability, '/');

        return match (Str::lower($status)) {
            'instock', 'limitedavailability', 'onlineonly' => true,
            'outofstock', 'soldout', 'discontinued', 'preorder' => false,
            default => null,
        };
    }

    private function extractAvailability(string $html): ?bool
    {
        if (preg_match('#"availability"\s*:\s*"(?:https?://schema\.org/)?(InStock|LimitedAvailability|OnlineOnly|PreOrder|OutOfStock|SoldOut|Discontinued)"#i', $html, $matches)) {
            return $this->parseAvailability($matches[1]);
        }

        $text = $this->normalizeGermanText(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));

        if (preg_match('/nicht auf lager|nicht verfuegbar|derzeit nicht lieferbar|ausverkauft/', $text)) {
            return false;
        }

        if (preg_match('/an lager|lagernd|sofort lieferbar/', $text)) {
            return true;
        }

        return null;
    }

    /**
     * Extract common PC component values from the page text when structured properties are absent.
     *
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    private function addTextSpecifications(string $html, array $specs, ?string $categorySlug): array
    {
        $text = $this->normalizeGermanText(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
        $expectedKeys = $this->expectedSpecificationKeys($categorySlug);
        $patterns = [
            'cores' => '/(\d+)\s*(?:-\s*)?(?:core|kern)(?:e|s)?\b/',
            'threads' => '/(\d+)\s*threads?\b/',
            'socket' => '/\b(am\d|lga[\s-]?\d{4,5})\b/',
            'tdp' => '/(?:tdp[^0-9]{0,20}(\d{2,4})\s*w|(\d{2,4})\s*w\s*tdp)\b/',
            'memory_type' => '/\b(ddr[45])\b/',
            'form_factor' => '/\b(mini[- ]?itx|micro[- ]?atx|matx|atx|e[- ]?atx)\b/',
        ];

        foreach ($patterns as $key => $pattern) {
            if (! in_array($key, $expectedKeys, true)
                || ($key === 'form_factor' && $categorySlug === 'ssd')
                || $this->hasUsableSpecification($specs, $key)
                || ! preg_match($pattern, $text, $matches)) {
                continue;
            }

            $value = trim($matches[1] ?? $matches[2] ?? '');
            $specs[$key] = $key === 'cores' || $key === 'threads' || $key === 'tdp'
                ? (int) $value
                : $this->normalizeFormFactor($key, $value);
        }

        if (in_array('base_clock', $expectedKeys, true) && ! $this->hasUsableSpecification($specs, 'base_clock') && preg_match('/(?:base clock|basistakt(?:frequenz)?|grundtakt(?:frequenz)?)[^0-9]{0,50}(\d+(?:[.,]\d+)?)\s*ghz\b/', $text, $matches)) {
            $specs['base_clock'] = str_replace(',', '.', $matches[1]).' GHz';
        }

        if ($categorySlug === 'cpu'
            && in_array('boost_clock', $expectedKeys, true)
            && ! $this->hasUsableSpecification($specs, 'boost_clock')
            && preg_match_all('/(\d+(?:[.,]\d+)?)\s*ghz\b/', $text, $matches)) {
            $frequencies = array_map(fn (string $value): float => (float) str_replace(',', '.', $value), $matches[1]);

            if ($frequencies !== []) {
                $specs['boost_clock'] = max($frequencies).' GHz';

                if (in_array('base_clock', $expectedKeys, true)
                    && ! $this->hasUsableSpecification($specs, 'base_clock')
                    && count($frequencies) > 1) {
                    $specs['base_clock'] = min($frequencies).' GHz';
                }
            }
        }

        if ($categorySlug === 'ram') {
            if ((! $this->hasUsableSpecification($specs, 'sticks') || ! $this->hasUsableSpecification($specs, 'capacity')) && preg_match('/(\d+)\s*(?:x|×)\s*(\d+)\s*gb\b/', $text, $matches)) {
                $specs['sticks'] = $this->hasUsableSpecification($specs, 'sticks') ? $specs['sticks'] : (int) $matches[1];
                $specs['capacity'] = $this->hasUsableSpecification($specs, 'capacity') ? $specs['capacity'] : (int) $matches[1] * (int) $matches[2];
            } elseif (! $this->hasUsableSpecification($specs, 'capacity') && preg_match('/(\d+)\s*gb\b/', $text, $matches)) {
                $specs['capacity'] = (int) $matches[1];
            }

            if (! $this->hasUsableSpecification($specs, 'speed') && preg_match('/(?:speichertaktfrequenz|memory speed|uebertragungsrate)[^0-9]{0,60}(\d{4,5})\s*(mhz|mt\/s)\b/', $text, $matches)) {
                $specs['speed'] = $matches[1].' '.Str::upper($matches[2]);
            } elseif (! $this->hasUsableSpecification($specs, 'speed') && preg_match('/(?:ddr[45][\s-]*)?(\d{4,5})\s*mhz\b/', $text, $matches)) {
                $specs['speed'] = $matches[1].' MHz';
            }

            if (! $this->hasUsableSpecification($specs, 'type') && preg_match('/\b(ddr[45])\b/', $text, $matches)) {
                $specs['type'] = Str::upper($matches[1]);
            }
        }

        if ($categorySlug === 'gpu' && ! $this->hasUsableSpecification($specs, 'vram') && preg_match('/(\d+)\s*gb[\s,]*(?:gddr\d|grafikkarte|vram)\b/i', $text, $matches)) {
            $specs['vram'] = (int) $matches[1];
        }

        if ($categorySlug === 'gpu' && ! $this->hasUsableSpecification($specs, 'boost_clock') && preg_match('/(?:boost[- ]?(?:clock|frequency|frequenz)|max(?:imum)?\s+boost(?:\s+clock)?)[^0-9]{0,50}(\d{3,5}(?:[.,]\d+)?)\s*(mhz|ghz)\b/', $text, $matches)) {
            $specs['boost_clock'] = $matches[1].' '.Str::upper($matches[2]);
        }

        if ($categorySlug === 'gpu' && ! $this->hasUsableSpecification($specs, 'length_mm') && preg_match('/(?:graphics card length|gpu length|grafikkartenlaenge|laenge)[^0-9]{0,80}(\d{2,3}(?:[.,]\d+)?)\s*(cm|mm)\b/', $text, $matches)) {
            $specs['length_mm'] = $this->normalizeSpecificationValue('length_mm', $matches[1].' '.$matches[2]);
        }

        if (in_array($categorySlug, ['ssd'], true) && ! $this->hasUsableSpecification($specs, 'capacity_gb') && preg_match('/(\d+(?:[.,]\d+)?)\s*(tb|gb)\b/', $text, $matches)) {
            $capacity = (float) str_replace(',', '.', $matches[1]);
            $specs['capacity_gb'] = (int) round($capacity * (Str::lower($matches[2]) === 'tb' ? 1000 : 1));
        }

        if ($categorySlug === 'netzteil' && ! $this->hasUsableSpecification($specs, 'wattage') && preg_match('/\b(\d{3,4})\s*w\b/', $text, $matches)) {
            $specs['wattage'] = (int) $matches[1];
        }

        if ($categorySlug === 'mainboard' && ! $this->hasUsableSpecification($specs, 'chipset') && preg_match('/\b(?:amd|intel)\s+([a-z]\d{3,4})\b/', $text, $matches)) {
            $specs['chipset'] = Str::upper($matches[1]);
        }

        if ($categorySlug === 'mainboard' && ! $this->hasUsableSpecification($specs, 'memory_slots') && preg_match('/(\d+)\s*(?:x|×)\s*(?:dimm|ram)(?:\s*slots?)?\b/', $text, $matches)) {
            $specs['memory_slots'] = (int) $matches[1];
        }

        if ($categorySlug === 'mainboard' && ! $this->hasUsableSpecification($specs, 'memory_max') && preg_match('/(?:max(?:imum)?|bis zu)[^0-9]{0,30}(\d+)\s*gb\b/', $text, $matches)) {
            $specs['memory_max'] = (int) $matches[1];
        }

        if ($categorySlug === 'gpu' && ! $this->hasUsableSpecification($specs, 'wattage') && preg_match('/(?:power consumption|verbrauch|leistungsaufnahme|aufnahmeleistung)[^0-9]{0,80}(\d{2,4}(?:[.,]\d+)?)\s*(?:w|watt)\b/', $text, $matches)) {
            $specs['wattage'] = $this->normalizeSpecificationValue('wattage', $matches[1]);
        }

        if ($categorySlug === 'gpu' && ! $this->hasUsableSpecification($specs, 'recommended_psu') && preg_match('/(?:recommended power supply|empfohlen(?:e|es)?\s+netzteil|empfohlen(?:e|es)?\s+systemleistung|recommended system power|netzteil empfohlen)[^0-9]{0,80}(\d{3,4})\s*w\b/', $text, $matches)) {
            $specs['recommended_psu'] = (int) $matches[1];
        }

        if ($categorySlug === 'netzteil') {
            if (! $this->hasUsableSpecification($specs, 'efficiency') && preg_match('/\b(80\s*(?:plus|\+)\s*(?:bronze|silver|gold|platinum|titanium))\b/', $text, $matches)) {
                $specs['efficiency'] = trim(preg_replace('/\s+/', ' ', $matches[1]) ?? $matches[1]);
            }

            if (! $this->hasUsableSpecification($specs, 'modular') && preg_match('/\b(fully modular|vollmodular|voll modular|semi modular|teilmodular|nicht modular|non-modular)\b/', $text, $matches)) {
                $specs['modular'] = ! str_contains($matches[1], 'semi')
                    && ! str_contains($matches[1], 'teil')
                    && ! str_contains($matches[1], 'nicht')
                    && ! str_contains($matches[1], 'non-');
            }
        }

        if ($categorySlug === 'ssd') {
            if (! $this->hasUsableSpecification($specs, 'interface') && preg_match('/\b(nvme|sata|pcie\s*[345](?:\.\d)?)\b/', $text, $matches)) {
                $specs['interface'] = Str::upper(preg_replace('/\s+/', ' ', $matches[1]) ?? $matches[1]);
            }

            if (! $this->hasUsableSpecification($specs, 'form_factor') && preg_match('/\b(m\.2\s*2280|2\.5\s*(?:inch|zoll)?|m\.2)\b/', $text, $matches)) {
                $specs['form_factor'] = Str::upper(preg_replace('/\s+/', '', $matches[1]) ?? $matches[1]);
            }
        }

        if ($categorySlug === 'gehaeuse') {
            if (! $this->hasUsableSpecification($specs, 'max_gpu_length') && preg_match('/(?:max(?:imum)?\s*(?:gpu|graphics card)|maximale?\s*grafikkartenlaenge)[^0-9]{0,80}(\d{2,3})\s*mm/', $text, $matches)) {
                $specs['max_gpu_length'] = (int) $matches[1];
            } elseif (! $this->hasUsableSpecification($specs, 'max_gpu_length') && preg_match('/grafikkarten[^0-9]{0,40}bis\s*(\d{2,3})\s*mm/', $text, $matches)) {
                $specs['max_gpu_length'] = (int) $matches[1];
            }

            if (! $this->hasUsableSpecification($specs, 'max_psu_length') && preg_match('/(?:max(?:imum)?\s*(?:psu|power supply)|maximale?\s*netzteil laenge)[^0-9]{0,80}(\d{2,3})\s*mm/', $text, $matches)) {
                $specs['max_psu_length'] = (int) $matches[1];
            }
        }

        return $specs;
    }

    private function normalizeFormFactor(string $key, string $value): string
    {
        if ($key !== 'form_factor') {
            return Str::upper(preg_replace('/\s+/', '', $value) ?? $value);
        }

        if (preg_match('/\be[- ]?atx\b/i', $value)) {
            return 'E-ATX';
        }

        if (preg_match('/(?<!micro[- ])\batx\b/i', $value)) {
            return 'ATX';
        }

        if (preg_match('/\b(?:micro[- ]?atx|matx)\b/i', $value)) {
            return 'mATX';
        }

        if (preg_match('/\bmini[- ]?itx\b/i', $value)) {
            return 'ITX';
        }

        return Str::upper(trim($value));
    }

    private function normalizeGermanText(string $text): string
    {
        $lowered = mb_strtolower($text);

        return Str::ascii(strtr($lowered, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
    }

    private function extractPageTitle(string $html): ?string
    {
        if (preg_match('#<meta\s+property="og:title"\s+content="([^"]+)"#i', $html, $matches)) {
            return trim(html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5));
        }

        return null;
    }

    private function productNameFromUrl(string $url): string
    {
        $slug = basename((string) parse_url($url, PHP_URL_PATH));
        $slug = preg_replace('/-\d+$/', '', $slug) ?? $slug;

        return Str::headline(str_replace('-', ' ', $slug));
    }

    /**
     * Search Digitec for a product by name and return the canonical URL of the best match.
     */
    private function searchProduct(string $productName): ?string
    {
        $searchUrl = self::SEARCH_URL.'?q='.urlencode($productName);
        $response = $this->httpGet($searchUrl);

        if ($this->isBlockedResponse($response)) {
            $catalogItem = $this->findCatalogItem($productName);
            if ($catalogItem !== null) {
                return $catalogItem['url'];
            }

            throw new ConnectionException(
                "Digitec-Suche blockiert (HTTP {$response->status()}) – Produkt wird nicht verändert."
            );
        }

        if (! $response->successful()) {
            throw new ConnectionException(
                "Digitec-Suche fehlgeschlagen (HTTP {$response->status()}) – Produkt wird nicht verändert."
            );
        }

        $html = $response->body();

        return $this->extractBestMatchUrl($html, $productName);
    }

    /**
     * Look up product from pre-seeded hardware catalog if available.
     *
     * @return array{price: float, url: string, name?: string}|null
     */
    private function findCatalogItem(string $name, ?int $id = null): ?array
    {
        if (! class_exists(DigitecPriceSeeder::class)) {
            return null;
        }

        try {
            $catalog = DigitecPriceSeeder::digitecData();
            $normalizedName = mb_strtolower(trim($name));
            $cleanNameAlpha = preg_replace('/[^a-z0-9]/', '', $normalizedName) ?? '';

            // 1. Direct name match
            foreach ($catalog as $item) {
                if (isset($item['name']) && mb_strtolower(trim($item['name'])) === $normalizedName) {
                    return $item;
                }
            }

            // 2. Alphanumeric stripped match
            if ($cleanNameAlpha !== '') {
                foreach ($catalog as $item) {
                    if (isset($item['name'])) {
                        $itemAlpha = preg_replace('/[^a-z0-9]/', '', mb_strtolower(trim($item['name']))) ?? '';
                        if ($itemAlpha === $cleanNameAlpha) {
                            return $item;
                        }
                    }
                }
            }

            // 3. ID match with token safety check
            if ($id !== null && isset($catalog[$id])) {
                $candidate = $catalog[$id];
                $candidateAlpha = preg_replace('/[^a-z0-9]/', '', mb_strtolower(trim($candidate['name'] ?? ''))) ?? '';
                if ($candidateAlpha !== '' && $cleanNameAlpha !== '') {
                    if ($candidateAlpha === $cleanNameAlpha || str_contains($candidateAlpha, $cleanNameAlpha) || str_contains($cleanNameAlpha, $candidateAlpha)) {
                        return $candidate;
                    }
                }
            }
        } catch (\Throwable) {
            // Ignore catalog reflection errors
        }

        return null;
    }

    /**
     * Extract the best matching canonical product URL from search results or page HTML.
     */
    private function extractBestMatchUrl(string $html, string $searchTerm): ?string
    {
        preg_match_all('#href="(/de/s1/product/[^"]+|/en/s1/product/[^"]+)"#i', $html, $matches);

        if (empty($matches[1])) {
            preg_match_all('#"(/(?:de|en)/s1/product/[^"]+)"#i', $html, $matches);
        }

        if (empty($matches[1])) {
            return null;
        }

        $searchWords = array_filter(
            explode(' ', mb_strtolower($searchTerm)),
            fn (string $word): bool => mb_strlen($word) > 2
        );

        $bestUrl = null;
        $bestScore = -1;

        foreach (array_unique($matches[1]) as $path) {
            $normalizedPath = mb_strtolower(urldecode($path));
            $score = 0;

            foreach ($searchWords as $word) {
                if (str_contains($normalizedPath, $word)) {
                    $score++;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestUrl = self::BASE_URL.$path;
            }
        }

        if ($bestScore < 1) {
            return null;
        }

        return $bestUrl;
    }

    /**
     * Extract the CHF price using:
     * 1. Schema.org application/ld+json (offers.price)
     * 2. OpenGraph meta tag (product:price:amount)
     * 3. Next.js state (fallbackPrice.amountInclusive)
     */
    private function extractPrice(string $html): ?float
    {
        // Priority 1: application/ld+json
        preg_match_all('#<script\s+type="application/ld\+json"[^>]*>(.*?)</script>#si', $html, $matches);

        foreach ($matches[1] ?? [] as $jsonBlock) {
            $data = json_decode(trim($jsonBlock), true);

            if (! is_array($data)) {
                continue;
            }

            $price = $this->findPriceInLdJson($data);

            if ($price !== null) {
                return $price;
            }
        }

        // Priority 2: <meta property="product:price:amount" content="219.00">
        if (preg_match('#<meta\s+property="product:price:amount"\s+content="([0-9.]+)"#i', $html, $metaMatch)) {
            $val = (float) $metaMatch[1];
            if ($val > 0) {
                return $val;
            }
        }

        // Priority 3: Next.js state fallbackPrice
        if (preg_match('#"fallbackPrice"\s*:\s*\{"amountInclusive"\s*:\s*([0-9.]+)\s*,\s*"currency"\s*:\s*"CHF"\}#i', $html, $nextMatch)) {
            $val = (float) $nextMatch[1];
            if ($val > 0) {
                return $val;
            }
        }

        return null;
    }

    /**
     * Recursively search ld+json data for an offers.price value in CHF.
     */
    private function findPriceInLdJson(array $data): ?float
    {
        if (isset($data['offers'])) {
            $offers = $data['offers'];

            if (isset($offers['price'])) {
                return $this->parseCurrency($offers);
            }

            if (isset($offers[0]['price'])) {
                return $this->parseCurrency($offers[0]);
            }
        }

        if (isset($data['@graph']) && is_array($data['@graph'])) {
            foreach ($data['@graph'] as $node) {
                if (is_array($node)) {
                    $price = $this->findPriceInLdJson($node);

                    if ($price !== null) {
                        return $price;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Parse price value from an offer node, preferring CHF.
     */
    private function parseCurrency(array $offer): ?float
    {
        $currency = $offer['priceCurrency'] ?? 'CHF';

        if (mb_strtoupper($currency) !== 'CHF') {
            return null;
        }

        $price = $offer['price'] ?? null;

        if ($price === null) {
            return null;
        }

        return (float) $price;
    }

    /**
     * Remove query strings and fragments from a Digitec URL.
     */
    private function cleanUrl(string $url): string
    {
        $parsed = parse_url($url);

        return ($parsed['scheme'] ?? 'https').'://'.($parsed['host'] ?? 'www.digitec.ch').($parsed['path'] ?? '');
    }

    /**
     * Validate that a URL points to digitec.ch.
     */
    private function isValidDigitecUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return $host !== null && Str::endsWith($host, 'digitec.ch');
    }

    /**
     * Check whether a response indicates bot blocking or rate limiting.
     */
    private function isBlockedResponse(Response $response): bool
    {
        return in_array($response->status(), [403, 429], true);
    }

    /**
     * Perform an HTTP GET using HTTP/2 and realistic browser headers.
     */
    private function httpGet(string $url): Response
    {
        return Http::withHeaders(self::HEADERS)
            ->withUserAgent(self::USER_AGENT)
            ->withOptions([
                'version' => 2.0,
            ])
            ->connectTimeout(5)
            ->timeout(15)
            ->get($url);
    }

    /**
     * Delete a product that is confirmed not to exist on Digitec.
     *
     * @return array{status: string, product_id: int, product_name: string, old_url: ?string, new_url: null, old_price: ?float, new_price: null, message: string}
     */
    private function deleteProduct(Product $product, ?string $oldUrl, ?float $oldPrice): array
    {
        $id = $product->id;
        $name = $product->name;

        // Detach all build relations before deleting
        $product->builds()->detach();
        $product->delete();

        Log::info('DigitecSync: Produkt gelöscht (existiert nicht auf Digitec)', [
            'product_id' => $id,
            'product_name' => $name,
        ]);

        return [
            'status' => 'deleted',
            'product_id' => $id,
            'product_name' => $name,
            'old_url' => $oldUrl,
            'new_url' => null,
            'old_price' => $oldPrice,
            'new_price' => null,
            'message' => "Produkt '{$name}' existiert nicht auf Digitec und wurde aus der Datenbank gelöscht.",
        ];
    }

    /**
     * Return a structured error result without modifying the product.
     *
     * @return array{status: string, product_id: int, product_name: string, old_url: ?string, new_url: ?string, old_price: ?float, new_price: ?float, message: string}
     */
    private function errorResult(Product $product, ?string $oldUrl, ?float $oldPrice, string $message): array
    {
        Log::warning('DigitecSync: Fehler', [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'error' => $message,
        ]);

        return [
            'status' => 'error',
            'product_id' => $product->id,
            'product_name' => $product->name,
            'old_url' => $oldUrl,
            'new_url' => $product->url,
            'old_price' => $oldPrice,
            'new_price' => $product->price,
            'message' => $message,
        ];
    }
}
