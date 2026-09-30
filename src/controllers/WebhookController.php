<?php

namespace artmem\printfulstore\controllers;

use artmem\printfulstore\jobs\SyncProduct;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\web\Controller;
use yii\web\Response;

/**
 * Receives Printful webhooks.
 *
 * Printful's v1 webhooks aren't signed, so the endpoint is authenticated with
 * a shared token in the URL. The payload is only used for the product ID — the
 * product itself is always re-fetched from the Printful API.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class WebhookController extends Controller
{
    // Const Properties
    // =========================================================================

    /**
     * Query parameter carrying the webhook token. Not `token` — Craft reserves
     * that for its own tokens (GeneralConfig::$tokenParam) and returns a 404.
     */
    public const KEY_PARAM = 'key';

    // Public Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    public $enableCsrfValidation = false;

    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['handle'];

    // Public Methods
    // =========================================================================

    /**
     * @return Response
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionHandle(): Response
    {
        $this->requirePostRequest();

        $expected = PrintfulStore::getInstance()->getSettings()->getWebhookToken();
        $token = (string)$this->request->getQueryParam(self::KEY_PARAM, '');

        if ($expected === null || !hash_equals($expected, $token)) {
            Craft::warning('Rejected Printful webhook with a missing or invalid token.', __METHOD__);
            return $this->asJson(['success' => false])->setStatusCode(403);
        }

        $payload = Json::decodeIfJson($this->request->getRawBody());
        $type = is_array($payload) ? (string)($payload['type'] ?? '') : '';
        $productId = is_array($payload) ? (int)($payload['data']['sync_product']['id'] ?? 0) : 0;

        if ($productId && in_array($type, ['product_synced', 'product_updated', 'product_deleted'], true)) {
            Queue::push(new SyncProduct(['printfulProductId' => $productId]));
            Craft::info("Queued sync for Printful product {$productId} ({$type}).", __METHOD__);
        }

        return $this->asJson(['success' => true]);
    }
}
