<?php

namespace artmem\printfulstore\jobs;

use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\queue\BaseJob;

/**
 * Re-syncs one Printful product into its entry. Pushed by the webhook.
 * If the product was deleted in Printful, the entry is disabled.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class SyncProduct extends BaseJob
{
    // Public Properties
    // =========================================================================

    /**
     * @var int
     */
    public int $printfulProductId;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        PrintfulStore::getInstance()->getProducts()->syncProduct($this->printfulProductId);
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return Craft::t('printful-store', 'Syncing Printful product {id}', ['id' => $this->printfulProductId]);
    }
}
