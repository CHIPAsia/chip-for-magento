<?php
/**
 * Security regression tests for the CHIP Magento module.
 * Run: php tests/security.php
 */

namespace Magento\Payment\Model\Method {
    class AbstractMethod
    {
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        const SCOPE_STORE = 'store';
    }
}

namespace Magento\Sales\Model {
    class Order
    {
        const STATE_NEW = 'new';
        const STATE_PENDING_PAYMENT = 'pending_payment';
        const STATE_PROCESSING = 'processing';
        const STATE_CANCELED = 'canceled';
        const STATE_COMPLETE = 'complete';
        const STATE_CLOSED = 'closed';

        public $payment;
        public $id = 1;
        public $incrementId = '1000001';
        public $grandTotal = 100.0;
        public $orderCurrency = 'MYR';
        public $state = self::STATE_PENDING_PAYMENT;
        public $status = self::STATE_PENDING_PAYMENT;
        public $saveCount = 0;
        public $historyComments = array();

        public function getId()
        {
            return $this->id;
        }

        public function getPayment()
        {
            return $this->payment;
        }

        public function getIncrementId()
        {
            return $this->incrementId;
        }

        public function getGrandTotal()
        {
            return $this->grandTotal;
        }

        public function getOrderCurrencyCode()
        {
            return $this->orderCurrency;
        }

        public function getState()
        {
            return $this->state;
        }

        public function setState($state)
        {
            $this->state = $state;
            return $this;
        }

        public function getStatus()
        {
            return $this->status;
        }

        public function setStatus($status)
        {
            $this->status = $status;
            return $this;
        }

        public function addStatusHistoryComment($comment)
        {
            $this->historyComments[] = (string) $comment;
            return $this;
        }

        public function save()
        {
            $this->saveCount++;
            return $this;
        }
    }

    class OrderFactory
    {
        public $order;
        public $events = null;
        public $createCalls = 0;
        public $loadedIds = array();

        public function create()
        {
            $this->createCalls++;
            return $this;
        }

        public function load($id, $field = null)
        {
            if ($this->events !== null) {
                $this->events->events[] = 'load';
            }
            $this->loadedIds[] = $id;
            return $this->order;
        }
    }
}

namespace Magento\Framework\App {
    class ResourceConnection
    {
        public $connection;

        public function getConnection()
        {
            return $this->connection;
        }
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        public function warning($message, array $context = array());

        public function error($message, array $context = array());
    }
}

namespace {
    require_once __DIR__ . '/../Model/Api.php';
    require_once __DIR__ . '/../Model/Chip.php';
    require_once __DIR__ . '/../Model/OrderUpdater.php';
    require_once __DIR__ . '/../Model/SignatureVerifier.php';

    class Chip_Security_Test_Payment
    {
        private $method;
        private $information;

        public function __construct($method, $information = array())
        {
            $this->method = $method;
            $this->information = $information;
        }

        public function getMethod()
        {
            return $this->method;
        }

        public function getAdditionalInformation($key = null)
        {
            if ($key === null) {
                return $this->information;
            }

            return isset($this->information[$key]) ? $this->information[$key] : null;
        }
    }

    class Chip_Security_Test_Config
    {
        public $values = array();

        public function getValue($path, $scope = null, $store = null)
        {
            return isset($this->values[$path]) ? $this->values[$path] : null;
        }
    }

    class Chip_Security_Test_Api
    {
        public $calls = 0;
        public $publicKey = '';

        public function setCredentials($secretKey, $brandId)
        {
        }

        public function getPublicKey()
        {
            $this->calls++;
            return $this->publicKey;
        }
    }

    class Chip_Security_Test_Encryptor
    {
        public function decrypt($value)
        {
            return $value;
        }
    }

    class Chip_Security_Test_Cache
    {
        public $entries = array();
        public $saves = 0;
        public $lifeTimes = array();

        public function load($identifier)
        {
            return isset($this->entries[$identifier]) ? $this->entries[$identifier] : false;
        }

        public function save($data, $identifier, $tags = array(), $lifeTime = null)
        {
            $this->saves++;
            $this->entries[$identifier] = $data;
            $this->lifeTimes[] = $lifeTime;
            return true;
        }
    }

    class Chip_Security_Test_EventLog
    {
        public $events = array();
    }

