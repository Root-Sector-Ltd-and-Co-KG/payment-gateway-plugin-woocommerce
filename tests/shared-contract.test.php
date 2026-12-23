<?php

declare(strict_types=1);

$target = $argv[1] ?? dirname(__DIR__) . '/woocommerce-payment-gateway-app.php';
$kind = $argv[2] ?? 'woocommerce';
if (!in_array($kind, array('woocommerce', 'amember'), true)) {
    throw new InvalidArgumentException('Unknown plugin kind.');
}
if ($kind === 'woocommerce') {
    define('ABSPATH', __DIR__);
    function add_action(): void {}
    function __($text, $domain = '') { return $text; }
    $amounts = 'WC_Payment_Gateway_App_Checkout_Amounts';
    $errors = 'Payment_Gateway_App_Api_Error_Context';
    $message = 'customer_message';
    $log = 'log_context';
    $field = static fn ($value) => strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $value));
} else {
    class Am_Paysystem_Abstract { public const STATUS_PRODUCTION = 1; public const REPORTS_NOT_RECURRING = 0; }
    class Am_Paysystem_Transaction_Incoming_Thanks {}
    class Am_Paysystem_Transaction_Incoming {}
    $amounts = 'PaymentGatewayAppCheckoutAmounts';
    $errors = 'PaymentGatewayAppApiErrorContext';
    $message = 'customerMessage';
    $log = 'logContext';
    $field = static fn ($value) => $value;
}
require $target;

function sharedSame($expected, $actual, string $reason): void
{
    if ($expected !== $actual) { throw new RuntimeException($reason); }
}
function sharedReject(callable $run, string $reason): void
{
    try { $run(); } catch (InvalidArgumentException $expected) { return; }
    throw new RuntimeException($reason);
}

$vector = json_decode(file_get_contents(__DIR__ . '/fixtures/minor-units.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($vector['exceptions'] + array('EUR' => $vector['defaultDigits'], 'USD' => $vector['defaultDigits']) as $currency => $digits) {
    sharedSame(10 ** $digits, $amounts::minorUnits('1', $currency), 'Gateway currency exponent differs.');
}
foreach ($vector['samples'] as $sample) {
    sharedSame($sample['minorUnits'], $amounts::minorUnits($sample['plain'], $sample['currency']), 'Gateway minor-unit sample differs.');
}
foreach (array('JPY' => array('1250',1250), 'EUR' => array('12.50',1250), 'KWD' => array('1.250',1250)) as $currency => [$price,$total]) {
    $free = array('description'=>'Free sample','quantity'=>2,'values'=>array('0'),'itemType'=>'digital_service');
    $paid = array('description'=>'Membership','quantity'=>1,'values'=>array($price),'itemType'=>'digital_service');
    $optional = array('description'=>'Fee','quantity'=>1,'values'=>array('0'),'itemType'=>'fee','omitIfZero'=>true);
    $items = $amounts::buildItems(array($free,$paid,$optional),$total,$currency);
    sharedSame(array(
        array('description'=>'Free sample','quantity'=>2,'unitPrice'=>0,'itemType'=>'digital_service'),
        array('description'=>'Membership','quantity'=>1,'unitPrice'=>$total,'itemType'=>'digital_service'),
    ),$items,'Mixed checkout must preserve free products and omit optional zero fees.');
    sharedSame(true,$amounts::hasFreeProducts(array('items'=>$items)),'Free product detection differs.');
    sharedSame(array($items[0]),$amounts::buildItems(array($free),0,$currency),'Free cart representation differs.');
    sharedReject(static fn () => $amounts::buildItems(array($free,$paid),$total+1,$currency),'A mismatched declared total was accepted.');
}
$lines = array(
    array('description'=>'First','quantity'=>1,'values'=>array('0.005'),'itemType'=>'fee','omitIfZero'=>true),
    array('description'=>'Second','quantity'=>1,'values'=>array('0.005'),'itemType'=>'fee','omitIfZero'=>true),
);
sharedSame(array(array('description'=>'Second','quantity'=>1,'unitPrice'=>1,'itemType'=>'fee')),$amounts::buildItems($lines,1,'EUR'),'Decimal reconciliation differs.');
$items = array();
$amounts::appendLine($items,'Split',3,100,'goods');
sharedSame(array(
    array('description'=>'Split','quantity'=>2,'unitPrice'=>33,'itemType'=>'goods'),
    array('description'=>'Split','quantity'=>1,'unitPrice'=>34,'itemType'=>'goods'),
),$items,'Integer allocation differs.');
foreach (array('1e2','nan',' 1','1,50',null,array(),INF) as $invalid) {
    sharedReject(static fn () => $amounts::minorUnits($invalid,'EUR'),'Invalid decimal was accepted.');
}
sharedReject(static fn () => $amounts::minorUnits('1','EU'),'Invalid currency was accepted.');
sharedReject(static fn () => $amounts::minorUnits((string)PHP_INT_MAX . '0','JPY'),'Overflow was accepted.');
sharedSame('Payment cannot be started because the order total is below the gateway minimum of 0.50 EUR. Please contact support.',$amounts::customerAmountError(new InvalidArgumentException('Checkout amount is below the minimum.'),'EUR'),'Minimum amount guidance differs.');

$body = array('error'=>array('code'=>'CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD','requestID'=>'request:123','transactionId'=>'transaction-123','customerRiskHold'=>array('reason'=>'accepted_dispute','action'=>'block_all'),'amount'=>1250,'currency'=>'EUR','message'=>'private@example.invalid','authorization'=>'never-display'));
foreach (array($body,json_encode($body,JSON_THROW_ON_ERROR)) as $input) {
    $context = $errors::parse($input,409);
    sharedSame(409,$context[$field('httpStatus')],'HTTP status mapping differs.');
    sharedSame('request:123',$context[$field('requestId')],'Nested request identifier differs.');
    sharedSame('transaction-123',$context[$field('transactionId')],'Nested transaction identifier differs.');
    sharedSame('accepted_dispute',$context[$field('customerRiskReason')],'Risk reason differs.');
    $text = $errors::$message($context,'Fallback');
    sharedSame('Payment cannot be started because this customer account is under merchant review. Please contact support. Request ID: request:123',$text,'Customer-safe message differs.');
    $safe = json_encode($errors::$log($context),JSON_THROW_ON_ERROR);
    sharedSame(false,str_contains($safe,'private@example.invalid')||str_contains($safe,'never-display'),'Raw error data leaked.');
}
$bad = $errors::parse(array('requestId'=>"request\r\nInjected",'allowedProviderTypes'=>array('wire','wire',array(),str_repeat('x',65))));
sharedSame('',$bad[$field('requestId')],'Control characters were accepted.');
sharedSame(array('wire'),$bad[$field('allowedProviderTypes')],'Provider filtering differs.');
foreach (array('{invalid','"scalar"',array()) as $input) {
    sharedSame('',$errors::parse($input)[$field('code')],'Invalid response created a typed context.');
}
echo "Shared money and safe error contracts passed for {$kind}\n";
