<?php

namespace artmem\printfulstore\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Printful Store settings.
 *
 * Secrets are stored as environment variable references (e.g. `$PRINTFUL_API_KEY`)
 * because plugin settings are written to project config, which is committed.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Settings extends Model
{
    // Public Properties
    // =========================================================================

    /**
     * @var string Printful private token (env var reference)
     */
    public string $printfulApiKey = '$PRINTFUL_API_KEY';

    /**
     * @var string Printful store ID, required for account-level tokens (env var reference)
     */
    public string $printfulStoreId = '$PRINTFUL_STORE_ID';

    /**
     * @var string Shared token appended to the webhook URL (env var reference)
     */
    public string $webhookToken = '$PRINTFUL_WEBHOOK_TOKEN';

    /**
     * @var bool|string Whether Printful orders are confirmed for fulfillment immediately.
     * When off, orders are created as drafts to confirm in the Printful dashboard.
     */
    public bool|string $confirmOrders = false;

    /**
     * @var string PayPal REST client ID (env var reference)
     */
    public string $payPalClientId = '$PAYPAL_CLIENT_ID';

    /**
     * @var string PayPal REST secret (env var reference)
     */
    public string $payPalSecret = '$PAYPAL_SECRET';

    /**
     * @var bool|string Whether to use the PayPal sandbox
     */
    public bool|string $payPalSandbox = true;

    /**
     * @var string ISO 4217 currency code used for rates, PayPal, and Printful
     */
    public string $currency = 'USD';

    /**
     * @var string|null UID of the section products sync into
     */
    public ?string $productSectionUid = null;

    /**
     * @var string|null UID of the entry type used for new products
     */
    public ?string $productEntryTypeUid = null;

    /**
     * @var string Handle of the plain text field holding the Printful product ID
     */
    public string $productIdFieldHandle = 'printfulProductID';

    /**
     * @var string Handle of the JSON field holding variant data
     */
    public string $variantsFieldHandle = 'variants';

    /**
     * @var string Handle of the plain text field holding the thumbnail URL (optional)
     */
    public string $thumbnailFieldHandle = 'thumbnailUrl';

    /**
     * @var string Handle of the plain text field holding the Printful catalog product type,
     * e.g. `T-SHIRT`, `STICKER`, `MUG` (optional)
     */
    public string $productTypeFieldHandle = '';

    // Public Methods
    // =========================================================================

    /**
     * Returns the resolved Printful API key.
     *
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPrintfulApiKey(): string
    {
        return $this->_resolve($this->printfulApiKey) ?? '';
    }

    /**
     * Returns the resolved Printful store ID, or null when unset.
     *
     * @return string|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPrintfulStoreId(): ?string
    {
        return $this->_resolve($this->printfulStoreId);
    }

    /**
     * Returns the resolved webhook token, or null when unset.
     *
     * @return string|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getWebhookToken(): ?string
    {
        return $this->_resolve($this->webhookToken);
    }

    /**
     * @return bool
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getConfirmOrders(): bool
    {
        return App::parseBooleanEnv($this->confirmOrders) ?? false;
    }

    /**
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPayPalClientId(): string
    {
        return $this->_resolve($this->payPalClientId) ?? '';
    }

    /**
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPayPalSecret(): string
    {
        return $this->_resolve($this->payPalSecret) ?? '';
    }

    /**
     * Sandbox stays on unless explicitly disabled.
     *
     * @return bool
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPayPalSandbox(): bool
    {
        return App::parseBooleanEnv($this->payPalSandbox) ?? true;
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['printfulApiKey', 'payPalClientId', 'payPalSecret', 'currency', 'productIdFieldHandle', 'variantsFieldHandle'], 'required'];
        $rules[] = [['currency'], 'match', 'pattern' => '/^[A-Z]{3}$/', 'message' => Craft::t('printful-store', 'Use a three-letter currency code, e.g. USD.')];
        $rules[] = [['productIdFieldHandle', 'variantsFieldHandle', 'thumbnailFieldHandle', 'productTypeFieldHandle'], 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9_]*$/'];
        return $rules;
    }

    // Private Methods
    // =========================================================================

    /**
     * Resolves an env var reference, treating an unresolved `$VAR` as unset.
     *
     * @param string $value
     * @return string|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _resolve(string $value): ?string
    {
        $resolved = App::parseEnv($value);

        if (!is_string($resolved) || $resolved === '' || str_starts_with($resolved, '$')) {
            return null;
        }

        return $resolved;
    }
}
