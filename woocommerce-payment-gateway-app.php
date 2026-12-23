<?php
/**
 * Plugin Name: WooCommerce Payment Gateway App
 * Plugin URI: https://payment-gateway.app
 * Description: Unified payment-gateway extension for WooCommerce — connect multiple providers through your self-hosted Payment Gateway App.
 * Version: dev
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: Root Sector Ltd. & Co. KG
 * Author URI: https://root-sector.com
 * WC requires at least: 9.2
 * WC tested up to: 11.4.1
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */
defined('ABSPATH') || exit;
require_once __DIR__ . '/includes/class-payment-gateway-app-api-error-context.php';

/** Exact decimal arithmetic for the gateway's integer minor-unit wire contract. */
final class WC_Payment_Gateway_App_Checkout_Amounts
{
    // BEGIN SHARED CHECKOUT AMOUNTS
    public static function currency($currency)
    {
        $currency = strtoupper(trim((string)$currency));
        if (!preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new InvalidArgumentException('Invalid checkout currency.');
        }
        return $currency;
    }

    private static function digits($currency)
    {
        // Match the gateway's packages/lib-common/money/amount.go and
        // its exported test vector in packages/lib-common/money/testdata/minor-units.json.
        $currency = self::currency($currency);
        if (in_array($currency, array('BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'), true)) { return 0; }
        if (in_array($currency, array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'), true)) { return 3; }
        return in_array($currency, array('CLF', 'UYW'), true) ? 4 : 2;
    }

    private static function decimal($value, $digits)
    {
        if (!is_float($value)) { return $value; }
        // Conservative bound keeps binary spacing below one minor unit even
        // when the decimal scale falls between powers of two. Canonical decimal
        // strings remain supported up to PHP_INT_MAX.
        if (!is_finite($value) || abs($value) >= 4503599627370496.0 / (10 ** $digits)) {
            throw new InvalidArgumentException('Ambiguous checkout float amount.');
        }
        // Find the shortest decimal that round-trips to the legacy float.
        // Explicit significant digits and locale-independent H avoid both PHP
        // precision settings and the binary tail of values such as 1.005.
        for ($precision = 1; $precision <= 17; $precision++) {
            $decimal = sprintf('%.' . $precision . 'H', $value);
            if ((float)$decimal === $value) { break; }
        }
        if (stripos($decimal, 'e') === false) { return $decimal; }
        // Only internally formatted floats may use exponent notation. Strings
        // supplied by callers still pass the strict plain-decimal parser.
        list($mantissa, $exponent) = preg_split('/e/i', $decimal);
        $negative = $mantissa[0] === '-';
        $mantissa = ltrim($mantissa, '-');
        $point = strpos($mantissa, '.');
        $point = ($point === false ? strlen($mantissa) : $point) + (int)$exponent;
        $integer = str_replace('.', '', $mantissa);
        if ($point <= 0) {
            $decimal = '0.' . str_repeat('0', -$point) . $integer;
        } elseif ($point >= strlen($integer)) {
            $decimal = $integer . str_repeat('0', $point - strlen($integer));
        } else {
            $decimal = substr($integer, 0, $point) . '.' . substr($integer, $point);
        }
        return ($negative ? '-' : '') . $decimal;
    }

    public static function minorUnits($value, $currency)
    {
        return self::sumMinorUnits(array($value), $currency);
    }

    public static function sumMinorUnits(array $values, $currency, $rounding = 'nearest')
    {
        $digits = self::digits($currency);
        $scale = $digits;
        $parts = array();
        foreach ($values as $value) {
            $value = self::decimal($value, $digits);
            if ((!is_string($value) && !is_int($value) && !is_float($value))
                || !preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', (string)$value, $part)) {
                throw new InvalidArgumentException('Invalid checkout decimal amount.');
            }
            $part[3] = isset($part[3]) ? $part[3] : '';
            $scale = max($scale, strlen($part[3]));
            $parts[] = $part;
        }
        $sum = '0';
        foreach ($parts as $part) {
            $sum = self::add($sum, $part[1] . $part[2] . str_pad($part[3], $scale, '0'));
        }
        $negative = $sum[0] === '-';
        $absolute = str_pad(ltrim($sum, '-'), $scale + 1, '0', STR_PAD_LEFT);
        $cut = strlen($absolute) - $scale + $digits;
        $minor = substr($absolute, 0, $cut);
        // Round once after summing decimal components, half away from zero.
        $fraction = substr($absolute, $cut);
        $hasFraction = trim($fraction, '0') !== '';
        if (($rounding === 'nearest' && $fraction !== '' && $fraction[0] >= '5')
            || ($hasFraction && (($rounding === 'floor' && $negative) || ($rounding === 'ceil' && !$negative)))) {
            $minor = self::add($minor, '1');
        }
        $minor = ltrim($minor, '0');
        $minor = $minor === '' ? '0' : $minor;
        $limit = (string)PHP_INT_MAX;
        if (strlen($minor) > strlen($limit) || (strlen($minor) === strlen($limit) && strcmp($minor, $limit) > 0)) {
            throw new InvalidArgumentException('Checkout amount exceeds integer range.');
        }
        return $negative ? -(int)$minor : (int)$minor;
    }

    // Signed integer-string addition avoids binary floats, including for net + tax.
    private static function add($left, $right)
    {
        $leftNegative = $left[0] === '-'; $rightNegative = $right[0] === '-';
        $left = ltrim(ltrim($left, '-'), '0'); $right = ltrim(ltrim($right, '-'), '0');
        $left = $left === '' ? '0' : $left; $right = $right === '' ? '0' : $right;
        $subtract = $leftNegative !== $rightNegative;
        if ($subtract) {
            $compare = strlen($left) === strlen($right) ? strcmp($left, $right) : strlen($left) - strlen($right);
            if ($compare < 0) { $swap = $left; $left = $right; $right = $swap; $leftNegative = $rightNegative; }
        }
        $result = ''; $carry = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0; $i--, $j--) {
            $a = $i >= 0 ? (int)$left[$i] : 0; $b = $j >= 0 ? (int)$right[$j] : 0;
            if (!$subtract) {
                $digit = $a + $b + $carry; $carry = intdiv($digit, 10); $digit %= 10;
            } else {
                $digit = $a - $b - $carry; $carry = $digit < 0 ? 1 : 0;
                if ($digit < 0) { $digit += 10; }
            }
            $result = $digit . $result;
        }
        if ($carry && !$subtract) { $result = $carry . $result; }
        $result = ltrim($result, '0');
        return $result === '' ? '0' : ($leftNegative ? '-' : '') . $result;
    }

    public static function appendLine(array &$items, $description, $quantity, $amount, $type, $freeProduct = false)
    {
        if (!preg_match('/\A[1-9][0-9]*\z/', (string)$quantity)
            || strlen((string)$quantity) > strlen((string)PHP_INT_MAX)
            || (strlen((string)$quantity) === strlen((string)PHP_INT_MAX) && strcmp((string)$quantity, (string)PHP_INT_MAX) > 0)) {
            throw new InvalidArgumentException('Invalid checkout item quantity.');
        }
        $quantity = (int)$quantity;
        $unit = intdiv($amount, $quantity);
        $remainder = abs($amount % $quantity);
        // Free products are explicit zero totals. A rounded fractional price
        // or a partly paid multi-unit line must retain the existing checks.
        $freeProduct = $freeProduct && $amount === 0 && in_array($type, array('goods', 'digital_service'), true);
        if (($type === 'discount' && $unit >= 0) || ($type !== 'discount' && ($unit < 0 || ($unit === 0 && !$freeProduct)))) {
            throw new InvalidArgumentException('Checkout item cannot be represented in minor units.');
        }
        $items[] = array('description' => $description, 'quantity' => $quantity - $remainder, 'unitPrice' => $unit, 'itemType' => $type);
        if ($remainder !== 0) {
            $items[] = array('description' => $description, 'quantity' => $remainder, 'unitPrice' => $unit + ($amount < 0 ? -1 : 1), 'itemType' => $type);
        }
    }

    private static function appendAllocatedLine(array &$items, array $line, $amount, $currency)
    {
        // Only explicitly optional, single-unit checkout components may vanish
        // at zero. Free products remain in the item list with their quantities.
        if ($amount === 0 && $line['quantity'] === 1 && isset($line['omitIfZero']) && $line['omitIfZero'] === true) {
            return;
        }
        $freeProduct = $amount === 0 && in_array($line['itemType'], array('goods', 'digital_service'), true)
            && self::sumMinorUnits($line['values'], $currency, 'floor') === 0
            && self::sumMinorUnits($line['values'], $currency, 'ceil') === 0;
        self::appendLine($items, $line['description'], $line['quantity'], $amount, $line['itemType'], $freeProduct);
    }

    public static function buildItems(array $lines, $amount, $currency)
    {
        $values = array(); $rounded = array();
        foreach ($lines as $line) {
            foreach ($line['values'] as $value) { $values[] = $value; }
            $rounded[] = self::sumMinorUnits($line['values'], $currency);
        }
        // Merchants may round each line independently. Preserve already-valid
        // rounded lines when their total matches, even if raw aggregation differs.
        $needsReconciliation = self::sumMinorUnits($rounded, 'JPY') !== $amount;
        foreach ($lines as $index => $line) {
            $candidate = array();
            try {
                self::appendAllocatedLine($candidate, $line, $rounded[$index], $currency);
                continue;
            } catch (InvalidArgumentException $error) {
                if ($error->getMessage() === 'Invalid checkout item quantity.') { throw $error; }
                $needsReconciliation = true;
            }
            // A fractional line may round to zero while its ceiling is valid.
            // Start from a valid bound, then balance other fractional lines.
            $valid = false;
            foreach (array('floor', 'ceil') as $direction) {
                $alternative = self::sumMinorUnits($line['values'], $currency, $direction);
                $candidate = array();
                try {
                    self::appendAllocatedLine($candidate, $line, $alternative, $currency);
                    $rounded[$index] = $alternative;
                    $valid = true;
                    break;
                } catch (InvalidArgumentException $error) {
                    // The other bound may be representable.
                }
            }
            if (!$valid) { throw new InvalidArgumentException('Unrepresentable checkout item.'); }
        }
        // Changing rounded lines requires evidence of aggregate rounding only;
        // never hide a genuine mismatch by reallocating a product or tax amount.
        if ($needsReconciliation && self::sumMinorUnits($values, $currency) !== $amount) {
            throw new InvalidArgumentException('Checkout items do not match the declared total.');
        }
        $difference = $amount - self::sumMinorUnits($rounded, 'JPY');
        foreach ($lines as $index => $line) {
            if ($difference === 0) { break; }
            $step = $difference > 0 ? 1 : -1;
            $alternative = self::sumMinorUnits($line['values'], $currency, $step > 0 ? 'ceil' : 'floor');
            if ($alternative !== $rounded[$index]) {
                $candidate = array();
                try {
                    self::appendAllocatedLine($candidate, $line, $alternative, $currency);
                } catch (InvalidArgumentException $error) {
                    continue; // Try another fractional line; never introduce a zero-priced unit.
                }
                // Stay within this line's floor/ceiling; exact product, fee and
                // tax amounts are never adjusted to absorb someone else's drift.
                $rounded[$index] = $alternative;
                $difference -= $step;
            }
        }
        if ($difference !== 0) { throw new InvalidArgumentException('Unrepresentable checkout rounding.'); }
        $items = array();
        foreach ($lines as $index => $line) {
            self::appendAllocatedLine($items, $line, $rounded[$index], $currency);
        }
        self::validateTotal($items, $amount);
        return $items;
    }

    // END SHARED CHECKOUT AMOUNTS

    public static function customerAmountError(InvalidArgumentException $error, $currency)
    {
        switch ($error->getMessage()) {
            case 'Invalid checkout item quantity.':
                return __('Payment cannot be started because an item quantity is invalid. Please contact support.', 'woo-payment-gateway-app');
            case 'Checkout items do not match the declared total.':
                return __('Payment cannot be started because the item amounts do not match the order total. Please contact support.', 'woo-payment-gateway-app');
            case 'Checkout amount is below the minimum.':
                $minimum = number_format(50 / (10 ** self::digits($currency)), self::digits($currency), '.', '') . ' ' . $currency;
                // translators: %s is the minimum checkout amount including the currency.
                return sprintf(__('Payment cannot be started because the order total is below the gateway minimum of %s. Please contact support.', 'woo-payment-gateway-app'), $minimum);
            default:
                return __('Payment cannot be started because the item prices cannot be represented exactly in the selected currency. Please contact support.', 'woo-payment-gateway-app');
        }
    }

    // BEGIN SHARED CHECKOUT TOTALS
    public static function hasFreeProducts(array $data)
    {
        foreach (isset($data['items']) ? $data['items'] : array() as $item) {
            if ($item['unitPrice'] === 0 && in_array($item['itemType'], array('goods', 'digital_service'), true)) { return true; }
        }
        return false;
    }

    public static function validateTotal(array $items, $amount)
    {
        $totals = array();
        foreach ($items as $item) { $totals[] = $item['quantity'] * $item['unitPrice']; }
        if (self::sumMinorUnits($totals, 'JPY') !== $amount) {
            throw new InvalidArgumentException('Checkout items do not match the declared total.');
        }
    }
    // END SHARED CHECKOUT TOTALS
}

final class WC_Payment_Gateway_App_IPN_Request
{
    const SIGNATURE_TOLERANCE_SECONDS = 300;
    const MAX_DELIVERY_ID_LENGTH = 128;