    class Chip_Security_Test_DbConnection
    {
        public $events;
        public $lockResult = true;

        public function fetchOne($sql, $bind = array())
        {
            if (stripos($sql, 'GET_LOCK') !== false) {
                $this->events->events[] = 'lock';
                return $this->lockResult ? 1 : 0;
            }
            return null;
        }

        public function query($sql, $bind = array())
        {
            if (stripos($sql, 'RELEASE_LOCK') !== false) {
                $this->events->events[] = 'release';
            }
            return true;
        }
    }

    class Chip_Security_Test_Logger implements \Psr\Log\LoggerInterface
    {
        public $warnings = array();
        public $errors = array();

        public function warning($message, array $context = array())
        {
            $this->warnings[] = (string) $message;
        }

        public function error($message, array $context = array())
        {
            $this->errors[] = (string) $message;
        }
    }

    if (!function_exists('__')) {
        function __($text)
        {
            return $text;
        }
    }

    function chip_security_set_property($object, $property, $value)
    {
        $reflection = new \ReflectionProperty(get_class($object), $property);
        $reflection->setAccessible(true);
        $reflection->setValue($object, $value);
    }

    $failures = 0;

    function chip_security_check($condition, $name)
    {
        global $failures;

        if ($condition) {
            echo "PASS: " . $name . "\n";
        } else {
            echo "FAIL: " . $name . "\n";
            $failures++;
        }
    }

    // API response redaction: escaped quotes, nested client PII and token.
    $apiReflection = new \ReflectionClass('CHIPAsia\\ChipPaymentGateway\\Model\\Api');
    $api = $apiReflection->newInstanceWithoutConstructor();
    $redact = $apiReflection->getMethod('redactSensitive');
    $redact->setAccessible(true);

    $json = '{"cardholder_name":"Jane \"JJ\" O\'Connor","masked_pan":"411111******1111",'
        . '"recurring_token":"tok_abc","email":"jane@example.com","phone":"60123",'
        . '"client":{"full_name":"Jane Doe","street_address":"1 Main Street",'
        . '"city":"Kuala Lumpur","zip_code":"50000"},"amount":100}';
    $redacted = $redact->invoke($api, $json);

    chip_security_check(strpos($redacted, 'JJ') === false, 'redacts cardholder name with escaped quotes');
    chip_security_check(strpos($redacted, 'O\'Connor') === false, 'redacts apostrophe cardholder name');
    chip_security_check(strpos($redacted, '411111******1111') === false, 'redacts masked PAN');
    chip_security_check(strpos($redacted, 'tok_abc') === false, 'redacts recurring token');
    chip_security_check(strpos($redacted, 'jane@example.com') === false, 'redacts client email');
    chip_security_check(strpos($redacted, '60123') === false, 'redacts client phone');
    chip_security_check(strpos($redacted, 'Jane Doe') === false, 'redacts client full name');
    chip_security_check(strpos($redacted, '1 Main Street') === false, 'redacts client street address');
    chip_security_check(strpos($redacted, 'Kuala Lumpur') === false, 'redacts client city');
    chip_security_check(strpos($redacted, '50000') === false, 'redacts client postcode');
    chip_security_check(strpos($redacted, '"amount":100') !== false, 'keeps non-sensitive response fields');

    $broken = '{"cardholder_name":"Jane \"JJ\" Doe","amount":100';
    $brokenRedacted = $redact->invoke($api, $broken);
    chip_security_check(strpos($brokenRedacted, 'JJ') === false, 'redacts truncated JSON with escaped quotes');
    chip_security_check(strpos($brokenRedacted, '"amount":100') !== false, 'keeps fields after truncated JSON');

    $printR = "[cardholder_name] => Jane Doe\n[recurring_token] => tok_abc\n[amount] => 100";
    $printRedacted = $redact->invoke($api, $printR);
    chip_security_check(strpos($printRedacted, 'Jane Doe') === false, 'redacts print_r cardholder name');
    chip_security_check(strpos($printRedacted, 'tok_abc') === false, 'redacts print_r recurring token');
    chip_security_check(strpos($printRedacted, '[amount] => 100') !== false, 'keeps print_r non-sensitive fields');

