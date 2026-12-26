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
        public $payment;
        public $id = 1;
        public $incrementId = '1000001';
        public $grandTotal = 100.0;
        public $orderCurrency = 'MYR';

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

        public function load($identifier)
        {
            return isset($this->entries[$identifier]) ? $this->entries[$identifier] : false;
        }

        public function save($data, $identifier, $tags = array(), $lifeTime = null)
        {
            $this->saves++;
            $this->entries[$identifier] = $data;
            return true;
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

    if ($failures > 0) {
        echo "\n" . $failures . " test(s) FAILED\n";
        exit(1);
    }

    echo "\nAll security regression tests passed\n";
}