    public static function verify($raw_body, array $headers, $webhook_secret, $now = null)
    {
        $raw_body = is_string($raw_body) ? $raw_body : '';
        $timestamp = isset($headers['timestamp']) ? trim((string) $headers['timestamp']) : '';
        $signature = isset($headers['signature']) ? trim((string) $headers['signature']) : '';
        $now = $now === null ? time() : (int) $now;

        if ($timestamp === '' || $signature === '') {
            return self::failure('signature_headers_missing');
        }
        if (!preg_match('/\A[0-9]+\z/', $timestamp)) {
            return self::failure('invalid_signature_timestamp');
        }
        if (abs($now - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return self::failure('signature_timestamp_outside_tolerance');
        }
        if (!preg_match('/\A[a-fA-F0-9]{64}\z/', $signature)) {
            return self::failure('invalid_signature');
        }

        $expected_signature = hash_hmac('sha256', $timestamp . '.' . $raw_body, (string) $webhook_secret);
        if (!hash_equals($expected_signature, strtolower($signature))) {
            return self::failure('invalid_signature');
        }

        $payload = json_decode($raw_body, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            return self::failure('invalid_json');
        }
        if (
            array_key_exists('sessionPublicId', $payload)
            && !WC_Payment_Gateway_App_Checkout_Attempt::valid_identifier($payload['sessionPublicId'])
        ) {
            return self::failure('invalid_session_public_id');
        }

        $version_header = isset($headers['version']) ? trim((string) $headers['version']) : '';
        if ($version_header === '') {
            if (array_key_exists('schemaVersion', $payload)) {
                return self::failure('version_mismatch');
            }
            return self::success(1, $payload);
        }
        if ($version_header === '1') {
            if (array_key_exists('schemaVersion', $payload) && (!is_int($payload['schemaVersion']) || $payload['schemaVersion'] !== 1)) {
                return self::failure('version_mismatch');
            }
            return self::success(1, $payload);
        }
        if ($version_header !== '2') {
            return self::failure('unsupported_ipn_version');
        }

        if (!isset($payload['schemaVersion']) || !is_int($payload['schemaVersion']) || $payload['schemaVersion'] !== 2) {
            return self::failure('invalid_schema_version');
        }
        if (!isset($payload['deliveryId']) || !self::valid_delivery_id($payload['deliveryId'])) {
            return self::failure('invalid_delivery_id');
        }

        $header_delivery_id = $headers['delivery_id'] ?? null;
        if (!self::valid_delivery_id($header_delivery_id)) {
            return self::failure('invalid_delivery_id');
        }
        if (!hash_equals($payload['deliveryId'], $header_delivery_id)) {
            return self::failure('delivery_id_mismatch');
        }
        if (!isset($payload['occurredAt']) || !self::valid_occurred_at($payload['occurredAt'])) {
            return self::failure('invalid_occurred_at');
        }
        if (array_key_exists('eventType', $payload)) {
            // Dedicated control message: it must never carry payment fields.
            if ($payload['eventType'] !== 'ipn.test' || count($payload) !== 4) {
                return self::failure('invalid_probe');
            }
            return self::success(2, $payload) + array('probeResponse' => array(
                'schemaVersion' => 2,
                'eventType' => 'ipn.test',
                'deliveryId' => $payload['deliveryId'],
            ));
        }
        if (!isset($payload['eventVersion']) || !is_int($payload['eventVersion']) || $payload['eventVersion'] <= 0) {
            return self::failure('invalid_event_version');
        }
        foreach (array('transactionId', 'gatewayTransactionId', 'external_reference', 'paymentStatus', 'disputeStatus', 'chargebackStatus', 'chargeback') as $legacy_alias) {
            if (array_key_exists($legacy_alias, $payload)) {
                return self::failure('legacy_alias_not_allowed');
            }
        }
        if (!self::valid_payload_identity($payload['id'] ?? null)) {
            return self::failure('invalid_transaction_id');
        }
        if (!self::valid_payload_identity($payload['externalReference'] ?? null)) {
            return self::failure('invalid_external_reference');
        }
        if (
            !isset($payload['status'])
            || !is_int($payload['status'])
            || !in_array($payload['status'], array(-2, -1, 0, 1, 2, 3, 4), true)
        ) {
            return self::failure('invalid_status');
        }

        return self::success(2, $payload);
    }

    private static function valid_delivery_id($value)
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::MAX_DELIVERY_ID_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private static function valid_payload_identity($value)
    {
        return is_string($value)
            && trim($value) !== ''
            && strlen($value) <= self::MAX_DELIVERY_ID_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private static function valid_occurred_at($value)
    {
        if (!is_string($value) || strlen($value) > 64) {
            return false;
        }
        if (!preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|[+-](\d{2}):(\d{2}))\z/',
            $value,
            $parts
        )) {
            return false;
        }

        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        $hour = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = (int) $parts[6];
        $offset_hour = isset($parts[7]) && $parts[7] !== '' ? (int) $parts[7] : 0;
        $offset_minute = isset($parts[8]) && $parts[8] !== '' ? (int) $parts[8] : 0;

        return checkdate($month, $day, $year)
            && $hour <= 23
            && $minute <= 59
            && $second <= 59
            && $offset_hour <= 23
            && $offset_minute <= 59;
    }