    $unterminatedToken = '{"recurring_token":"tok_secret_value';
    $unterminatedTokenRedacted = $redact->invoke($api, $unterminatedToken);
    chip_security_check(
        strpos($unterminatedTokenRedacted, 'tok_secret_value') === false,
        'redacts unterminated recurring token through end of input'
    );

    $unterminatedEmail = '{"client":{"email":"jane@example.com';
    $unterminatedEmailRedacted = $redact->invoke($api, $unterminatedEmail);
    chip_security_check(
        strpos($unterminatedEmailRedacted, 'jane@example.com') === false,
        'redacts unterminated client email through end of input'
    );

    $arrayEmail = '{"email":["jane@example.com"],"amount":1';
    $arrayEmailRedacted = $redact->invoke($api, $arrayEmail);
    chip_security_check(
        strpos($arrayEmailRedacted, 'jane@example.com') === false,
        'redacts sensitive array values in truncated JSON'
    );
    chip_security_check(
        strpos($arrayEmailRedacted, '"amount":1') !== false,
        'keeps non-sensitive fields after redacted sensitive array'
    );

    $objectEmail = '{"email":{"primary":"jane@example.com"},"amount":1';
    $objectEmailRedacted = $redact->invoke($api, $objectEmail);
    chip_security_check(
        strpos($objectEmailRedacted, 'jane@example.com') === false,
        'redacts sensitive object values in truncated JSON'
    );

    $contactFields = '{"cc":"copy@example.com","bcc":["blind@example.com"],'
        . '"legal_name":"Jane Legal","amount":1}';
    $contactRedacted = $redact->invoke($api, $contactFields);
    chip_security_check(
        strpos($contactRedacted, 'copy@example.com') === false
            && strpos($contactRedacted, 'blind@example.com') === false
            && strpos($contactRedacted, 'Jane Legal') === false,
        'redacts cc, bcc and legal_name fields'
    );

    // Callback binding and amount checks.
    $updaterReflection = new \ReflectionClass('CHIPAsia\\ChipPaymentGateway\\Model\\OrderUpdater');
    $updater = $updaterReflection->newInstanceWithoutConstructor();
    $order = new \Magento\Sales\Model\Order();
    $order->payment = new Chip_Security_Test_Payment(
        'chip',
        array('chip_purchase_id' => 'purchase-1')
    );

    chip_security_check(
        $updater->isPaymentBoundToOrder($order, array('id' => 'purchase-1')),
        'accepts the purchase stored on the order'
    );
    chip_security_check(
        !$updater->isPaymentBoundToOrder($order, array('id' => 'purchase-2')),
        'rejects another purchase for the same order'
    );
    chip_security_check(
        !$updater->isPaymentBoundToOrder($order, array()),
        'rejects a payload without a purchase id'
    );

    $order->payment = new Chip_Security_Test_Payment(
        'chip_vault',
        array('chip_purchase_id' => 'purchase-1')
    );
    chip_security_check(
        $updater->isPaymentBoundToOrder($order, array('id' => 'purchase-1')),
        'accepts a saved-card order purchase'
    );

    $order->payment = new Chip_Security_Test_Payment(
        'checkmo',
        array('chip_purchase_id' => 'purchase-1')
    );
    chip_security_check(
        !$updater->isPaymentBoundToOrder($order, array('id' => 'purchase-1')),
        'rejects a non-CHIP payment method'
    );

    $order->payment = new Chip_Security_Test_Payment('chip', array());
    chip_security_check(
        !$updater->isPaymentBoundToOrder($order, array('id' => 'purchase-1')),
        'rejects an order with no stored purchase id'
    );

