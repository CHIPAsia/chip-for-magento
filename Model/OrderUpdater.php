<?php
/**
 * CHIP order status updater for Magento 2
 *
 * @category  Payment
 * @package   CHIPAsia_ChipPaymentGateway
 * @author    CHIPAsia
 * @copyright Copyright (c) 2026 CHIPAsia
 * @license   OSL-3.0
 */

namespace CHIPAsia\ChipPaymentGateway\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;

/**
 * Updates Magento order state/status based on CHIP payment status.
 *
 * Uses MySQL GET_LOCK/RELEASE_LOCK (same pattern as the CHIP WooCommerce
 * plugin) so concurrent webhook callbacks for the same order are processed
 * one at a time.
 */
class OrderUpdater
{
    /**
     * Lock acquisition timeout in seconds.
     */
    const LOCK_TIMEOUT = 15;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @param OrderFactory $orderFactory
     * @param ResourceConnection $resourceConnection
     * @param LoggerInterface $logger
     */
    public function __construct(
        OrderFactory $orderFactory,
        ResourceConnection $resourceConnection,
        LoggerInterface $logger
    ) {
        $this->orderFactory = $orderFactory;
        $this->resourceConnection = $resourceConnection;
        $this->logger = $logger;
    }

    /**
     * Update order state based on CHIP payment status.
     *
     * The order is reloaded after the advisory lock is acquired so two
     * concurrent callbacks cannot act on the state captured before the lock.
     *
     * @param Order $order
     * @param array $paymentData
     * @return void
     */
    public function update(Order $order, $paymentData)
    {
        if (!is_array($paymentData)
            || !isset($paymentData['status'])
            || !is_string($paymentData['status'])
        ) {
            return;
        }

        $orderId = (int) $order->getId();
        if ($orderId <= 0) {
            return;
        }

        $lockName = 'chip_payment_' . $orderId;
        $connection = $this->resourceConnection->getConnection();

        try {
            $lockAcquired = (bool) $connection->fetchOne(
                'SELECT GET_LOCK(?, ?)',
                array($lockName, self::LOCK_TIMEOUT)
            );

            if (!$lockAcquired) {
                $this->logger->warning(
                    'CHIP callback: could not acquire lock for order ' . $order->getIncrementId()
                );
                return;
            }

            $lockedOrder = $this->orderFactory->create()->load($orderId);
            if (!$lockedOrder || !$lockedOrder->getId()) {
                $this->logger->warning(
                    'CHIP callback: order no longer exists for order ' . $order->getIncrementId()
                );
            } elseif (!$this->isPaymentBoundToOrder($lockedOrder, $paymentData)) {
                $this->logger->warning(
                    'CHIP callback: payment does not belong to order ' . $order->getIncrementId()
                );
            } elseif ($paymentData['status'] === 'paid'
                && !$this->paymentMatchesOrderAmount($lockedOrder, $paymentData)
            ) {
                $this->logger->warning(
                    'CHIP callback: paid amount does not match order ' . $order->getIncrementId()
                );
            } else {
                $this->updateOrderState($lockedOrder, $paymentData);
                $order->setState($lockedOrder->getState());
                $order->setStatus($lockedOrder->getStatus());
            }

            $connection->query('SELECT RELEASE_LOCK(?)', array($lockName));
        } catch (\Exception $e) {
            $this->logger->error(
                'CHIP callback error for order ' . $order->getIncrementId() . ': ' . $e->getMessage()
            );
            try {
                $connection->query('SELECT RELEASE_LOCK(?)', array($lockName));
            } catch (\Exception $ignored) {
            }
        }
    }

    /**
     * Whether a payment payload is the purchase stored on this order.
     *
     * The callback resolves the order from the payload's reference, so the
     * payload's purchase id must also match the id saved when this module
     * created the purchase. This prevents a signed payload for another
     * purchase (or another payment method) from changing this order.
     *
     * @param Order $order
     * @param array $paymentData
     * @return bool
     */
    public function isPaymentBoundToOrder(Order $order, $paymentData)
    {
        if (!is_array($paymentData)
            || !isset($paymentData['id'])
            || !is_scalar($paymentData['id'])
        ) {
            return false;
        }

        $purchaseId = trim((string) $paymentData['id']);
        if ($purchaseId === '') {
            return false;
        }

        $payment = $order->getPayment();
        if (!$payment) {
            return false;
        }

        $method = (string) $payment->getMethod();
        if ($method !== Chip::CODE && $method !== Chip::VAULT_CODE) {
            return false;
        }

        $storedPurchaseId = $payment->getAdditionalInformation('chip_purchase_id');
        if (!is_scalar($storedPurchaseId)) {
            return false;
        }

        $storedPurchaseId = trim((string) $storedPurchaseId);
        if ($storedPurchaseId === '') {
            return false;
        }

        return hash_equals($storedPurchaseId, $purchaseId);
    }