    private static function success($version, array $payload)
    {
        return array(
            'ok' => true,
            'version' => (int) $version,
            'payload' => $payload,
        );
    }

    private static function failure($code)
    {
        return array(
            'ok' => false,
            'code' => (string) $code,
        );
    }
}

final class WC_Payment_Gateway_App_Checkout_Attempt
{
    const META_KEY = '_payment_gateway_app_session_public_id';
    const MAX_IDENTIFIER_LENGTH = 128;

    public static function valid_identifier($value)
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= self::MAX_IDENTIFIER_LENGTH
            && preg_match('/\A[A-Za-z0-9._:-]+\z/', $value) === 1;
    }

    public static function persist_from_checkout_response($order, array $response_body)
    {
        if (!array_key_exists('sessionPublicId', $response_body)) {
            return 'omitted';
        }
        if (!self::valid_identifier($response_body['sessionPublicId'])) {
            return 'invalid';
        }
        $result = WC_Payment_Gateway_App_IPN_Order_Lock::synchronize(
            $order,
            static function ($locked_order) use ($response_body) {
                $locked_order->update_meta_data(self::META_KEY, $response_body['sessionPublicId']);
                $locked_order->save();
                return 'persisted';
            }
        );
        return $result === 'persisted' ? 'persisted' : 'unavailable';
    }

    public static function matches_signed_event($order, array $payload)
    {
        if (!array_key_exists('sessionPublicId', $payload)) {
            return true;
        }
        $event_attempt = $payload['sessionPublicId'];
        if (!self::valid_identifier($event_attempt)) {
            return false;
        }
        $current_attempt = $order->get_meta(self::META_KEY, true);
        if (!self::valid_identifier($current_attempt)) {
            return true;
        }
        return hash_equals((string) $current_attempt, (string) $event_attempt);
    }
}

final class WC_Payment_Gateway_App_IPN_V2_Processor
{
    const STATE_FORMAT_VERSION = 1;
    const MAX_RETAINED_DELIVERIES = 100;
    const ACCEPTED_SESSIONS_META_KEY = '_payment_gateway_app_ipn_v2_sessions';

    public static function meta_key($transaction_id)
    {
        return '_payment_gateway_app_ipn_v2_' . hash('sha256', (string) $transaction_id);
    }

    // Caller holds the order lock and has validated the signed payload.
    public static function has_accepted_transaction($order, $transaction_id, array $payload)
    {
        $state = self::load_state($order->get_meta(self::meta_key($transaction_id), true));
        $sessions = $order->get_meta(self::ACCEPTED_SESSIONS_META_KEY, true);
        if ($sessions !== '' && !is_array($sessions)) {
            throw new UnexpectedValueException('Invalid persisted IPN v2 sessions.');
        }
        return $state['highestEventVersion'] > 0
            || (isset($payload['sessionPublicId']) && !empty($sessions[hash('sha256', $payload['sessionPublicId'])]));
    }

