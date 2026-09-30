<?php

namespace artmem\printfulstore\services;

use Craft;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\image\Raster;
use yii\base\Component;
use yii\base\Exception;

/**
 * Resized copies of Printful mockups.
 *
 * Printful's preview PNGs are 800px and 300–900 KB each. Templates ask for a
 * width and get `/mockups/<file>-<width>.webp`. The first request for that
 * URL is routed to the plugin, which fetches the Printful file, resizes it
 * once and saves it under `@webroot/mockups/`; after that the web server
 * serves the static file. Only Printful CDN files and a fixed set of widths
 * can be generated.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Mockups extends Component
{
    // Const Properties
    // =========================================================================

    /**
     * Widths that can be generated (the Printful previews are 800px wide).
     */
    public const WIDTHS = [160, 320, 480, 640, 800];

    /**
     * URL segment and webroot folder for generated files.
     */
    public const FOLDER = 'mockups';

    /**
     * Printful CDN file name: 32 hex characters and a kind, e.g. `ab17…_preview`.
     */
    public const NAME_PATTERN = '[a-f0-9]{32}_(?:preview|thumb|mockup)';

    /**
     * WebP quality for generated files.
     */
    private const QUALITY = 80;

    // Public Methods
    // =========================================================================

    /**
     * Returns the URL of a resized copy, or the original URL if it isn't a
     * Printful CDN file we can resize.
     *
     * @param string|null $sourceUrl A Printful mockup URL
     * @param int $width Rounded up to the nearest allowed width
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function url(?string $sourceUrl, int $width): string
    {
        $name = $this->nameFromUrl((string)$sourceUrl);

        if ($name === null) {
            return (string)$sourceUrl;
        }

        return UrlHelper::siteUrl(self::FOLDER . "/{$name}-{$this->_allowedWidth($width)}.{$this->_extension()}");
    }

    /**
     * Returns a `srcset` value for a mockup at the given widths.
     *
     * @param string|null $sourceUrl
     * @param int[] $widths
     * @return string Empty if the URL can't be resized
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function srcset(?string $sourceUrl, array $widths = self::WIDTHS): string
    {
        if ($this->nameFromUrl((string)$sourceUrl) === null) {
            return '';
        }

        $widths = array_unique(array_map(fn(int $width) => $this->_allowedWidth($width), $widths));
        sort($widths);

        return implode(', ', array_map(fn(int $width) => $this->url($sourceUrl, $width) . " {$width}w", $widths));
    }

    /**
     * Extracts the file name from a Printful CDN URL, e.g.
     * `https://files.cdn.printful.com/files/ab1/ab17…_preview.png` → `ab17…_preview`.
     *
     * @param string $url
     * @return string|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function nameFromUrl(string $url): ?string
    {
        if (!preg_match('#^https://files\.cdn\.printful\.com/files/([a-f0-9]{3})/(' . self::NAME_PATTERN . ')\.png$#', $url, $matches)) {
            return null;
        }

        return str_starts_with($matches[2], $matches[1]) ? $matches[2] : null;
    }

    /**
     * Generates (if needed) the resized file and returns its path.
     *
     * @param string $name Printful file name, as returned by nameFromUrl()
     * @param int $width One of WIDTHS
     * @param string $extension `webp` or `jpg`
     * @return string Absolute path of the generated file
     * @throws \InvalidArgumentException if the name, width or extension isn't allowed
     * @throws Exception if the source can't be fetched or the image can't be saved
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function generate(string $name, int $width, string $extension): string
    {
        if (!preg_match('/^' . self::NAME_PATTERN . '$/', $name) || !in_array($width, self::WIDTHS, true) || !in_array($extension, ['webp', 'jpg'], true)) {
            throw new \InvalidArgumentException('Unsupported mockup.');
        }

        $folder = Craft::getAlias('@webroot') . DIRECTORY_SEPARATOR . self::FOLDER;
        $target = $folder . DIRECTORY_SEPARATOR . "{$name}-{$width}.{$extension}";

        if (is_file($target)) {
            return $target;
        }

        FileHelper::createDirectory($folder);
        $tempPath = Craft::$app->getPath()->getTempPath();
        // Unique per request: other widths of the same mockup may be generating in parallel.
        $unique = uniqid('', true);
        $source = $tempPath . DIRECTORY_SEPARATOR . "mockup-{$name}-{$width}-{$unique}.png";
        $partial = $tempPath . DIRECTORY_SEPARATOR . "mockup-{$name}-{$width}-{$unique}.{$extension}";

        try {
            Craft::createGuzzleClient(['timeout' => 20])->get(
                'https://files.cdn.printful.com/files/' . substr($name, 0, 3) . "/{$name}.png",
                ['sink' => $source],
            );
        } catch (\Throwable $e) {
            throw new Exception("Could not fetch Printful mockup {$name}: " . $e->getMessage(), 0, $e);
        }

        try {
            $image = Craft::$app->getImages()->loadImage($source);
            $image->scaleToFit($width, $width, false);
            if ($image instanceof Raster) {
                $image->setQuality(self::QUALITY);
            }
            $image->saveAs($partial);
            // Rename is atomic, so a concurrent request never serves a half-written file.
            rename($partial, $target);
        } finally {
            FileHelper::unlink($source);
            if (is_file($partial)) {
                FileHelper::unlink($partial);
            }
        }

        return $target;
    }

    // Private Methods
    // =========================================================================

    /**
     * @param int $width
     * @return int The smallest allowed width at least as wide, or the largest
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _allowedWidth(int $width): int
    {
        foreach (self::WIDTHS as $allowed) {
            if ($allowed >= $width) {
                return $allowed;
            }
        }

        return self::WIDTHS[array_key_last(self::WIDTHS)];
    }

    /**
     * @return string `webp` where the image driver supports it, otherwise `jpg`
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _extension(): string
    {
        return Craft::$app->getImages()->getSupportsWebP() ? 'webp' : 'jpg';
    }
}
