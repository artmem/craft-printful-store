<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\exceptions\ApiException;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\elements\Entry;
use craft\fields\data\JsonData;
use craft\models\EntryType;
use craft\models\Section;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Syncs Printful sync products into Craft entries and reads variant data back.
 *
 * Printful owns the title, product ID, thumbnail, and variants. Everything else
 * on the entry (description, images, SEO) belongs to editors and is never
 * overwritten by a sync.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Products extends Component
{
    // Const Properties
    // =========================================================================

    /**
     * Printful availability statuses that mean a variant can't be ordered.
     */
    private const UNAVAILABLE_STATUSES = ['discontinued', 'out_of_stock', 'temporary_out_of_stock'];

    // Public Methods
    // =========================================================================

    /**
     * Returns the configured product section.
     *
     * @return Section
     * @throws InvalidConfigException if no section is configured
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getSection(): Section
    {
        $uid = PrintfulStore::getInstance()->getSettings()->productSectionUid;
        $section = $uid ? Craft::$app->getEntries()->getSectionByUid($uid) : null;

        if (!$section) {
            throw new InvalidConfigException('Choose a product section in the Printful Store settings.');
        }

        return $section;
    }

    /**
     * Returns the entry type used for new product entries.
     *
     * @return EntryType
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getEntryType(): EntryType
    {
        $section = $this->getSection();
        $uid = PrintfulStore::getInstance()->getSettings()->productEntryTypeUid;

        foreach ($section->getEntryTypes() as $entryType) {
            if ($entryType->uid === $uid) {
                return $entryType;
            }
        }

        return $section->getEntryTypes()[0]
            ?? throw new InvalidConfigException("The {$section->name} section has no entry types.");
    }

    /**
     * Returns a product entry's variants as an array.
     *
     * @param Entry $entry
     * @return array<int, array<string, mixed>>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getVariants(Entry $entry): array
    {
        $handle = PrintfulStore::getInstance()->getSettings()->variantsFieldHandle;
        $value = $entry->getFieldValue($handle);

        if ($value instanceof JsonData) {
            $value = $value->getValue();
        }

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * Finds a variant on a product entry by its Printful sync variant ID.
     *
     * @param Entry $entry
     * @param int $variantId
     * @return array<string, mixed>|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getVariant(Entry $entry, int $variantId): ?array
    {
        foreach ($this->getVariants($entry) as $variant) {
            if ((int)($variant['id'] ?? 0) === $variantId) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Syncs every product in the Printful store, then disables entries whose
     * product no longer exists in Printful.
     *
     * @param callable|null $onProduct Called with (int $id, string $name, ?\Throwable $error) after each product
     * @return array{synced: int, failed: int, disabled: int}
     * @throws ApiException if the product list can't be fetched
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function syncAll(?callable $onProduct = null): array
    {
        $printful = PrintfulStore::getInstance()->getPrintful();
        $products = $printful->getAllProducts();
        $result = ['synced' => 0, 'failed' => 0, 'disabled' => 0];
        $seenIds = [];

        foreach ($products as $summary) {
            $id = (int)($summary['id'] ?? 0);

            if ($id === 0) {
                continue;
            }

            $seenIds[] = (string)$id;

            try {
                $this->syncProduct($id);
                $result['synced']++;
                $error = null;
            } catch (\Throwable $e) {
                Craft::error("Printful product {$id} failed to sync: " . $e->getMessage(), __METHOD__);
                $result['failed']++;
                $error = $e;
            }

            if ($onProduct) {
                $onProduct($id, (string)($summary['name'] ?? ''), $error);
            }
        }

        $result['disabled'] = $this->_disableProductsNotIn($seenIds);

        return $result;
    }

    /**
     * Fetches one product from Printful and creates or updates its entry.
     * Disables the entry if Printful no longer has the product.
     *
     * @param int $printfulProductId
     * @return Entry|null The saved entry, or null if the product was removed
     * @throws ApiException
     * @throws InvalidConfigException
     * @throws \Throwable if the entry can't be saved
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function syncProduct(int $printfulProductId): ?Entry
    {
        $data = PrintfulStore::getInstance()->getPrintful()->getProduct($printfulProductId);

        if ($data === null) {
            $this->disableProduct($printfulProductId);
            return null;
        }

        $product = $data['sync_product'] ?? [];
        $entry = $this->findEntry($printfulProductId) ?? $this->_newEntry();
        $settings = PrintfulStore::getInstance()->getSettings();

        $entry->title = (string)($product['name'] ?? $entry->title ?? 'Untitled product');
        $entry->setFieldValue($settings->productIdFieldHandle, (string)$printfulProductId);
        $catalog = $this->_catalogFor($data['sync_variants'] ?? []);
        $entry->setFieldValue($settings->variantsFieldHandle, $this->_mapVariants($data['sync_variants'] ?? [], $catalog));

        if ($settings->thumbnailFieldHandle !== '' && $entry->getFieldLayout()?->getFieldByHandle($settings->thumbnailFieldHandle)) {
            $entry->setFieldValue($settings->thumbnailFieldHandle, (string)($product['thumbnail_url'] ?? ''));
        }

        if ($settings->productTypeFieldHandle !== '' && $entry->getFieldLayout()?->getFieldByHandle($settings->productTypeFieldHandle)) {
            $entry->setFieldValue($settings->productTypeFieldHandle, (string)($catalog['product']['type'] ?? ''));
        }

        if (!empty($product['is_ignored'])) {
            $entry->enabled = false;
        }

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new \RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        return $entry;
    }

    /**
     * Disables the entry for a product that was deleted in Printful.
     * Entries are disabled rather than deleted so editor content isn't lost.
     *
     * @param int $printfulProductId
     * @throws InvalidConfigException
     * @throws \Throwable
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function disableProduct(int $printfulProductId): void
    {
        $entry = $this->findEntry($printfulProductId);

        if (!$entry || !$entry->enabled) {
            return;
        }

        $entry->enabled = false;
        Craft::$app->getElements()->saveElement($entry);
    }

    /**
     * Finds the entry for a Printful product, whatever its status.
     *
     * @param int $printfulProductId
     * @return Entry|null
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function findEntry(int $printfulProductId): ?Entry
    {
        $handle = PrintfulStore::getInstance()->getSettings()->productIdFieldHandle;

        return Entry::find()
            ->sectionId($this->getSection()->id)
            ->status(null)
            ->{$handle}((string)$printfulProductId)
            ->one();
    }

    // Private Methods
    // =========================================================================

    /**
     * @return Entry
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _newEntry(): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $this->getSection()->id;
        $entry->typeId = $this->getEntryType()->id;
        return $entry;
    }

    /**
     * Disables product entries whose Printful product ID isn't in the given list.
     *
     * @param string[] $printfulProductIds
     * @return int Number of entries disabled
     * @throws InvalidConfigException
     * @throws \Throwable
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _disableProductsNotIn(array $printfulProductIds): int
    {
        $handle = PrintfulStore::getInstance()->getSettings()->productIdFieldHandle;
        $count = 0;

        $entries = Entry::find()
            ->sectionId($this->getSection()->id)
            ->status('enabled')
            ->all();

        foreach ($entries as $entry) {
            $productId = (string)$entry->getFieldValue($handle);

            if ($productId === '' || in_array($productId, $printfulProductIds, true)) {
                continue;
            }

            $entry->enabled = false;
            Craft::$app->getElements()->saveElement($entry);
            $count++;
        }

        return $count;
    }

    /**
     * Maps Printful sync variants to the shape stored in the variants field.
     *
     * `id` is the sync variant ID (used for orders); `variant_id` is the catalog
     * variant ID (used for shipping rates).
     *
     * Variants are sorted by colour (Printful's order), then size (XS→5XL, or
     * smallest dimensions first), so templates can list option values in order.
     *
     * @param array<int, array<string, mixed>> $syncVariants
     * @param array{product: array<string, mixed>, variants: array<int, array<string, mixed>>}|null $catalog
     * @return array<int, array<string, mixed>>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _mapVariants(array $syncVariants, ?array $catalog = null): array
    {
        $variants = [];
        $colorCodes = [];

        foreach ($catalog['variants'] ?? [] as $catalogVariant) {
            if (!empty($catalogVariant['color_code'])) {
                $colorCodes[(int)$catalogVariant['id']] = (string)$catalogVariant['color_code'];
            }
        }

        foreach ($syncVariants as $variant) {
            if (!empty($variant['is_ignored'])) {
                continue;
            }

            $preview = null;
            $thumbnail = null;

            foreach ($variant['files'] ?? [] as $file) {
                if (($file['type'] ?? '') === 'preview') {
                    $preview = $file['preview_url'] ?? $file['thumbnail_url'] ?? null;
                    $thumbnail = $file['thumbnail_url'] ?? null;
                    break;
                }
            }

            $fallback = $variant['product']['image'] ?? null;

            $variants[] = [
                'id' => (int)$variant['id'],
                'variant_id' => (int)($variant['variant_id'] ?? 0),
                'name' => (string)($variant['name'] ?? ''),
                'sku' => (string)($variant['sku'] ?? ''),
                'price' => (string)($variant['retail_price'] ?? '0.00'),
                'currency' => (string)($variant['currency'] ?? 'USD'),
                'in_stock' => !in_array($variant['availability_status'] ?? '', self::UNAVAILABLE_STATUSES, true),
                'preview' => $preview ?? $fallback,
                'thumbnail' => $thumbnail ?? $fallback,
                'options' => $this->_parseOptions((string)($variant['name'] ?? '')),
                'color_code' => $colorCodes[(int)($variant['variant_id'] ?? 0)] ?? null,
            ];
        }

        return $this->_sortVariants($variants);
    }

    /**
     * Sorts variants by colour (first-seen order) then size, keeping the
     * original order for anything that can't be ranked.
     *
     * @param array<int, array<string, mixed>> $variants
     * @return array<int, array<string, mixed>>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _sortVariants(array $variants): array
    {
        $colorOrder = [];

        foreach ($variants as $variant) {
            $color = $variant['options']['color'] ?? '';
            $colorOrder[$color] ??= count($colorOrder);
        }

        $keyed = [];

        foreach (array_values($variants) as $index => $variant) {
            $keyed[] = [
                $colorOrder[$variant['options']['color'] ?? ''],
                $this->_sizeRank((string)($variant['options']['size'] ?? '')),
                $index,
                $variant,
            ];
        }

        usort($keyed, fn(array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_column($keyed, 3);
    }

    /**
     * Ranks a size: garment sizes in XXS→6XL order, dimensions (`4x4`, `18×24`)
     * by area, then anything else last.
     *
     * @param string $size
     * @return float
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _sizeRank(string $size): float
    {
        $garment = ['XXS' => 0, 'XS' => 1, 'S' => 2, 'M' => 3, 'L' => 4, 'XL' => 5, 'XXL' => 6, '2XL' => 6, 'XXXL' => 7, '3XL' => 7, '4XL' => 8, '5XL' => 9, '6XL' => 10];
        $key = strtoupper(trim($size));

        if (isset($garment[$key])) {
            return $garment[$key];
        }

        if (preg_match('/^(\d+(?:\.\d+)?)\s*[″"]?\s*[×x]\s*(\d+(?:\.\d+)?)/iu', $size, $matches)) {
            return 100 + (float)$matches[1] * (float)$matches[2];
        }

        return PHP_INT_MAX;
    }

    /**
     * Returns the catalog product and variants behind a sync product's variants.
     * All variants of a sync product share one catalog product.
     *
     * @param array<int, array<string, mixed>> $syncVariants
     * @return array{product: array<string, mixed>, variants: array<int, array<string, mixed>>}|null
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _catalogFor(array $syncVariants): ?array
    {
        $catalogProductId = (int)($syncVariants[0]['product']['product_id'] ?? 0);

        if ($catalogProductId === 0) {
            return null;
        }

        return PrintfulStore::getInstance()->getPrintful()->getCatalogProduct($catalogProductId);
    }

    /**
     * Parses a variant name ("Classic Tee / Black / S") into named options.
     * Segments are classified by value, not position.
     *
     * @param string $name
     * @return array<string, string>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _parseOptions(string $name): array
    {
        $parts = array_values(array_filter(array_map('trim', explode('/', $name))));
        array_shift($parts);

        $options = [];

        foreach ($parts as $part) {
            $key = $this->_classifyOption($part);

            if (isset($options[$key])) {
                $key = 'option_' . count($options);
            }

            $options[$key] = $part;
        }

        return $options;
    }

    /**
     * @param string $value
     * @return string 'size' or 'color'
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _classifyOption(string $value): string
    {
        // `u` flag throughout: Printful uses multibyte characters (× ″) in sizes,
        // which a byte-mode character class can never match.
        $sizePatterns = [
            '/^(XXS|XS|S|M|L|XL|XXL|XXXL|[2-6]XL)$/iu',
            '/^\d+(\.\d+)?\s*[″"]?\s*[×x]\s*\d+/iu',
            '/^\d[\d.]*\s*(in|cm|mm|oz|ml|l)\b/iu',
            '/^(one.?size|os|osfa)$/iu',
        ];

        foreach ($sizePatterns as $pattern) {
            if (preg_match($pattern, $value)) {
                return 'size';
            }
        }

        return 'color';
    }
}