    public static function process($order, $transaction_id, array $payload, $raw_body, callable $apply_effect)
    {
        $meta_key = self::meta_key($transaction_id);
        $state = self::load_state($order->get_meta($meta_key, true));
        $delivery_id = (string) $payload['deliveryId'];
        $event_version = (int) $payload['eventVersion'];
        $body_hash = hash('sha256', (string) $raw_body);
        $effect_identity = self::effect_identity($payload);
        $event_identity_key = (string) $event_version;

        if (isset($state['deliveries'][$delivery_id])) {
            $delivery = $state['deliveries'][$delivery_id];
            if (
                !isset($delivery['eventVersion'], $delivery['bodyHash'], $delivery['phase'])
                || (int) $delivery['eventVersion'] !== $event_version
                || !hash_equals((string) $delivery['bodyHash'], $body_hash)
            ) {
                return 'conflict';
            }
            if (isset($state['eventIdentities'][$event_identity_key])) {
                if (!hash_equals((string) $state['eventIdentities'][$event_identity_key], $effect_identity)) {
                    return 'conflict';
                }
            } else {
                $state['eventIdentities'][$event_identity_key] = $effect_identity;
                $state = self::trim_deliveries($state);
                self::save_state($order, $meta_key, $state);
            }
            if ($delivery['phase'] === 'applied') {
                return 'duplicate';
            }
            if ($delivery['phase'] === 'superseded') {
                return 'outdated';
            }
            if ($delivery['phase'] !== 'pending') {
                throw new UnexpectedValueException('Invalid IPN delivery phase.');
            }
            if ($event_version < $state['highestEventVersion']) {
                $state['deliveries'][$delivery_id]['phase'] = 'superseded';
                $state = self::trim_deliveries($state);
                self::save_state($order, $meta_key, $state);
                return 'outdated';
            }
        } else {
            if ($event_version < $state['highestEventVersion']) {
                return 'outdated';
            }
            if ($event_version === $state['highestEventVersion']) {
                if (!isset($state['eventIdentities'][$event_identity_key])) {
                    foreach ($state['deliveries'] as $known_delivery) {
                        if (
                            isset($known_delivery['eventVersion'], $known_delivery['phase'])
                            && $known_delivery['phase'] === 'pending'
                            && (int) $known_delivery['eventVersion'] === $event_version
                        ) {
                            return 'conflict';
                        }
                    }
                    return 'outdated';
                }
                if (!hash_equals((string) $state['eventIdentities'][$event_identity_key], $effect_identity)) {
                    return 'conflict';
                }
                $recoverable = false;
                foreach ($state['deliveries'] as &$known_delivery) {
                    if (
                        isset($known_delivery['eventVersion'], $known_delivery['phase'])
                        && $known_delivery['phase'] === 'pending'
                        && (int) $known_delivery['eventVersion'] === $event_version
                    ) {
                        $known_delivery['phase'] = 'superseded';
                        $recoverable = true;
                    }
                }
                unset($known_delivery);
                if (!$recoverable) {
                    return 'duplicate';
                }
            } else {
                foreach ($state['deliveries'] as &$known_delivery) {
                    if (
                        isset($known_delivery['eventVersion'], $known_delivery['phase'])
                        && $known_delivery['phase'] === 'pending'
                        && (int) $known_delivery['eventVersion'] < $event_version
                    ) {
                        $known_delivery['phase'] = 'superseded';
                    }
                }
                unset($known_delivery);
                $state['highestEventVersion'] = $event_version;
                $state['eventIdentities'][$event_identity_key] = $effect_identity;
            }
            $state['deliveries'][$delivery_id] = array(
                'eventVersion' => $event_version,
                'bodyHash' => $body_hash,
                'phase' => 'pending',
            );
            $state = self::trim_deliveries($state);
            self::save_state($order, $meta_key, $state);
        }

        WC_Payment_Gateway_App_IPN_Order_Attempt::apply(
            $order,
            $transaction_id,
            $payload,
            static function ($effect_order) use ($apply_effect, $payload) {
                if (isset($payload['sessionPublicId'])) {
                    $sessions = $effect_order->get_meta(self::ACCEPTED_SESSIONS_META_KEY, true);
                    if ($sessions === '') {
                        $sessions = array();
                    }
                    if (!is_array($sessions)) {
                        throw new UnexpectedValueException('Invalid persisted IPN v2 sessions.');
                    }
                    $sessions[hash('sha256', $payload['sessionPublicId'])] = true;
                    $effect_order->update_meta_data(self::ACCEPTED_SESSIONS_META_KEY, $sessions);
                    $effect_order->save();
                }
                $apply_effect($effect_order, $payload);
            }
        );

        $state = self::load_state($order->get_meta($meta_key, true));
        if (!isset($state['deliveries'][$delivery_id])) {
            throw new UnexpectedValueException('IPN delivery state disappeared during processing.');
        }
        $state['deliveries'][$delivery_id]['phase'] = 'applied';
        $state = self::trim_deliveries($state);
        self::save_state($order, $meta_key, $state);
        return 'applied';
    }

    private static function load_state($stored_state)
    {
        if ($stored_state === '' || $stored_state === null || $stored_state === false) {
            return array(
                'formatVersion' => self::STATE_FORMAT_VERSION,
                'highestEventVersion' => 0,
                'deliveries' => array(),
                'eventIdentities' => array(),
            );
        }
        if (
            !is_array($stored_state)
            || !isset($stored_state['formatVersion'], $stored_state['highestEventVersion'], $stored_state['deliveries'])
            || (int) $stored_state['formatVersion'] !== self::STATE_FORMAT_VERSION
            || !is_int($stored_state['highestEventVersion'])
            || $stored_state['highestEventVersion'] < 0
            || !is_array($stored_state['deliveries'])
        ) {
            throw new UnexpectedValueException('Invalid persisted IPN v2 state.');
        }
        if (!isset($stored_state['eventIdentities'])) {
            $stored_state['eventIdentities'] = array();
        }
        if (!is_array($stored_state['eventIdentities'])) {
            throw new UnexpectedValueException('Invalid persisted IPN v2 event identities.');
        }
        foreach ($stored_state['eventIdentities'] as $event_version => $effect_identity) {
            if (
                (int) $event_version <= 0
                || !is_string($effect_identity)
                || preg_match('/\A[a-f0-9]{64}\z/', $effect_identity) !== 1
            ) {
                throw new UnexpectedValueException('Invalid persisted IPN v2 event identity.');
            }
        }
        return $stored_state;
    }

    private static function effect_identity(array $payload)
    {
        $effect_semantics = array(
            'id' => isset($payload['id']) && is_scalar($payload['id']) ? (string) $payload['id'] : null,
            'externalReference' => isset($payload['externalReference']) && is_scalar($payload['externalReference']) ? (string) $payload['externalReference'] : null,
        );
        if (array_key_exists('sessionPublicId', $payload)) {
            $effect_semantics['sessionPublicId'] = (string) $payload['sessionPublicId'];
        }
        $effect_semantics['status'] = array_key_exists('status', $payload) ? $payload['status'] : null;
        return hash('sha256', json_encode(
            $effect_semantics,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ));
    }

    private static function save_state($order, $meta_key, array $state)
    {
        $order->update_meta_data($meta_key, $state);
        $order->save();
    }

    private static function trim_deliveries(array $state)
    {
        while (count($state['deliveries']) > self::MAX_RETAINED_DELIVERIES) {
            $removed = false;
            foreach ($state['deliveries'] as $delivery_id => $delivery) {
                if (
                    isset($delivery['phase'])
                    && in_array($delivery['phase'], array('applied', 'superseded'), true)
                ) {
                    unset($state['deliveries'][$delivery_id]);
                    $removed = true;
                    break;
                }
            }
            if (!$removed) {
                break;
            }
        }
        $retained_event_versions = array();
        foreach ($state['deliveries'] as $delivery) {
            if (isset($delivery['eventVersion'])) {
                $retained_event_versions[(string) (int) $delivery['eventVersion']] = true;
            }
        }
        foreach ($state['eventIdentities'] as $event_version => $unused_effect_identity) {
            if (!isset($retained_event_versions[(string) (int) $event_version])) {
                unset($state['eventIdentities'][$event_version]);
            }
        }
        return $state;
    }
}

// PG-242: delete this legacy adapter; retain shared order synchronization and attempt checks.
final class WC_Payment_Gateway_App_IPN_V1_Processor
{
    public static function process($order, $transaction_id, array $payload, callable $apply_effect)
    {
        if (WC_Payment_Gateway_App_IPN_V2_Processor::has_accepted_transaction($order, $transaction_id, $payload)) {
            return 'outdated';
        }
        return WC_Payment_Gateway_App_IPN_Order_Attempt::apply($order, $transaction_id, $payload, $apply_effect);
    }
}

final class WC_Payment_Gateway_App_IPN_Order_Attempt
{
    public static function apply($order, $transaction_id, $payload_or_effect, $maybe_apply_effect = null)
    {
        if (is_callable($payload_or_effect) && $maybe_apply_effect === null) {
            $payload = array();
            $apply_effect = $payload_or_effect;
        } else {
            $payload = is_array($payload_or_effect) ? $payload_or_effect : array();
            $apply_effect = $maybe_apply_effect;
        }
        if (!is_callable($apply_effect)) {
            throw new InvalidArgumentException('IPN effect callback is required.');
        }
        if (!WC_Payment_Gateway_App_Checkout_Attempt::matches_signed_event($order, $payload)) {
            return 'stale_attempt';
        }
        $active_transaction_id = trim((string) $order->get_transaction_id());
        if (
            $active_transaction_id !== ''
            && !hash_equals($active_transaction_id, (string) $transaction_id)
        ) {
            return 'stale_attempt';
        }

        $apply_effect($order);
        return 'applied';
    }
}

final class WC_Payment_Gateway_App_IPN_Order_Lock
{
    public static function name($order_id, $unused_transaction_id = '')
    {
        return 'mpg_ipn_' . hash('sha1', (string) $order_id);
    }