    /**
     * Compare a paid purchase's total and currency with the order.
     *
     * CHIP returns the amount actually charged in total_override (the order
     * total sent to CHIP). Only when there is no override does the calculated
     * total represent the paid amount. A present purchase object must carry a
     * valid amount and currency that both match the order; the comparison is
     * skipped only when the response has no purchase details at all.
     *
     * @param Order $order
     * @param array $paymentData
     * @return bool
     */
    public function paymentMatchesOrderAmount(Order $order, $paymentData)
    {
        if (!is_array($paymentData)
            || !array_key_exists('purchase', $paymentData)
        ) {
            return true;
        }

        if (!is_array($paymentData['purchase'])) {
            return false;
        }

        $purchase = $paymentData['purchase'];
        if (array_key_exists('total_override', $purchase)
            && $purchase['total_override'] !== null
        ) {
            $amount = $this->parseMinorAmount($purchase['total_override']);
        } elseif (array_key_exists('total', $purchase)
            && $purchase['total'] !== null
        ) {
            $amount = $this->parseMinorAmount($purchase['total']);
        } else {
            return false;
        }

        if ($amount === null) {
            return false;
        }

        if (!isset($purchase['currency']) || !is_string($purchase['currency'])) {
            return false;
        }

        $currency = trim($purchase['currency']);
        if ($currency === '') {
            return false;
        }

        $orderTotal = (int) round((float) $order->getGrandTotal() * 100);
        $orderCurrency = trim((string) $order->getOrderCurrencyCode());
        if ($orderCurrency === '') {
            return false;
        }

        return $amount === $orderTotal
            && strcasecmp($currency, $orderCurrency) === 0;
    }

    /**
     * Parse a CHIP minor-unit amount, rejecting fractional/invalid values.
     *
     * @param mixed $value
     * @return int|null
     */
    protected function parseMinorAmount($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_float($value)) {
            if (!is_finite($value)
                || $value < 0
                || floor($value) != $value
                || $value > PHP_INT_MAX
            ) {
                return null;
            }
            return (int) $value;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || preg_match('/^[0-9]+$/', $value) !== 1) {
                return null;
            }
            $max = (string) PHP_INT_MAX;
            if (strlen($value) > strlen($max)
                || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)
            ) {
                return null;
            }
            return (int) $value;
        }

        return null;
    }

    /**
     * Apply the state transition (guarded by the lock).
     *
     * @param Order $order
     * @param array $paymentData
     * @return void
     */
    protected function updateOrderState(Order $order, $paymentData)
    {
        $status = $paymentData['status'];
        $payment = $order->getPayment();

        switch ($status) {
            case 'paid':
                if ($order->getState() === Order::STATE_PENDING_PAYMENT
                    || $order->getState() === Order::STATE_NEW
                ) {
                    $order->setState(Order::STATE_PROCESSING);
                    $order->setStatus(Order::STATE_PROCESSING);
                    $order->addStatusHistoryComment(
                        __('CHIP payment received. Purchase ID: %1', $paymentData['id'])
                    );
                    $order->save();
                }
                break;

            case 'cancelled':
            case 'canceled':
            case 'expired':
            case 'failed':
            case 'error':
            case 'rejected':
                if ($order->getState() === Order::STATE_PENDING_PAYMENT
                    || $order->getState() === Order::STATE_NEW
                ) {
                    $order->setState(Order::STATE_CANCELED);
                    $order->setStatus(Order::STATE_CANCELED);
                    $order->addStatusHistoryComment(
                        __('CHIP payment %1. Purchase ID: %2', $status, $paymentData['id'])
                    );
                    $order->save();
                }
                break;

            case 'refunded':
                if ($order->getState() === Order::STATE_PROCESSING
                    || $order->getState() === Order::STATE_COMPLETE
                ) {
                    $order->setState(Order::STATE_CLOSED);
                    $order->setStatus(Order::STATE_CLOSED);
                    $order->addStatusHistoryComment(
                        __('CHIP payment refunded. Purchase ID: %1', $paymentData['id'])
                    );
                    $order->save();
                }
                break;
        }
    }
}
