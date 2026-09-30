<?php

namespace artmem\printfulstore\controllers;

use artmem\printfulstore\exceptions\CheckoutException;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\web\Controller;
use yii\web\Response;

/**
 * Public JSON endpoints for the session cart.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class CartController extends Controller
{
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['get', 'add', 'update', 'remove', 'clear'];

    // Public Methods
    // =========================================================================

    /**
     * @return Response
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionGet(): Response
    {
        return $this->_cartResponse();
    }

    /**
     * Body: entryId, variantId (sync variant ID), qty (default 1).
     *
     * @return Response
     * @throws \yii\web\BadRequestHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionAdd(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => PrintfulStore::getInstance()->getCart()->add(
            (int)$this->request->getRequiredBodyParam('entryId'),
            (int)$this->request->getRequiredBodyParam('variantId'),
            (int)($this->request->getBodyParam('qty') ?? 1),
        ));
    }

    /**
     * Body: key, qty. A qty of 0 removes the line.
     *
     * @return Response
     * @throws \yii\web\BadRequestHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionUpdate(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => PrintfulStore::getInstance()->getCart()->update(
            (string)$this->request->getRequiredBodyParam('key'),
            (int)$this->request->getRequiredBodyParam('qty'),
        ));
    }

    /**
     * Body: key.
     *
     * @return Response
     * @throws \yii\web\BadRequestHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionRemove(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => PrintfulStore::getInstance()->getCart()->remove(
            (string)$this->request->getRequiredBodyParam('key'),
        ));
    }

    /**
     * @return Response
     * @throws \yii\web\MethodNotAllowedHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionClear(): Response
    {
        $this->requirePostRequest();

        return $this->_run(fn() => PrintfulStore::getInstance()->getCart()->clear());
    }

    // Private Methods
    // =========================================================================

    /**
     * Runs a cart change and returns the updated cart, or a shopper-safe error.
     *
     * @param callable $change
     * @return Response
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _run(callable $change): Response
    {
        try {
            $change();
        } catch (CheckoutException $e) {
            return $this->asJson(['success' => false, 'error' => $e->getMessage()] + $this->_cartData())->setStatusCode(400);
        } catch (\Throwable $e) {
            Craft::error('Cart error: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'error' => Craft::t('printful-store', 'Something went wrong. Please try again.')])->setStatusCode(500);
        }

        return $this->_cartResponse();
    }

    /**
     * @return Response
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _cartResponse(): Response
    {
        return $this->asJson(['success' => true] + $this->_cartData());
    }

    /**
     * @return array<string, mixed>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _cartData(): array
    {
        $cart = PrintfulStore::getInstance()->getCart()->toArray();

        return [
            'cart' => $cart,
            'itemCount' => $cart['itemCount'],
            'subtotal' => $cart['subtotal'],
        ];
    }
}
