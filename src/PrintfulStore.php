<?php

namespace artmem\printfulstore;

use artmem\printfulstore\models\Settings;
use artmem\printfulstore\services\Mockups;
use artmem\printfulstore\services\ServicesTrait;
use artmem\printfulstore\variables\PrintfulStoreVariable;
use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use yii\base\Event;

/**
 * Printful Store — sells Printful products synced into Craft entries, with a
 * session cart and PayPal checkout. Orders are recorded locally and forwarded
 * to Printful for fulfillment.
 *
 * @method static PrintfulStore getInstance()
 * @method Settings getSettings()
 *
 * @author Artificial Memory <nat@artificialmemory.com>
 * @copyright Artificial Memory
 * @license https://craftcms.github.io/license/ Craft License
 * @since 1.0.0
 */
class PrintfulStore extends Plugin
{
    // Traits
    // =========================================================================

    use ServicesTrait;

    // Const Properties
    // =========================================================================

    /**
     * Permission required to view orders and retry Printful submissions.
     */
    public const PERMISSION_MANAGE_ORDERS = 'printful-store:manage-orders';

    // Public Properties
    // =========================================================================

    /**
     * @var string
     */
    public string $schemaVersion = '1.0.0';

    /**
     * @var bool
     */
    public bool $hasCpSettings = true;

    /**
     * @var bool
     */
    public bool $hasCpSection = true;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $this->_registerVariable();
        $this->_registerPermissions();
        $this->_registerCpRoutes();
        $this->_registerSiteRoutes();
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();

        if (!$user || !$user->can(self::PERMISSION_MANAGE_ORDERS)) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('printful-store', 'Store Orders');
        $item['url'] = 'printful-store/orders';

        return $item;
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return Craft::createObject(Settings::class);
    }

    /**
     * @inheritdoc
     */
    protected function settingsHtml(): ?string
    {
        $sections = [];
        $entryTypes = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $sections[] = ['label' => $section->name, 'value' => $section->uid];

            foreach ($section->getEntryTypes() as $entryType) {
                $entryTypes[$section->uid][] = ['label' => $entryType->name, 'value' => $entryType->uid];
            }
        }

        return Craft::$app->getView()->renderTemplate('printful-store/_settings.twig', [
            'plugin' => $this,
            'settings' => $this->getSettings(),
            'sectionOptions' => $sections,
            'entryTypeOptions' => $entryTypes,
        ]);
    }

    // Private Methods
    // =========================================================================

    /**
     * Exposes `craft.printfulStore` to Twig.
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _registerVariable(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('printfulStore', PrintfulStoreVariable::class);
            }
        );
    }

    /**
     * Registers the order-management permission.
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('printful-store', 'Printful Store'),
                    'permissions' => [
                        self::PERMISSION_MANAGE_ORDERS => [
                            'label' => Craft::t('printful-store', 'Manage store orders'),
                        ],
                    ],
                ];
            }
        );
    }

    /**
     * Registers CP routes for the orders screens.
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _registerCpRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['printful-store'] = 'printful-store/orders/index';
                $event->rules['printful-store/orders'] = 'printful-store/orders/index';
                $event->rules['printful-store/orders/<orderId:\d+>'] = 'printful-store/orders/view';
            }
        );
    }

    /**
     * Routes `/mockups/<file>` to the resizer when the file doesn't exist yet
     * (the web server serves it directly once it does).
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _registerSiteRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules[Mockups::FOLDER . '/<file:' . Mockups::NAME_PATTERN . '-\\d+\\.(?:webp|jpg)>'] = 'printful-store/mockups/serve';
            }
        );
    }
}
