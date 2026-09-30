<?php

namespace artmem\printfulstore\controllers;

use artmem\printfulstore\exceptions\CheckoutException;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\web\Controller;
use yii\web\Response;

/**
 * Public JSON endpoints for checkout, called by the checkout page and the
 * PayPal JS SDK.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class CheckoutController extends Controller
{
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['shipping-rates', 'create-paypal-order', 'capture-paypal-order'];

    // Public Methods
    // =========================================================================

    /**
     * Body: name, email, address1, address2, city, state_code, country_code, zip, phone.
     *
     * @return Response
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionShippingRates(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => [
            'rates' => PrintfulStore::getInstance()->getCheckout()->quoteShipping($this->request->getBodyParams()),
        ], Craft::t('printful-store', 'We couldn’t calculate shipping for that address. Please check it and try again.'));
    }

    /**
     * Body: shippingRateId.
     *
     * @return Response
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionCreatePaypalOrder(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => [
            'orderId' => PrintfulStore::getInstance()->getCheckout()->createPayPalOrder(
                (string)$this->request->getRequiredBodyParam('shippingRateId'),
            ),
        ], Craft::t('printful-store', 'We couldn’t start your PayPal payment. Please try again.'));
    }

    /**
     * Body: orderId (the PayPal order ID from onApprove).
     *
     * @return Response
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionCapturePaypalOrder(): Response
    {
        $this->requirePostRequest();

        return $this->_run(function() {
            $order = PrintfulStore::getInstance()->getCheckout()->capturePayPalOrder(
                (string)$this->request->getRequiredBodyParam('orderId'),
            );

            return ['reference' => $order->reference];
        }, Craft::t('printful-store', 'Something went wrong while completing your order. Please contact us before trying again, so you aren’t charged twice.'));
    }

    // Private Methods
    // =========================================================================

    /**
     * Runs a checkout step, returning shopper-safe errors and logging the rest.
     *
     * @param callable $step Returns the success payload
     * @param string $fallbackError Shown for unexpected errors
     * @return Response
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _run(callable $step, string $fallbackError): Response
    {
        try {
            return $this->asJson(['success' => true] + $step());
        } catch (CheckoutException $e) {
            return $this->asJson(['success' => false, 'error' => $e->getMessage(), 'field' => $e->field])->setStatusCode(400);
        } catch (\Throwable $e) {
            Craft::error('Checkout error: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return $this->asJson(['success' => false, 'error' => $fallbackError])->setStatusCode(500);
        }
    }
}
