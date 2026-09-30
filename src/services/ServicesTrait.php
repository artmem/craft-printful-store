<?php

namespace artmem\printfulstore\services;

/**
 * Registers the plugin's services and provides typed accessors.
 *
 * @property Cart $cart
 * @property Checkout $checkout
 * @property Mockups $mockups
 * @property Orders $orders
 * @property PayPal $payPal
 * @property Printful $printful
 * @property Products $products
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
trait ServicesTrait
{
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public static function config(): array
    {
        return [
            'components' => [
                'cart' => ['class' => Cart::class],
                'checkout' => ['class' => Checkout::class],
                'mockups' => ['class' => Mockups::class],
                'orders' => ['class' => Orders::class],
                'payPal' => ['class' => PayPal::class],
                'printful' => ['class' => Printful::class],
                'products' => ['class' => Products::class],
            ],
        ];
    }

    /**
     * @return Cart
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getCart(): Cart
    {
        $component = $this->get('cart');
        assert($component instanceof Cart);
        return $component;
    }

    /**
     * @return Checkout
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getCheckout(): Checkout
    {
        $component = $this->get('checkout');
        assert($component instanceof Checkout);
        return $component;
    }

    /**
     * @return Mockups
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getMockups(): Mockups
    {
        $component = $this->get('mockups');
        assert($component instanceof Mockups);
        return $component;
    }

    /**
     * @return Orders
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrders(): Orders
    {
        $component = $this->get('orders');
        assert($component instanceof Orders);
        return $component;
    }

    /**
     * @return PayPal
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPayPal(): PayPal
    {
        $component = $this->get('payPal');
        assert($component instanceof PayPal);
        return $component;
    }

    /**
     * @return Printful
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getPrintful(): Printful
    {
        $component = $this->get('printful');
        assert($component instanceof Printful);
        return $component;
    }

    /**
     * @return Products
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getProducts(): Products
    {
        $component = $this->get('products');
        assert($component instanceof Products);
        return $component;
    }
}
