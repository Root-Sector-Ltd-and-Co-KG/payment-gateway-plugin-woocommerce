<?php

declare(strict_types=1);
require dirname(__DIR__) . '/scripts/phpstan-class.php';

$declaration = <<<'CODE'
class WooCommerce_Payment_Gateway_App extends WC_Payment_Gateway {
    public function example($value) {
        // A closing } in a comment must not end the class.
        return "{$value}}";
    }
    public function followingMethod() {
        return '{later}';
    }
}
CODE;
$wrapped = '<?php function init() { ' . $declaration . ' }';
if (paymentGatewayClassDeclaration($wrapped) !== "<?php\n" . $declaration . "\n") {
    throw new RuntimeException('Conditional class discovery changed the source.');
}
foreach (array('<?php class Other {}', $wrapped . ' ' . $declaration) as $invalid) {
    try {
        paymentGatewayClassDeclaration($invalid);
    } catch (RuntimeException $expected) {
        continue;
    }
    throw new RuntimeException('Absent or ambiguous gateway class was accepted.');
}
$plugin = file_get_contents(dirname(__DIR__) . '/woocommerce-payment-gateway-app.php');
$extracted = paymentGatewayClassDeclaration($plugin);
if (!str_contains($plugin, substr($extracted, 6, -1)) || !str_contains($extracted, 'public function process_payment')) {
    throw new RuntimeException('The actual payment gateway class was not preserved.');
}
echo "Conditional class discovery preserves the actual source: PASS\n";