    public static function synchronize($order, callable $operation)
    {
        global $wpdb;
        if (
            !is_object($order)
            || !method_exists($order, 'get_id')
            || !is_object($wpdb)
            || !method_exists($wpdb, 'prepare')
            || !method_exists($wpdb, 'get_var')
        ) {
            return null;
        }

        $order_id = $order->get_id();
        $lock_name = self::name($order_id);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)) !== '1') {
            return null;
        }

        try {
            $locked_order = wc_get_order($order_id);
            if (!$locked_order) {
                return 'order_not_found';
            }
            return $operation($locked_order);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }
}

add_action('plugins_loaded', 'init_woocommerce_payment_gateway_app', 0);

function init_woocommerce_payment_gateway_app()
{
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    class WooCommerce_Payment_Gateway_App extends WC_Payment_Gateway
    {
		// Properties
        protected $api_key;
        protected $webhook_secret;
        protected $api_domain;
        protected $currency;
        protected $debug;
        protected $log;
        protected $site_id;
		
		// Constructor
        public function __construct()
        {
            $this->id = 'payment_gateway_app';
            $this->method_title = __('Payment Gateway App', 'woo-payment-gateway-app');
            $this->has_fields = false;

            $this->init_form_fields();
            $this->init_settings();

            $this->title = $this->get_option('title');
            $this->description = $this->get_option('description');
            $this->api_key = $this->get_option('api_key');
            $this->webhook_secret = $this->get_option('webhook_secret');
            $this->site_id = $this->get_option('site_id');
            $this->api_domain = rtrim($this->get_option('api_domain'), '/') . '/';
            $this->currency = get_woocommerce_currency();
            $this->debug = 'yes' === $this->get_option('debug', 'no');

            if ($this->debug) {
                $this->log = wc_get_logger();
            }

            $this->init_hooks();
        }

		// Hooks
        private function init_hooks()
        {
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
            add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
            add_action('woocommerce_api_wc_payment_gateway_app', array($this, 'webhook_response'));
            add_filter('woocommerce_thankyou_order_received_text', array($this, 'custom_thankyou_text'), 10, 2);
            add_action('woocommerce_thankyou_' . $this->id, array($this, 'add_status_check_to_thankyou'), 20);
        }

        private function format_customer_api_error($context, $fallback)
        {
            return Payment_Gateway_App_Api_Error_Context::customer_message($context, $fallback, array(
                'CHECKOUT_BLOCKED_BY_DISPUTE' => __('Payment cannot be started because an unresolved dispute is being reviewed. Please contact support.', 'woo-payment-gateway-app'),
                'CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD' => __('Payment cannot be started because this customer account is under merchant review. Please contact support.', 'woo-payment-gateway-app'),
                'CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD' => __('Only bank transfer payment methods are available for this account. Please choose an available bank transfer option or contact support.', 'woo-payment-gateway-app'),
            ));
        }

        private function get_parsed_scalar($data, $paths)
        {
            foreach ($paths as $path) {
                $value = $data;
                foreach (explode('.', $path) as $segment) {
                    if (!is_array($value) || !array_key_exists($segment, $value)) {
                        $value = null;
                        break;
                    }
                    $value = $value[$segment];
                }
                if (is_scalar($value)) {
                    return sanitize_text_field((string)$value);
                }
            }
            return '';
        }

        private function get_dispute_status($parsed_request)
        {
            foreach (array('disputeStatus', 'chargebackStatus', 'status', 'chargeback.status', 'chargeback.disputeStatus', 'chargeback.chargebackStatus') as $key) {
                $status = strtolower($this->get_parsed_scalar($parsed_request, array($key)));
                if ($this->is_supported_dispute_status($status)) {
                    return $status;
                }
            }
            return '';
        }

        private function is_supported_dispute_status($status)
        {
            return in_array($status, array('open', 'under_review', 'won', 'lost', 'accepted'), true);
        }

        private function is_chargeback_dispute_status($status)
        {
            return in_array($status, array('open', 'under_review', 'lost', 'accepted'), true);
        }

        private function get_gateway_transaction_id($parsed_request)
        {
            return $this->get_parsed_scalar($parsed_request, array('id', 'transactionId', 'chargeback.transactionId', 'chargeback.gatewayTransactionId'));
        }

        private function get_external_reference($parsed_request)
        {
            return $this->get_parsed_scalar($parsed_request, array('externalReference', 'chargeback.externalReference'));
        }

        private function get_safe_gateway_context($data, $extra = array())
        {
            return Payment_Gateway_App_Api_Error_Context::log_context(
                Payment_Gateway_App_Api_Error_Context::parse($data),
                $extra
            );
        }

        private function get_safe_checkout_request_context($payload, $extra = array())
        {
            $context = $extra;
            if (!is_array($payload)) {
                return $context;
            }

            foreach (array('amount', 'currency', 'externalReference') as $key) {
                if (isset($payload[$key]) && is_scalar($payload[$key])) {
                    $context[$key] = sanitize_text_field((string)$payload[$key]);
                }
            }
            if (isset($payload['items']) && is_array($payload['items'])) {
                $context['item_count'] = count($payload['items']);
            }
            $context['billing_address_passed'] = isset($payload['billingAddress']);
            $context['shipping_address_passed'] = isset($payload['shippingAddress']);
            foreach (array('returnUrl', 'cancelUrl', 'ipnUrl') as $url_key) {
                if (!empty($payload[$url_key]) && is_string($payload[$url_key])) {
                    $host = wp_parse_url($payload[$url_key], PHP_URL_HOST);
                    if (is_string($host) && $host !== '') {
                        $context[$url_key . '_host'] = sanitize_text_field($host);
                    }
                }
            }
            return $context;
        }

        private function get_dispute_event_key($parsed_request, $dispute_status, $transaction_id)
        {
            $dispute_id = $this->get_parsed_scalar($parsed_request, array('disputeId', 'chargebackId', 'chargeback.disputeId', 'chargeback.chargebackId', 'chargeback.id'));
            if ($dispute_id !== '') {
                return $transaction_id . '|dispute|' . $dispute_id . '|' . $dispute_status;
            }
            $request_id = $this->get_parsed_scalar($parsed_request, array('requestId', 'requestID', 'chargeback.requestId', 'chargeback.requestID'));
            if ($request_id !== '') {
                return $transaction_id . '|request|' . $request_id . '|' . $dispute_status;
            }
            return $transaction_id . '|status|' . $dispute_status;
        }

        private function add_dispute_order_note($order, $parsed_request, $dispute_status, $transaction_id)
        {
            $event_key = $this->get_dispute_event_key($parsed_request, $dispute_status, $transaction_id);
            $processed_events = $order->get_meta('_payment_gateway_app_dispute_events', true);
            if (!is_array($processed_events)) {
                $processed_events = array();
            }
            if (in_array($event_key, $processed_events, true)) {
                if ($this->debug) {
                    $this->log->info('Duplicate dispute webhook note skipped', $this->get_safe_gateway_context($parsed_request, array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'order_id' => $order->get_id(),
                        'event_key' => $event_key,
                    )));
                }
                return false;
            }

            $parts = array(sprintf(__('Payment Gateway App dispute update: %s. Transaction ID: %s', 'woo-payment-gateway-app'), strtoupper($dispute_status), $transaction_id));
            $dispute_id = $this->get_parsed_scalar($parsed_request, array('disputeId', 'chargebackId', 'chargeback.disputeId', 'chargeback.chargebackId', 'chargeback.id'));
            $request_id = $this->get_parsed_scalar($parsed_request, array('requestId', 'requestID', 'chargeback.requestId', 'chargeback.requestID'));
            $credit_note_number = $this->get_parsed_scalar($parsed_request, array('creditNoteNumber', 'chargeback.creditNoteNumber', 'creditNote.number'));
            if ($dispute_id !== '') {
                $parts[] = sprintf(__('Dispute ID: %s', 'woo-payment-gateway-app'), $dispute_id);
            }
            if ($request_id !== '') {
                $parts[] = sprintf(__('Request ID: %s', 'woo-payment-gateway-app'), $request_id);
            }
            if ($credit_note_number !== '') {
                $parts[] = sprintf(__('Credit note: %s', 'woo-payment-gateway-app'), $credit_note_number);
            }
            $order->add_order_note(implode(' | ', $parts));
            $processed_events[] = $event_key;
            if (count($processed_events) > 50) {
                $processed_events = array_slice($processed_events, -50);
            }
            $order->update_meta_data('_payment_gateway_app_dispute_events', $processed_events);
            $order->save();

            if ($this->debug) {
                $this->log->info('Dispute webhook update', $this->get_safe_gateway_context($parsed_request, array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'order_id' => $order->get_id(),
                    'transaction_id' => $transaction_id,
                    'dispute_status' => $dispute_status,
                )));
            }
            return true;
        }

		// Admin Form
        public function init_form_fields()
        {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => __('Enable/Disable', 'woo-payment-gateway-app'),
                    'type' => 'checkbox',
                    'label' => __('Enable Payment Gateway App', 'woo-payment-gateway-app'),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => __('Title', 'woo-payment-gateway-app'),
                    'type' => 'text',
                    'description' => __('Shown to customers at checkout.', 'woo-payment-gateway-app'),
                    'default' => __('Secure Checkout via payment-gateway.app', 'woo-payment-gateway-app')
                ),
                'description' => array(
                    'title' => __('Description', 'woo-payment-gateway-app'),
                    'type' => 'textarea',
                    'description' => __('This controls the description which the user sees during checkout.', 'woo-payment-gateway-app'),
                    'default' => __('Pay securely with credit/debit cards, crypto, wire transfer, or local options.', 'woo-payment-gateway-app')
                ),
                'api_domain' => array(
                    'title' => __('API Domain', 'woo-payment-gateway-app'),
                    'type' => 'text',
                    'description' => __('API Domain of your Payment Gateway App without protocol. Example: api.payment-gateway.app (instead of "https://api.payment-gateway.app").', 'woo-payment-gateway-app'),
                    'default' => ''
                ),
                'site_id' => array(
                    'title' => __('Site ID', 'woo-payment-gateway-app'),
                    'type' => 'text',
                    'description' => __('Copy the Site ID from Payment Gateway App Dashboard > Sites.', 'woo-payment-gateway-app'),
                    'default' => ''
                ),
                'api_key' => array(
                    'title' => __('API Key', 'woo-payment-gateway-app'),
                    'type' => 'password',
                    'description' => __('Create an API Key with checkout:create scope from Payment Gateway App Dashboard > API Keys.', 'woo-payment-gateway-app'),
                    'default' => ''
                ),
                'webhook_secret' => array(
                    'title' => __('Webhook Signing Secret', 'woo-payment-gateway-app'),
                    'type' => 'password',
                    'description' => __('Copy the Webhook Signing Secret from Payment Gateway App Dashboard > Sites > Edit Site. This secret verifies that IPN/webhook notifications are genuinely from your payment gateway and have not been tampered with (HMAC-SHA256). Starts with whsec_.', 'woo-payment-gateway-app'),
                    'default' => ''
                ),
                'debug' => array(
                    'title' => __('Debug Log', 'woo-payment-gateway-app'),
                    'type' => 'checkbox',
                    'description' => __('Write safe request/response metadata to WooCommerce logs.', 'woo-payment-gateway-app'),
                    'default' => 'no'
                ),
                'pass_billing_address' => array(
                    'title' => __('Pass Billing Address', 'woo-payment-gateway-app'),
                    'type' => 'checkbox',
                    'label' => __('Enable passing billing address', 'woo-payment-gateway-app'),
                    'description' => __('Send the customer’s billing address to the payment gateway app.', 'woo-payment-gateway-app'),
                    'default' => 'yes'
                ),
                'pass_shipping_address' => array(
                    'title' => __('Pass shipping address', 'woo-payment-gateway-app'),
                    'type' => 'checkbox',
                    'label' => __('Enable passing shipping address', 'woo-payment-gateway-app'),
                    'description' => __('Send the customer’s shipping address to the payment gateway app.', 'woo-payment-gateway-app'),
                    'default' => 'yes'
                ),
                'pass_items' => array(
                    'title' => __('Pass Items', 'woo-payment-gateway-app'),
                    'type' => 'checkbox',
                    'label' => __('Enable passing items', 'woo-payment-gateway-app'),
                    'description' => __('Send invoice line-items to the payment gateway app.', 'woo-payment-gateway-app'),
                    'default' => 'yes'
                ),
                'tax_handling' => array(
                    'title' => __('Item Tax Handling', 'woo-payment-gateway-app'),
                    'type' => 'select',
                    'description' => __('Controls how tax is included in line-item prices sent to the payment gateway.<br><strong>Included (recommended):</strong> Tax is included in each item\'s unit price. No separate tax line. Best when Payment Gateway App calculates tax.<br><strong>Separate line item:</strong> Items are sent at net prices with a separate "Tax" line item. Use only when Payment Gateway App does NOT calculate tax.', 'woo-payment-gateway-app'),
                    'default' => 'included',
                    'options' => array(
                        'included' => __('Tax included in item prices (recommended)', 'woo-payment-gateway-app'),
                        'separate' => __('Tax as separate line item', 'woo-payment-gateway-app'),
                    ),
                ),
            );
        }

		// Payment Flow
        public function process_payment($order_id)
        {
            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }

            // Match the checkout API's optional E.164 syntax without changing customer input.
            if ('yes' === $this->get_option('pass_billing_address')) {
                $billing_phone = $order->get_billing_phone();
                if ($billing_phone !== '' && !preg_match('/\A\+[1-9][0-9]{1,14}\z/', $billing_phone)) {
                    wc_add_notice(__('Enter your billing phone number starting with + and the country code, followed by digits only, without spaces or brackets. For example: +4930123456.', 'woo-payment-gateway-app'), 'error');
                    return array('result' => 'failure');
                }
            }

            // Sanitize and validate inputs (use esc_url_raw for API payloads, not esc_url which is for HTML output)
            $email = sanitize_email($order->get_billing_email());
            $cancelurl = esc_url_raw($order->get_cancel_order_url());
            $returnurl = esc_url_raw($this->get_return_url($order));
            $ipnurl = esc_url_raw(add_query_arg('wc-api', 'wc_payment_gateway_app', home_url('/', 'https')));

            if ($this->debug) {
                $this->log->debug('Creating Payment Session', array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'order_id' => $order_id,
                    'has_email' => $email !== '',
                    'has_return_url' => $returnurl !== '',
                    'has_cancel_url' => $cancelurl !== '',
                    'has_ipn_url' => $ipnurl !== ''
                ));
            }

            $payment_session_url = 'https://' . $this->api_domain . 'v1/checkouts/' . $this->site_id . '/create';

            if ($this->debug) {
                $this->log->debug('Preparing hashData', array('source' => 'woocommerce-payment-gateway-app', 'order_id' => $order_id));
            }

            try {
                $currency = WC_Payment_Gateway_App_Checkout_Amounts::currency($order->get_currency());
                $amount = WC_Payment_Gateway_App_Checkout_Amounts::minorUnits($order->get_total(), $currency);
                if ($amount < 50) { throw new InvalidArgumentException('Checkout amount is below the minimum.'); }
                $hashData = array(
                    'amount' => $amount,
                    'currency' => $currency,
                    'email' => $email,
                    'externalReference' => (string) $order_id,
                    'returnUrl' => $returnurl,
                    'cancelUrl' => $cancelurl,
                    'ipnUrl' => $ipnurl,
                );

                if ('yes' === $this->get_option('pass_billing_address')) {
                    $hashData['billingAddress'] = array(
                        'firstName' => $order->get_billing_first_name(),
                        'lastName' => $order->get_billing_last_name(),
                        'address1' => $order->get_billing_address_1(),
                        'address2' => $order->get_billing_address_2(),
                        'city' => $order->get_billing_city(),
                        'postcode' => $order->get_billing_postcode(),
                        'country' => $order->get_billing_country(),
                        'phone' => $order->get_billing_phone(),
                    );
                }
        
                if ('yes' === $this->get_option('pass_shipping_address')) {
                    $hashData['shippingAddress'] = array(
                        'firstName' => $order->get_shipping_first_name(),
                        'lastName' => $order->get_shipping_last_name(),
                        'address1' => $order->get_shipping_address_1(),
                        'address2' => $order->get_shipping_address_2(),
                        'city' => $order->get_shipping_city(),
                        'postcode' => $order->get_shipping_postcode(),
                        'country' => $order->get_shipping_country(),
                    );
                }
        
                if ('yes' === $this->get_option('pass_items')) {
                    $lines = array();
                    $included = $this->get_option('tax_handling', 'included') === 'included';
                    // Retain exact decimal components until aggregate rounding.
                    foreach ($order->get_items() as $item) {
                        $product = $item->get_product();
                        $type = ($product && $product->is_virtual()) ? 'digital_service' : 'goods';
                        $lines[] = array('description' => $item->get_name(), 'quantity' => $item->get_quantity(),
                            'values' => array($item->get_total(), $included ? $item->get_total_tax() : '0'), 'itemType' => $type);
                    }
                    // Keep optional raw components through allocation. Rounding
                    // each to zero here can lose a real aggregate minor unit.
                    $shippingValues = array($order->get_shipping_total(), $included ? $order->get_shipping_tax() : '0');
                    $lines[] = array('description' => 'Shipping', 'quantity' => 1, 'values' => $shippingValues,
                        'itemType' => 'shipping', 'omitIfZero' => true);
                    foreach ($order->get_fees() as $fee) {
                        $feeValues = array($fee->get_total(), $included ? $fee->get_total_tax() : '0');
                        // Only zero-rounded fees need floor to recover their sign.
                        $feeAmount = WC_Payment_Gateway_App_Checkout_Amounts::sumMinorUnits($feeValues, $currency);
                        $negative = $feeAmount < 0 || ($feeAmount === 0
                            && WC_Payment_Gateway_App_Checkout_Amounts::sumMinorUnits($feeValues, $currency, 'floor') < 0);
                        $lines[] = array('description' => $fee->get_name(), 'quantity' => 1, 'values' => $feeValues,
                            'itemType' => $negative ? 'discount' : 'digital_service', 'omitIfZero' => true);
                    }
                    if (!$included) {
                        $lines[] = array('description' => 'Tax', 'quantity' => 1, 'values' => array($order->get_total_tax()),
                            'itemType' => 'tax', 'omitIfZero' => true);
                    }
                    $hashData['items'] = WC_Payment_Gateway_App_Checkout_Amounts::buildItems($lines, $amount, $currency);
                }
            } catch (InvalidArgumentException $error) {
                wc_add_notice(WC_Payment_Gateway_App_Checkout_Amounts::customerAmountError($error, isset($currency) ? $currency : ''), 'error');
                return array('result' => 'failure');
            }

            if ($this->debug) {
                $this->log->debug('Preparing to send request', array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'url' => $payment_session_url,
                    'checkout' => $this->get_safe_checkout_request_context($hashData),
                ));
            }

            $response = wp_remote_post(
                $payment_session_url,
                array(
                    'timeout' => 30,
                    'headers' => array(
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ' . $this->api_key,
                    ),
                    'body' => json_encode($hashData),
                )
            );

            if ($this->debug && !is_wp_error($response)) {
                $this->log->debug('Received response', array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'response_code' => wp_remote_retrieve_response_code($response),
                ));
            }

            if (is_wp_error($response)) {
                $error_message = $response->get_error_message();
                if ($this->debug) {
                    $this->log->error('Request Error', array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'error_message' => $error_message
                    ));
                }
                wc_add_notice(__('Payment session creation failed. Error: ', 'woo-payment-gateway-app') . $error_message, 'error');
                return array(
                    'result' => 'failure',
                    'redirect' => $cancelurl
                );
            }

            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = json_decode(wp_remote_retrieve_body($response), true);
            $error_context = Payment_Gateway_App_Api_Error_Context::parse($response_body, $response_code);

            if ($response_code !== 200) {
                $error_message = $this->format_customer_api_error(
                    $error_context,
                    __('Payment session creation failed due to an unexpected error.', 'woo-payment-gateway-app')
                );

                if ($response_code === 400 && $error_context['code'] === 'VALIDATION_ERROR'
                    && WC_Payment_Gateway_App_Checkout_Amounts::hasFreeProducts($hashData)) {
                    $error_message .= ' ' . __('This order includes free products. Please ask the merchant to check the order data and update the Payment Gateway server if it does not support free products.', 'woo-payment-gateway-app');
                }
                wc_add_notice(__('Payment session creation failed. Error: ', 'woo-payment-gateway-app') . $error_message, 'error');

                if ($this->debug) {
                    $this->log->error('Unexpected Response Code', Payment_Gateway_App_Api_Error_Context::log_context($error_context, array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'response_code' => $response_code,
                    )));
                }

                $order->update_status('cancelled', __('Order cancelled due to payment gateway error. Reason: ', 'woo-payment-gateway-app') . $error_message);

                return array(
                    'result' => 'failure',
                    'redirect' => $cancelurl
                );
            }

            if ($this->debug) {
                $this->log->debug('Decoded response body', array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'response_code' => $response_code,
                    'has_payment_url' => isset($response_body['paymentUrl']),
                ));
            }

            if (isset($response_body['paymentUrl'])) {
                $attempt_persistence = WC_Payment_Gateway_App_Checkout_Attempt::persist_from_checkout_response($order, $response_body);
                if ($attempt_persistence === 'invalid') {
                    wc_add_notice(__('Payment session creation failed due to an invalid gateway response.', 'woo-payment-gateway-app'), 'error');
                    return array(
                        'result' => 'failure',
                        'redirect' => $cancelurl
                    );
                }
                if ($attempt_persistence === 'unavailable') {
                    wc_add_notice(__('Payment session creation is temporarily unavailable. Please try again.', 'woo-payment-gateway-app'), 'error');
                    return array(
                        'result' => 'failure',
                        'redirect' => $cancelurl
                    );
                }
                return array(
                    'result' => 'success',
                    'redirect' => $response_body['paymentUrl']
                );
            }

            if ($this->debug) {
                $this->log->error('Invalid Response', $this->get_safe_gateway_context($response_body, array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'reason' => 'missing_payment_url',
                )));
            }

            $error_message = $this->format_customer_api_error(
                $error_context,
                __('an unexpected error occurred', 'woo-payment-gateway-app')
            );
            wc_add_notice(__('Payment session creation failed. Reason: ', 'woo-payment-gateway-app') . $error_message, 'error');
            return array(
                'result' => 'failure',
                'redirect' => $cancelurl
            );
        }

        public function receipt_page($order_id)
        {
            echo '<p>' . esc_html__('Thank you for your order, please click the button below to pay.', 'woo-payment-gateway-app') . '</p>';
            echo '<a class="button alt" href="' . esc_url($this->get_return_url(wc_get_order($order_id))) . '">' . esc_html__('Pay Now', 'woo-payment-gateway-app') . '</a>';
        }

        public function webhook_response()
        {
            $raw_body = file_get_contents('php://input');

            if ($this->debug) {
                $this->log->debug('Incoming webhook request', array(
                    'source' => 'woocommerce-payment-gateway-app',
                    'method' => $_SERVER['REQUEST_METHOD'] ?? 'unknown',
                ));
            }

            $verified_request = WC_Payment_Gateway_App_IPN_Request::verify(
                $raw_body,
                array(
                    'timestamp' => $_SERVER['HTTP_X_SIGNATURE_TIMESTAMP'] ?? null,
                    'signature' => $_SERVER['HTTP_X_SIGNATURE_HMAC_SHA256'] ?? null,
                    'version' => $_SERVER['HTTP_X_IPN_VERSION'] ?? null,
                    'delivery_id' => $_SERVER['HTTP_X_IPN_DELIVERY_ID'] ?? null,
                ),
                $this->webhook_secret
            );
            if (!$verified_request['ok']) {
                if ($this->debug) {
                    $this->log->error('Webhook request rejected', array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'reason' => $verified_request['code'],
                    ));
                }
                status_header(400);
                exit("Invalid webhook request");
            }
            if (isset($verified_request['probeResponse'])) {
                status_header(200);
                header('Content-Type: application/json');
                exit(json_encode($verified_request['probeResponse'], JSON_UNESCAPED_SLASHES));
            }
            $parsed_request = $verified_request['payload'];

            $dispute_status = $this->get_dispute_status($parsed_request);
            $has_dispute_status = $this->is_supported_dispute_status($dispute_status);
            $external_reference = $this->get_external_reference($parsed_request);
            $transaction_id = $this->get_gateway_transaction_id($parsed_request);
            if ($external_reference === '' || $transaction_id === '' || ((!isset($parsed_request['status']) || !is_numeric($parsed_request['status'])) && !$has_dispute_status)) {
                if ($this->debug) {
                    $this->log->error('Missing or invalid webhook fields', $this->get_safe_gateway_context($parsed_request, array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'reason' => 'missing_or_invalid_fields',
                    )));
                }
                status_header(400);
                exit("Missing required fields");
            }

            $order = wc_get_order($external_reference);
            if (!$order) {
                status_header(404);
                exit("Order not found");
            }

            $processing_result = null;
            try {
                $processing_result = WC_Payment_Gateway_App_IPN_Order_Lock::synchronize(
                    $order,
                    function ($locked_order) use ($verified_request, $transaction_id, $parsed_request, $raw_body, $dispute_status) {
                        if ($verified_request['version'] === 2) {
                            return WC_Payment_Gateway_App_IPN_V2_Processor::process(
                                $locked_order,
                                $transaction_id,
                                $parsed_request,
                                $raw_body,
                                function ($effect_order, array $event) use ($dispute_status, $transaction_id) {
                                    $this->apply_webhook_effect($effect_order, $event, $dispute_status, $transaction_id, true);
                                }
                            );
                        }
                        return WC_Payment_Gateway_App_IPN_V1_Processor::process(
                            $locked_order,
                            $transaction_id,
                            $parsed_request,
                            function ($effect_order) use ($parsed_request, $dispute_status, $transaction_id) {
                                $this->apply_webhook_effect($effect_order, $parsed_request, $dispute_status, $transaction_id, false);
                            }
                        );
                    }
                );
            } catch (Throwable $error) {
                if ($this->debug) {
                    $error_context = array(
                        'source' => 'woocommerce-payment-gateway-app',
                        'error_type' => get_class($error),
                    );
                    if (isset($parsed_request['deliveryId']) && is_scalar($parsed_request['deliveryId'])) {
                        $error_context['delivery_id'] = (string) $parsed_request['deliveryId'];
                    }
                    $this->log->error('Webhook delivery processing failed', $this->get_safe_gateway_context($parsed_request, $error_context));
                }
                $processing_result = 'temporary_failure';
            }

            if ($processing_result === null) {
                if ($this->debug) {
                    $lock_context = array('source' => 'woocommerce-payment-gateway-app');
                    if (isset($parsed_request['deliveryId']) && is_scalar($parsed_request['deliveryId'])) {
                        $lock_context['delivery_id'] = (string) $parsed_request['deliveryId'];
                    }
                    $this->log->warning('Webhook order lock unavailable', $this->get_safe_gateway_context($parsed_request, $lock_context));
                }
                status_header(503);
                exit("Webhook temporarily unavailable");
            }

            if ($processing_result === 'order_not_found') {
                status_header(404);
                exit("Order not found");
            }
            if ($processing_result === 'conflict') {
                status_header(409);
                exit("Delivery identity conflict");
            }
            if ($processing_result === 'temporary_failure') {
                status_header(503);
                exit("Webhook temporarily unavailable");
            }
            status_header(200);
            exit("OK");
        }

        private function apply_webhook_effect($order, array $parsed_request, $dispute_status, $transaction_id, $idempotent_recovery)
        {
            $has_dispute_status = $this->is_supported_dispute_status($dispute_status);
            if ($has_dispute_status) {
                $this->add_dispute_order_note($order, $parsed_request, $dispute_status, $transaction_id);
                if ($this->is_chargeback_dispute_status($dispute_status)) {
                    $this->update_order_status(
                        $order,
                        'refunded',
                        sprintf(__('Chargeback/dispute %s received. Transaction ID: %s', 'woo-payment-gateway-app'), $dispute_status, $transaction_id),
                        $idempotent_recovery
                    );
                }
                return;
            }

            $status = isset($parsed_request['status']) && is_numeric($parsed_request['status']) ? (int) $parsed_request['status'] : null;
            switch ($status) {
                case 0: // Pending
                    $this->update_order_status($order, 'on-hold', sprintf(__('Payment pending. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
                case 1: // Completed
                    if (!$order->is_paid()) {
                        $order->payment_complete($transaction_id);
                        $order->add_order_note(sprintf(__('Payment completed. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id));
                    }
                    break;
                case 2: // Failed
                    $this->update_order_status($order, 'failed', sprintf(__('Payment failed. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
                case 3: // Refunded
                    $this->update_order_status($order, 'refunded', sprintf(__('Payment refunded. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
                case 4: // Chargeback/Disputed
                    if ($dispute_status === 'won') {
                        break;
                    }
                    $this->update_order_status($order, 'refunded', sprintf(__('Chargeback received. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
                case -1: // Initiated
                    $this->update_order_status($order, 'on-hold', sprintf(__('Payment initiated. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
                case -2: // Cancelled
                    $this->update_order_status($order, 'cancelled', sprintf(__('Payment cancelled. Transaction ID: %s', 'woo-payment-gateway-app'), $transaction_id), $idempotent_recovery);
                    break;
            }
        }

        private function update_order_status($order, $status, $note, $idempotent_recovery)
        {
            if ($idempotent_recovery && $order->get_status() === $status) {
                return;
            }
            $order->update_status($status, $note);
        }

        /**
         * Customize the thank you page message.
         */
        public function custom_thankyou_text($text, $order)
        {
            if ($order && $order->get_payment_method() === $this->id) {
                $email = $order->get_billing_email();
                $text = sprintf(
                    __('Thank you for your order! We are processing your payment and will send a confirmation email to %s shortly. You can check the status of your order using the button below.', 'woo-payment-gateway-app'),
                    '<strong>' . esc_html($email) . '</strong>'
                );
            }
            return $text;
        }

        /**
         * Add a refresh/status check button to the thank you page.
         */
        public function add_status_check_to_thankyou($order_id)
        {
            $order = wc_get_order($order_id);
            if ($order) {
                $view_order_url = $order->get_view_order_url();
                echo '<div style="margin: 2em 0;">';
                echo '<p>' . esc_html__('Your payment is being confirmed by the gateway. This can take a few moments. Use the button below to see the latest status. If you purchased a digital product, the download link will appear on the order details page once payment is complete.', 'woo-payment-gateway-app') . '</p>';
                echo '<a href="' . esc_url($view_order_url) . '" class="button">' . esc_html__('View Order Details & Check Status', 'woo-payment-gateway-app') . '</a>';
                echo '</div>';
            }
        }
    }

	// Register gateway with WooCommerce
    add_filter('woocommerce_payment_gateways', 'add_payment_gateway_app');
}

function add_payment_gateway_app($methods)
{
    $methods[] = 'WooCommerce_Payment_Gateway_App';
    return $methods;
}

// Declare compatibility with HPOS
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
