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
     * The order total was sent to CHIP as total_override. Accept either
     * total_override or the calculated total when present; skip the check
     * only when the response does not carry enough purchase detail.
     *
     * @param Order $order
     * @param array $paymentData
     * @return bool
     */
    public function paymentMatchesOrderAmount(Order $order, $paymentData)
    {
        if (!is_array($paymentData)
            || !isset($paymentData['purchase'])
            || !is_array($paymentData['purchase'])
        ) {
            return true;
        }

        $purchase = $paymentData['purchase'];
        $currency = isset($purchase['currency']) && is_scalar($purchase['currency'])
            ? (string) $purchase['currency']
            : '';
        $candidates = array();

        foreach (array('total_override', 'total') as $field) {
            if (isset($purchase[$field]) && is_numeric($purchase[$field])) {
                $candidates[] = (int) $purchase[$field];
            }
        }

        if (empty($candidates) || $currency === '') {
            return true;
        }

        $orderTotal = (int) round((float) $order->getGrandTotal() * 100);
        $orderCurrency = (string) $order->getOrderCurrencyCode();

        return in_array($orderTotal, $candidates, true)
            && strtoupper($currency) === strtoupper($orderCurrency);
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
