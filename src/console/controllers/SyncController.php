<?php

namespace artmem\printfulstore\console\controllers;

use artmem\printfulstore\controllers\WebhookController;
use artmem\printfulstore\PrintfulStore;
use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\UrlHelper;
use yii\console\ExitCode;

/**
 * Syncs products from Printful and registers the webhook.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class SyncController extends Controller
{
    // Public Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    public $defaultAction = 'all';

    // Public Methods
    // =========================================================================

    /**
     * Syncs every Printful product, and disables entries for products that no longer exist.
     *
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionAll(): int
    {
        $this->stdout("Fetching products from Printful…\n");

        try {
            $result = PrintfulStore::getInstance()->getProducts()->syncAll(function(int $id, string $name, ?\Throwable $error) {
                $this->stdout("  {$id} {$name} … ");
                if ($error) {
                    $this->stdout('failed: ' . $error->getMessage() . "\n", Console::FG_RED);
                    return;
                }
                $this->stdout("done\n", Console::FG_GREEN);
            });
        } catch (\Throwable $e) {
            $this->stderr('Sync failed: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(sprintf("Synced %d, failed %d, disabled %d.\n", $result['synced'], $result['failed'], $result['disabled']));

        return $result['failed'] > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Syncs one Printful product by its sync product ID.
     *
     * @param int $id
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionProduct(int $id): int
    {
        try {
            $entry = PrintfulStore::getInstance()->getProducts()->syncProduct($id);
        } catch (\Throwable $e) {
            $this->stderr('Sync failed: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout($entry ? "Synced to entry {$entry->id}.\n" : "Product not found in Printful; entry disabled.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Points the Printful store's webhook at this site. Run once per environment
     * after setting the webhook token.
     *
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionRegisterWebhook(): int
    {
        $token = PrintfulStore::getInstance()->getSettings()->getWebhookToken();

        if ($token === null) {
            $this->stderr("Set the webhook token in the Printful Store settings first.\n", Console::FG_RED);
            return ExitCode::CONFIG;
        }

        $url = UrlHelper::actionUrl('printful-store/webhook/handle', [WebhookController::KEY_PARAM => $token]);

        if (!str_starts_with($url, 'https://')) {
            $this->stderr("Printful needs a public HTTPS URL, but this site's URL is {$url}\n", Console::FG_RED);
            return ExitCode::CONFIG;
        }

        try {
            PrintfulStore::getInstance()->getPrintful()->setWebhook($url);
        } catch (\Throwable $e) {
            $this->stderr('Could not register webhook: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout('Webhook registered: ' . UrlHelper::actionUrl('printful-store/webhook/handle') . '?' . WebhookController::KEY_PARAM . "=…\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
