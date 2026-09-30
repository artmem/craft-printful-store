<?php

namespace artmem\printfulstore\variables;

use artmem\printfulstore\models\Order;
use artmem\printfulstore\PrintfulStore;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;

/**
 * `craft.printfulStore` in Twig.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class PrintfulStoreVariable
{
    // Public Methods
    // =========================================================================

    /**
     * The cart: `items` (keyed by line key), `itemCount`, `subtotal`, `currency`.
     *
     * @return array<string, mixed>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function cart(): array
    {
        return PrintfulStore::getInstance()->getCart()->toArray();
    }

    /**
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function itemCount(): int
    {
        return PrintfulStore::getInstance()->getCart()->getItemCount();
    }

    /**
     * A query for live product entries.
     *
     * @return EntryQuery
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function products(): EntryQuery
    {
        return Entry::find()->sectionId(PrintfulStore::getInstance()->getProducts()->getSection()->id);
    }

    /**
     * A product entry's variants as a plain array.
     *
     * @param Entry $entry
     * @return array<int, array<string, mixed>>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function variants(Entry $entry): array
    {
        return PrintfulStore::getInstance()->getProducts()->getVariants($entry);
    }

    /**
     * PayPal client ID for the JS SDK script tag.
     *
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function payPalClientId(): string
    {
        return PrintfulStore::getInstance()->getSettings()->getPayPalClientId();
    }

    /**
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function currency(): string
    {
        return PrintfulStore::getInstance()->getSettings()->currency;
    }

    /**
     * The order just completed in this session, for the confirmation page.
     *
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function lastOrder(): ?Order
    {
        return PrintfulStore::getInstance()->getCheckout()->getLastOrder();
    }
}