    $order->grandTotal = 100.0;
    $order->orderCurrency = 'MYR';
    chip_security_check(
        $updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 10000, 'currency' => 'MYR'))
        ),
        'accepts a matching paid total and currency'
    );
    chip_security_check(
        $updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total' => 10000, 'currency' => 'myr'))
        ),
        'accepts a matching calculated total and case-insensitive currency'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 9000, 'currency' => 'MYR'))
        ),
        'rejects a lower paid total'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 10000, 'currency' => 'USD'))
        ),
        'rejects a different paid currency'
    );
    chip_security_check(
        $updater->paymentMatchesOrderAmount($order, array()),
        'skips amount comparison when no purchase details are present'
    );
    chip_security_check(
        $updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => '10000', 'currency' => 'MYR'))
        ),
        'accepts an integer string paid amount'
    );
    chip_security_check(
        $updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => null, 'total' => 10000, 'currency' => 'MYR'))
        ),
        'falls back to calculated total when total_override is null'
    );
    chip_security_check(
        $updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 10000, 'total' => 9000, 'currency' => 'MYR'))
        ),
        'uses total_override instead of calculated total when override is present'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 9000, 'total' => 10000, 'currency' => 'MYR'))
        ),
        'rejects lower total_override even when calculated total matches'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 10000.9, 'currency' => 'MYR'))
        ),
        'rejects a fractional paid amount'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => '10000.9', 'currency' => 'MYR'))
        ),
        'rejects a fractional string paid amount'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 'not-a-number', 'currency' => 'MYR'))
        ),
        'rejects a non-numeric paid amount'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 9000))
        ),
        'rejects a present purchase without currency'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 10000, 'currency' => ''))
        ),
        'rejects a present purchase with empty currency'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('total_override' => 'not-a-number', 'currency' => 'USD'))
        ),
        'rejects a non-numeric amount with mismatched currency'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array('currency' => 'MYR'))
        ),
        'rejects a present purchase without an amount'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => array())
        ),
        'rejects an empty purchase object'
    );
    chip_security_check(
        !$updater->paymentMatchesOrderAmount(
            $order,
            array('purchase' => 'invalid')
        ),
        'rejects a non-array purchase value'
    );

    // Behavioral OrderUpdater::update(): reload after lock, no duplicate transition.
    $makeUpdater = function ($lockedOrder) {
        $log = new Chip_Security_Test_EventLog();
        $connection = new Chip_Security_Test_DbConnection();
        $connection->events = $log;

        $resource = new \Magento\Framework\App\ResourceConnection();
        $resource->connection = $connection;

        $factory = new \Magento\Sales\Model\OrderFactory();
        $factory->order = $lockedOrder;
        $factory->events = $log;

        $logger = new Chip_Security_Test_Logger();

        $instance = new \CHIPAsia\ChipPaymentGateway\Model\OrderUpdater(
            $factory,
            $resource,
            $logger
        );

        return array($instance, $factory, $log, $logger);
    };

    $paidPayload = array(
        'id' => 'purchase-1',
        'status' => 'paid',
        'purchase' => array('total_override' => 10000, 'currency' => 'MYR'),
    );

    $lockedOrder = new \Magento\Sales\Model\Order();
    $lockedOrder->id = 77;
    $lockedOrder->payment = new Chip_Security_Test_Payment(
        'chip',
        array('chip_purchase_id' => 'purchase-1')
    );
    $lockedOrder->state = \Magento\Sales\Model\Order::STATE_PROCESSING;
    $lockedOrder->status = \Magento\Sales\Model\Order::STATE_PROCESSING;

    $staleOrder = new \Magento\Sales\Model\Order();
    $staleOrder->id = 77;
    $staleOrder->payment = new Chip_Security_Test_Payment(
        'chip',
        array('chip_purchase_id' => 'purchase-1')
    );
    $staleOrder->state = \Magento\Sales\Model\Order::STATE_PENDING_PAYMENT;
    $staleOrder->status = \Magento\Sales\Model\Order::STATE_PENDING_PAYMENT;

    list($realUpdater, $factory, $eventLog, $logger) = $makeUpdater($lockedOrder);
    $realUpdater->update($staleOrder, $paidPayload);

    chip_security_check(
        $eventLog->events === array('lock', 'load', 'release'),
        'reloads the order after the lock is acquired'
    );
    chip_security_check(
        $factory->loadedIds === array(77),
        'loads the persisted order inside the lock'
    );
    chip_security_check(
        $lockedOrder->saveCount === 0
            && $staleOrder->saveCount === 0
            && $staleOrder->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING,
        'stale caller object cannot duplicate a completed transition'
    );

    // Fresh order still transitions once after reload.
    $pendingOrder = new \Magento\Sales\Model\Order();
    $pendingOrder->id = 78;
    $pendingOrder->payment = new Chip_Security_Test_Payment(
        'chip',
        array('chip_purchase_id' => 'purchase-1')
    );

    $callerOrder = new \Magento\Sales\Model\Order();
    $callerOrder->id = 78;
    $callerOrder->payment = new Chip_Security_Test_Payment(
        'chip',
        array('chip_purchase_id' => 'purchase-1')
    );

    list($realUpdater2, $factory2, $eventLog2, $logger2) = $makeUpdater($pendingOrder);
    $realUpdater2->update($callerOrder, $paidPayload);

    chip_security_check(
        $eventLog2->events === array('lock', 'load', 'release')
            && $pendingOrder->saveCount === 1
            && $pendingOrder->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING
            && $callerOrder->saveCount === 0
            && $callerOrder->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING,
        'transitions a pending order once on the reloaded object'
    );

    // Webhook public key is fetched once and reused from the Magento cache.
    $verifierReflection = new \ReflectionClass('CHIPAsia\\ChipPaymentGateway\\Model\\SignatureVerifier');
    $getPublicKey = $verifierReflection->getMethod('getPublicKey');
    $getPublicKey->setAccessible(true);

    $publicKey = "-----BEGIN PUBLIC KEY-----\nTEST\n-----END PUBLIC KEY-----";
    $config = new Chip_Security_Test_Config();
    $config->values = array(
        'payment/chip/secret_key' => 'test-secret-key',
        'payment/chip/brand_id' => 'brand-test',
    );
    $apiStub = new Chip_Security_Test_Api();
    $apiStub->publicKey = $publicKey;
    $cache = new Chip_Security_Test_Cache();

    $verifier = $verifierReflection->newInstanceWithoutConstructor();
    chip_security_set_property($verifier, 'scopeConfig', $config);
    chip_security_set_property($verifier, 'api', $apiStub);
    chip_security_set_property($verifier, 'encryptor', new Chip_Security_Test_Encryptor());
    chip_security_set_property($verifier, 'cache', $cache);
    chip_security_set_property($verifier, 'cachedPublicKey', null);

    chip_security_check(
        $getPublicKey->invoke($verifier) === $publicKey && $apiStub->calls === 1 && $cache->saves === 1,
        'fetches and caches the gateway public key'
    );
    chip_security_check(
        $cache->lifeTimes === array(300)
            && \CHIPAsia\ChipPaymentGateway\Model\SignatureVerifier::CACHE_LIFETIME === 300,
        'caches the gateway public key for 300 seconds'
    );

    $secondVerifier = $verifierReflection->newInstanceWithoutConstructor();
    chip_security_set_property($secondVerifier, 'scopeConfig', $config);
    chip_security_set_property($secondVerifier, 'api', $apiStub);
    chip_security_set_property($secondVerifier, 'encryptor', new Chip_Security_Test_Encryptor());
    chip_security_set_property($secondVerifier, 'cache', $cache);
    chip_security_set_property($secondVerifier, 'cachedPublicKey', null);

    chip_security_check(
        $getPublicKey->invoke($secondVerifier) === $publicKey && $apiStub->calls === 1,
        'reuses the cached public key without another API call'
    );

    // Failed or empty public-key responses must not be cached.
    foreach (array(null, '', 'not-a-public-key') as $badKey) {
        $badApi = new Chip_Security_Test_Api();
        $badApi->publicKey = $badKey;
        $badCache = new Chip_Security_Test_Cache();

        $badVerifier = $verifierReflection->newInstanceWithoutConstructor();
        chip_security_set_property($badVerifier, 'scopeConfig', $config);
        chip_security_set_property($badVerifier, 'api', $badApi);
        chip_security_set_property($badVerifier, 'encryptor', new Chip_Security_Test_Encryptor());
        chip_security_set_property($badVerifier, 'cache', $badCache);
        chip_security_set_property($badVerifier, 'cachedPublicKey', null);

        $resultKey = $getPublicKey->invoke($badVerifier);
        chip_security_check(
            $resultKey === $badKey && $badCache->saves === 0 && empty($badCache->entries),
            'does not cache a failed/empty public key response ('
                . (is_string($badKey) ? var_export($badKey, true) : 'null') . ')'
        );
    }

    if ($failures > 0) {
        echo "\n" . $failures . " test(s) FAILED\n";
        exit(1);
    }

    echo "\nAll security regression tests passed\n";
}
