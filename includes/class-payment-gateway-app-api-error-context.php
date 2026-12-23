<?php

defined('ABSPATH') || exit;

final class Payment_Gateway_App_Api_Error_Context
{
    const MAX_IDENTIFIER_LENGTH = 128;
    const MAX_PROVIDER_LENGTH = 64;
    const MAX_PROVIDER_COUNT = 20;

    public static function parse($response_body, $http_status = null)
    {
        $fields = self::commonFields();
        $fields['transactionId'][0] = array('id', 'transactionId', 'error.id', 'error.transactionId', 'chargeback.transactionId', 'chargeback.gatewayTransactionId', 'error.chargeback.transactionId', 'error.chargeback.gatewayTransactionId');
        $fields['customerRiskHoldId'][0] = array('customerRiskHoldId', 'holdId', 'customerRiskHold.id', 'error.customerRiskHoldId', 'error.holdId', 'error.customerRiskHold.id');
        $fields['customerRiskAction'][0] = array('customerRiskAction', 'action', 'customerRiskHold.action', 'error.customerRiskAction', 'error.action', 'error.customerRiskHold.action');
        $fields['customerRiskReason'][0] = array('customerRiskReason', 'reason', 'customerRiskHold.reason', 'error.customerRiskReason', 'error.reason', 'error.customerRiskHold.reason');
        $context = self::parseFields(self::decodeBody($response_body), $http_status, $fields);
        $legacy = array();
        foreach ($context as $key => $value) {
            $legacy[strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $key))] = $value;
        }
        return $legacy;
    }

    public static function customer_message(array $context, $fallback, array $messages = array())
    {
        $messages += array(
            'CHECKOUT_BLOCKED_BY_DISPUTE' => 'Payment cannot be started because an unresolved dispute is being reviewed. Please contact support.',
            'CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD' => 'Payment cannot be started because this customer account is under merchant review. Please contact support.',
            'CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD' => 'Only bank transfer payment methods are available for this account. Please choose an available bank transfer option or contact support.',
        );
        $code = isset($context['code']) ? (string)$context['code'] : '';
        $message = isset($messages[$code]) ? $messages[$code] : trim((string)$fallback);
        if ($message === '') {
            $message = 'Payment session creation failed due to an unexpected gateway response.';
        }
        return $message . (!empty($context['request_id']) ? ' Request ID: ' . $context['request_id'] : '');
    }

    public static function log_context(array $context, array $extra = array())
    {
        $result = array();
        foreach (array('source', 'order_id', 'event_key', 'reason') as $key) {
            $value = array_key_exists($key, $extra) ? self::identifier($extra[$key]) : '';
            if ($value !== '') {
                $result[$key] = $value;
            }
        }
        foreach (array('response_code', 'raw_body_length') as $key) {
            if (array_key_exists($key, $extra) && is_numeric($extra[$key])) {
                $result[$key] = (int)$extra[$key];
            }
        }
        foreach (array('http_status', 'code', 'request_id', 'transaction_id', 'external_reference', 'amount', 'currency', 'dispute_date', 'gateway_status', 'dispute_id', 'dispute_status', 'chargeback_status', 'credit_note_id', 'credit_note_number', 'customer_risk_hold_id', 'customer_risk_action', 'customer_risk_reason', 'allowed_provider_types', 'allowed_provider_ids') as $key) {
            if (array_key_exists($key, $context) && $context[$key] !== '' && $context[$key] !== null && $context[$key] !== array()) {
                $result[$key] = $context[$key];
            }
        }
        return $result;
    }

    private static function decodeBody($response_body)
    {
        if (is_array($response_body)) {
            return self::isObjectArray($response_body) ? $response_body : array();
        }
        if (!is_string($response_body) || trim($response_body) === '') {
            return array();
        }
        $decoded = json_decode($response_body, true);
        return is_array($decoded) && self::isObjectArray($decoded) ? $decoded : array();
    }

    private static function isObjectArray(array $value)
    {
        return $value === array() || array_keys($value) !== range(0, count($value) - 1);
    }

    // BEGIN SHARED API ERROR HELPERS
    private static function commonFields()
    {
        return array(
            'httpStatus' => array(array(), 'httpStatus'),
            'code' => array(array('code', 'error.code'), 'identifier'),
            'requestId' => array(array('requestId', 'requestID', 'error.requestId', 'error.requestID', 'chargeback.requestId', 'chargeback.requestID', 'error.chargeback.requestId', 'error.chargeback.requestID'), 'identifier'),
            'transactionId' => array(array('transactionId', 'error.transactionId', 'chargeback.transactionId', 'error.chargeback.transactionId'), 'identifier'),
            'externalReference' => array(array('externalReference', 'error.externalReference', 'chargeback.externalReference', 'error.chargeback.externalReference'), 'identifier'),
            'amount' => array(array('amount', 'error.amount'), 'number'),
            'currency' => array(array('currency', 'error.currency'), 'identifier'),
            'disputeDate' => array(array('disputeDate', 'transactionDate', 'error.disputeDate', 'error.transactionDate'), 'identifier'),
            'gatewayStatus' => array(array('status', 'error.status'), 'identifier'),
            'disputeId' => array(array('disputeId', 'chargebackId', 'error.disputeId', 'error.chargebackId', 'chargeback.disputeId', 'chargeback.id', 'error.chargeback.disputeId', 'error.chargeback.id'), 'identifier'),
            'disputeStatus' => array(array('disputeStatus', 'error.disputeStatus', 'chargeback.disputeStatus', 'chargeback.status', 'error.chargeback.disputeStatus', 'error.chargeback.status'), 'identifier'),
            'chargebackStatus' => array(array('chargebackStatus', 'error.chargebackStatus', 'chargeback.chargebackStatus', 'error.chargeback.chargebackStatus'), 'identifier'),
            'creditNoteId' => array(array('creditNoteId', 'error.creditNoteId', 'chargeback.creditNoteId', 'creditNote.id', 'error.chargeback.creditNoteId', 'error.creditNote.id'), 'identifier'),
            'creditNoteNumber' => array(array('creditNoteNumber', 'error.creditNoteNumber', 'chargeback.creditNoteNumber', 'creditNote.number', 'error.chargeback.creditNoteNumber', 'error.creditNote.number'), 'identifier'),
            'customerRiskHoldId' => array(array('customerRiskHoldId', 'customerRiskHold.id', 'error.customerRiskHoldId', 'error.customerRiskHold.id'), 'identifier'),
            'customerRiskAction' => array(array('customerRiskAction', 'customerRiskHold.action', 'error.customerRiskAction', 'error.customerRiskHold.action'), 'action'),
            'customerRiskReason' => array(array('customerRiskReason', 'customerRiskHold.reason', 'error.customerRiskReason', 'error.customerRiskHold.reason'), 'reason'),
            'allowedProviderTypes' => array(array('allowedProviderTypes', 'customerRiskHold.allowedProviderTypes', 'error.allowedProviderTypes', 'error.customerRiskHold.allowedProviderTypes'), 'list'),
            'allowedProviderIds' => array(array('allowedProviderIds', 'customerRiskHold.allowedProviderIds', 'error.allowedProviderIds', 'error.customerRiskHold.allowedProviderIds'), 'list'),
        );
    }

    private static function parseFields(array $data, $httpStatus, array $fields, $allowedReasons = null)
    {
        $context = array();
        foreach ($fields as $key => $field) {
            list($paths, $kind) = $field;
            if ($kind === 'httpStatus') {
                $value = is_numeric($httpStatus) ? (int)$httpStatus : null;
            } elseif ($kind === 'number') {
                $value = self::numericValue(self::value($data, $paths));
            } elseif ($kind === 'list') {
                $value = self::identifierList(self::arrayValue($data, $paths));
            } elseif ($kind === 'action') {
                $value = self::action(self::scalar($data, $paths));
            } else {
                $value = self::identifier(self::scalar($data, $paths));
                if ($kind === 'reason' && $allowedReasons !== null && !in_array($value, $allowedReasons, true)) {
                    $value = '';
                }
            }
            $context[$key] = $value;
        }
        return $context;
    }

    private static function value(array $data, array $paths)
    {
        foreach ($paths as $path) {
            $value = $data;
            foreach (explode('.', $path) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    continue 2;
                }
                $value = $value[$part];
            }
            return $value;
        }
        return null;
    }

    private static function scalar(array $data, array $paths)
    {
        $value = self::value($data, $paths);
        return is_scalar($value) ? trim((string)$value) : '';
    }

    private static function arrayValue(array $data, array $paths)
    {
        $value = self::value($data, $paths);
        return is_array($value) ? $value : array();
    }

    private static function identifier($value, $max_length = self::MAX_IDENTIFIER_LENGTH)
    {
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > $max_length || !preg_match('/\A[A-Za-z0-9._:-]+\z/', $value)) {
            return '';
        }
        return $value;
    }

    private static function action($value)
    {
        $value = self::identifier($value);
        return in_array($value, array('block_all', 'manual_review', 'allow_provider_types'), true) ? $value : '';
    }

    private static function identifierList(array $values)
    {
        $result = array();
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $identifier = self::identifier($value, self::MAX_PROVIDER_LENGTH);
            if ($identifier === '' || in_array($identifier, $result, true)) {
                continue;
            }
            $result[] = $identifier;
            if (count($result) >= self::MAX_PROVIDER_COUNT) {
                break;
            }
        }
        return $result;
    }

    private static function numericValue($value)
    {
        return is_numeric($value) ? $value + 0 : null;
    }
    // END SHARED API ERROR HELPERS
}

if (!class_exists('WC_Payment_Gateway_App_Api_Error_Context', false)) {
    class_alias('Payment_Gateway_App_Api_Error_Context', 'WC_Payment_Gateway_App_Api_Error_Context');
}
