<?php

namespace artmem\printfulstore\migrations;

use artmem\printfulstore\db\Table;
use craft\db\Migration;

/**
 * Creates the orders table.
 *
 * The plugin deliberately does not create sections or fields — the product
 * section, entry type, and field handles are chosen in the plugin settings.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Install extends Migration
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if ($this->db->tableExists(Table::ORDERS)) {
            return true;
        }

        $this->createTable(Table::ORDERS, [
            'id' => $this->primaryKey(),
            'reference' => $this->string(12)->notNull(),
            'status' => $this->string(16)->notNull()->defaultValue('pending'),
            'paypalOrderId' => $this->string(64)->notNull(),
            'paypalCaptureId' => $this->string(64)->null(),
            'printfulOrderId' => $this->string(64)->null(),
            'printfulError' => $this->text()->null(),
            'customerEmail' => $this->string(255)->null(),
            'customerName' => $this->string(255)->null(),
            'currency' => $this->char(3)->notNull(),
            'lineItems' => $this->json()->notNull(),
            'recipient' => $this->json()->notNull(),
            'shippingMethod' => $this->string(64)->notNull(),
            'shippingName' => $this->string(255)->null(),
            'subtotal' => $this->decimal(10, 2)->notNull(),
            'shipping' => $this->decimal(10, 2)->notNull(),
            'total' => $this->decimal(10, 2)->notNull(),
            'datePaid' => $this->dateTime()->null(),
            'dateSubmitted' => $this->dateTime()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Table::ORDERS, ['reference'], true);
        $this->createIndex(null, Table::ORDERS, ['paypalOrderId'], true);
        $this->createIndex(null, Table::ORDERS, ['status']);
        $this->createIndex(null, Table::ORDERS, ['dateCreated']);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::ORDERS);
        return true;
    }
}
