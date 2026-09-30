<?php

namespace artmem\printfulstore\controllers;

use artmem\printfulstore\enums\OrderStatus;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP screens for viewing orders and resending them to Printful.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class OrdersController extends Controller
{
    // Const Properties
    // =========================================================================

    private const PAGE_SIZE = 50;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(PrintfulStore::PERMISSION_MANAGE_ORDERS);

        return true;
    }

    /**
     * Lists orders, optionally filtered by status.
     *
     * @return Response
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionIndex(): Response
    {
        $status = OrderStatus::tryFrom((string)$this->request->getQueryParam('status', ''));
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $orders = PrintfulStore::getInstance()->getOrders();

        return $this->renderTemplate('printful-store/orders/_index.twig', [
            'orders' => $orders->getOrders($status, self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE),
            'pageSize' => self::PAGE_SIZE,
            'page' => $page,
            'status' => $status,
            'statuses' => OrderStatus::cases(),
            'attentionCount' => $orders->getAttentionCount(),
        ]);
    }

    /**
     * @param int $orderId
     * @return Response
     * @throws NotFoundHttpException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionView(int $orderId): Response
    {
        $order = PrintfulStore::getInstance()->getOrders()->getOrderById($orderId);

        if (!$order) {
            throw new NotFoundHttpException('Order not found');
        }

        return $this->renderTemplate('printful-store/orders/_view.twig', [
            'order' => $order,
        ]);
    }

    /**
     * Resends a paid or failed order to Printful.
     *
     * @return Response|null
     * @throws NotFoundHttpException
     * @throws \yii\web\BadRequestHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     * @throws \yii\db\Exception
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function actionSubmit(): ?Response
    {
        $this->requirePostRequest();

        $orders = PrintfulStore::getInstance()->getOrders();
        $order = $orders->getOrderById((int)$this->request->getRequiredBodyParam('orderId'));

        if (!$order) {
            throw new NotFoundHttpException('Order not found');
        }

        if (!$order->status->canSubmit()) {
            return $this->asFailure(Craft::t('printful-store', 'This order can’t be sent to Printful.'));
        }

        if (!$orders->submitToPrintful($order)) {
            return $this->asFailure(Craft::t('printful-store', 'Printful rejected the order: {error}', [
                'error' => $order->printfulError,
            ]));
        }

        return $this->asSuccess(Craft::t('printful-store', 'Order sent to Printful.'));
    }
}
