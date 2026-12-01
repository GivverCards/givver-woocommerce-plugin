<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Givver webhook signing: store the one-time secret and verify incoming deliveries.
 *
 * Givver signs each POST with:
 *   Webhook-Timestamp: unix seconds
 *   Webhook-Signature: v1=<hex(hmac_sha256(secret, "{timestamp}.{raw_body}"))>
 */
class Givver_Webhook {

    const OPTION_KEY           = 'givver_wc_webhooks';
    const SETUP_ERROR_KEY      = 'givver_wc_webhook_setup_error';
    const TIMESTAMP_TOLERANCE  = 300;
    const SUCCESS_URL_ENDPOINT = 'wc_gateway_givver_card_success_url';
    const WEBHOOK_ENDPOINT     = 'wc_gateway_givver_card_success_url_webhook';

    /**
     * Public storefront URL Givver redirects the customer to after payment.
     * This URL must never mark an order as paid.
     *
     * @param WC_Order $order
     * @return string
     */
    public static function success_url( $order ) {
        return add_query_arg(
            array(
                'wc-api'   => self::SUCCESS_URL_ENDPOINT,
                'order_id' => $order->get_id(),
                'key'      => $order->get_order_key(),
            ),
            home_url( '/' )
        );
    }

    /**
     * Public webhook URL Givver POSTs payment.succeeded and payment.failed to.
     *
     * @return string
     */
    public static function webhook_url() {
        return add_query_arg(
            array( 'wc-api' => self::WEBHOOK_ENDPOINT ),
            home_url( '/' )
        );
    }

    /**
     * @return array<string, array{id?: string, secret?: string, url?: string}>
     */
    public static function get_stored() {
        $stored = get_option( self::OPTION_KEY, array() );
        return is_array( $stored ) ? $stored : array();
    }

    /**
     * @param string $mode test|live
     * @return array{id?: string, secret?: string, url?: string}
     */
    public static function get_for_mode( $mode ) {
        $stored = self::get_stored();
        $row    = isset( $stored[ $mode ] ) && is_array( $stored[ $mode ] ) ? $stored[ $mode ] : array();
        return $row;
    }

    /**
     * Fingerprint of the Secret API key that registered the endpoint.
     * Stored instead of the key itself so a key change is detected without keeping a second copy.
     *
     * @param string $secret_key
     * @return string
     */
    public static function key_fingerprint( $secret_key ) {
        $secret_key = trim( (string) $secret_key );
        return '' === $secret_key ? '' : hash( 'sha256', $secret_key );
    }

    /**
     * Persist the webhook secret shown once on create/rotate.
     *
     * @param string   $mode            test|live
     * @param string   $id              Givver webhook endpoint id
     * @param string   $secret          Plain webhook signing secret
     * @param string   $url             Registered URL
     * @param string[] $events
     * @param string   $key_fingerprint key_fingerprint() of the Secret API key used
     */
    public static function save_for_mode( $mode, $id, $secret, $url, $events = array(), $key_fingerprint = '' ) {
        $stored           = self::get_stored();
        $stored[ $mode ]  = array(
            'id'     => (string) $id,
            'secret' => (string) $secret,
            'url'    => (string) $url,
            'events' => array_values( $events ),
            'key'    => (string) $key_fingerprint,
        );
        update_option( self::OPTION_KEY, $stored, false );
    }

    /**
     * True when the stored endpoint already subscribes to every required event.
     *
     * @param string   $mode
     * @param string[] $required
     * @return bool
     */
    public static function has_events( $mode, $required ) {
        $row    = self::get_for_mode( $mode );
        $events = isset( $row['events'] ) && is_array( $row['events'] ) ? $row['events'] : array();
        foreach ( $required as $event ) {
            if ( ! in_array( $event, $events, true ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Why the stored endpoint cannot be used as is, or '' when it is registered
     * for this URL, Secret API key, and events.
     *
     * @param string   $mode
     * @param string   $url
     * @param string   $key_fingerprint
     * @param string[] $required_events
     * @return string
     */
    public static function reregister_reason( $mode, $url, $key_fingerprint, $required_events ) {
        $row = self::get_for_mode( $mode );
        if ( empty( $row['secret'] ) || empty( $row['id'] ) ) {
            return 'no stored endpoint';
        }
        if ( ! isset( $row['url'] ) || $row['url'] !== $url ) {
            return 'webhook URL changed';
        }
        if ( empty( $row['key'] ) ) {
            return 'no stored key fingerprint';
        }
        if ( ! hash_equals( (string) $row['key'], (string) $key_fingerprint ) ) {
            return 'secret API key changed';
        }
        if ( ! self::has_events( $mode, $required_events ) ) {
            return 'missing events';
        }
        return '';
    }

    /**
     * Remember why the last webhook registration failed, so the admin can see it.
     *
     * @param string $mode    test|live
     * @param string $message Error message from the Givver API or the plugin
     * @param int    $status  HTTP status, 0 when the request never got a response
     */
    public static function save_setup_error( $mode, $message, $status = 0 ) {
        update_option(
            self::SETUP_ERROR_KEY,
            array(
                'mode'    => (string) $mode,
                'message' => (string) $message,
                'status'  => (int) $status,
                'time'    => time(),
            ),
            false
        );
    }

    public static function clear_setup_error() {
        delete_option( self::SETUP_ERROR_KEY );
    }

    /**
     * @return array{mode?: string, message?: string, status?: int, time?: int}
     */
    public static function get_setup_error() {
        $error = get_option( self::SETUP_ERROR_KEY, array() );
        return is_array( $error ) ? $error : array();
    }

    /**
     * Which admin notice the store needs, or '' when payments will be confirmed.
     *
     * @param string $mode          test|live
     * @param bool   $has_key       Secret API key is set for this mode
     * @param bool   $configured    A signing secret is stored for the current webhook URL
     * @param array  $setup_error   Last saved registration error
     * @return string missing_key|rejected_key|setup_failed|not_registered|''
     */
    public static function setup_notice( $mode, $has_key, $configured, $setup_error ) {
        if ( ! $has_key ) {
            return 'missing_key';
        }
        $error_mode = isset( $setup_error['mode'] ) ? $setup_error['mode'] : '';
        if ( $error_mode === $mode ) {
            $status = isset( $setup_error['status'] ) ? (int) $setup_error['status'] : 0;
            return in_array( $status, array( 401, 403 ), true ) ? 'rejected_key' : 'setup_failed';
        }
        if ( ! $configured ) {
            return 'not_registered';
        }
        return '';
    }

    /**
     * @return string[]
     */
    public static function secrets() {
        $secrets = array();
        foreach ( self::get_stored() as $row ) {
            if ( is_array( $row ) && ! empty( $row['secret'] ) ) {
                $secrets[] = (string) $row['secret'];
            }
        }
        return $secrets;
    }

    /**
     * Read a request header (Webhook-Signature, Webhook-Timestamp, …).
     *
     * @param string $name
     * @return string
     */
    public static function get_request_header( $name ) {
        $server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
        if ( ! empty( $_SERVER[ $server_key ] ) ) {
            return (string) $_SERVER[ $server_key ];
        }
        if ( function_exists( 'getallheaders' ) ) {
            $headers = getallheaders();
            if ( is_array( $headers ) ) {
                foreach ( $headers as $key => $value ) {
                    if ( 0 === strcasecmp( (string) $key, $name ) ) {
                        return (string) $value;
                    }
                }
            }
        }
        return '';
    }

    /**
     * Verify Givver webhook signature using stored secrets.
     *
     * @param string $raw_body
     * @return bool
     */
    public static function verify_request( $raw_body ) {
        return self::verify_with_secrets(
            $raw_body,
            self::get_request_header( 'Webhook-Signature' ),
            self::get_request_header( 'Webhook-Timestamp' ),
            self::secrets()
        );
    }

    /**
     * Modes whose stored secret matches this request. Empty when the signature is invalid.
     *
     * @param string $raw_body
     * @return string[] test and/or live, in that order
     */
    public static function matching_request_modes( $raw_body ) {
        $by_mode = array();
        foreach ( array( 'test', 'live' ) as $mode ) {
            $row = self::get_for_mode( $mode );
            if ( ! empty( $row['secret'] ) ) {
                $by_mode[ $mode ] = (string) $row['secret'];
            }
        }
        return self::matching_modes(
            $raw_body,
            self::get_request_header( 'Webhook-Signature' ),
            self::get_request_header( 'Webhook-Timestamp' ),
            $by_mode
        );
    }

    /**
     * @param string              $raw_body
     * @param string              $signature_header
     * @param string              $timestamp_header
     * @param array<string,string> $secrets_by_mode
     * @return string[]
     */
    public static function matching_modes( $raw_body, $signature_header, $timestamp_header, $secrets_by_mode ) {
        $signed = self::signed_payload( $raw_body, $signature_header, $timestamp_header );
        if ( '' === $signed || empty( $secrets_by_mode ) ) {
            return array();
        }

        $provided = self::extract_v1_signature( $signature_header );
        $matched  = array();
        foreach ( array( 'test', 'live' ) as $mode ) {
            if ( empty( $secrets_by_mode[ $mode ] ) ) {
                continue;
            }
            $expected = hash_hmac( 'sha256', $signed, (string) $secrets_by_mode[ $mode ] );
            if ( hash_equals( $expected, $provided ) ) {
                $matched[] = $mode;
            }
        }
        return $matched;
    }

    /**
     * The event environment must be one of the modes whose secret signed the body.
     *
     * @param string[] $matched_modes
     * @param string   $payload_environment
     * @return bool
     */
    public static function environment_is_authorized( $matched_modes, $payload_environment ) {
        $payload_environment = (string) $payload_environment;
        return in_array( $payload_environment, array( 'test', 'live' ), true )
            && in_array( $payload_environment, $matched_modes, true );
    }

    /**
     * Compare money amounts in cents so "19.99" and 19.990 are the same value.
     *
     * @param mixed $expected
     * @param mixed $actual
     * @return bool
     */
    public static function amounts_match( $expected, $actual ) {
        $expected_cents = self::amount_to_cents( $expected );
        $actual_cents   = self::amount_to_cents( $actual );
        return null !== $expected_cents && $expected_cents === $actual_cents;
    }

    /**
     * @param mixed $amount
     * @return int|null
     */
    public static function amount_to_cents( $amount ) {
        if ( is_array( $amount ) && isset( $amount['numeric'] ) ) {
            $amount = $amount['numeric'];
        }
        if ( is_string( $amount ) ) {
            $amount = trim( $amount );
        }
        if ( ! is_numeric( $amount ) ) {
            return null;
        }
        return (int) round( (float) $amount * 100 );
    }

    /**
     * @param mixed $expected
     * @param mixed $actual
     * @return bool
     */
    public static function currencies_match( $expected, $actual ) {
        $expected = strtolower( trim( (string) $expected ) );
        $actual   = strtolower( trim( (string) $actual ) );
        return '' !== $expected && $expected === $actual;
    }

    /**
     * Amount and currency of the payment request this plugin created.
     *
     * Givver converts non-USD payment requests to USD, so amount / currency_code
     * are the USD charge. original_amount / original_currency hold the request
     * amount and are null when the request was already USD.
     *
     * @param array $object payment.succeeded data.object
     * @return array{amount: mixed, currency: string}
     */
    public static function requested_amount( $object ) {
        $original_amount   = isset( $object['original_amount'] ) ? $object['original_amount'] : null;
        $original_currency = isset( $object['original_currency'] ) ? trim( (string) $object['original_currency'] ) : '';
        if ( null !== self::amount_to_cents( $original_amount ) && '' !== $original_currency ) {
            return array(
                'amount'   => $original_amount,
                'currency' => $original_currency,
            );
        }

        return array(
            'amount'   => isset( $object['amount'] ) ? $object['amount'] : null,
            'currency' => isset( $object['currency_code'] ) ? (string) $object['currency_code'] : '',
        );
    }

    /**
     * @param string   $raw_body
     * @param string   $signature_header
     * @param string   $timestamp_header
     * @param string[] $secrets
     * @return bool
     */
    public static function verify_with_secrets( $raw_body, $signature_header, $timestamp_header, $secrets ) {
        $signed = self::signed_payload( $raw_body, $signature_header, $timestamp_header );
        if ( '' === $signed || empty( $secrets ) ) {
            return false;
        }

        $provided = self::extract_v1_signature( $signature_header );
        foreach ( $secrets as $secret ) {
            $expected = hash_hmac( 'sha256', $signed, (string) $secret );
            if ( hash_equals( $expected, $provided ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonical "{timestamp}.{body}" string, or '' when the request cannot be verified.
     *
     * @param string $raw_body
     * @param string $signature_header
     * @param string $timestamp_header
     * @return string
     */
    protected static function signed_payload( $raw_body, $signature_header, $timestamp_header ) {
        if ( '' === $raw_body || '' === $signature_header || '' === $timestamp_header ) {
            return '';
        }
        if ( ! ctype_digit( (string) $timestamp_header ) ) {
            return '';
        }

        $timestamp = (int) $timestamp_header;
        if ( abs( time() - $timestamp ) > self::TIMESTAMP_TOLERANCE ) {
            return '';
        }
        if ( '' === self::extract_v1_signature( $signature_header ) ) {
            return '';
        }

        return $timestamp . '.' . $raw_body;
    }

    /**
     * @param string $header
     * @return string hex digest without the v1= prefix
     */
    public static function extract_v1_signature( $header ) {
        $parts = preg_split( '/[\s,]+/', (string) $header );
        if ( ! is_array( $parts ) ) {
            return '';
        }
        foreach ( $parts as $part ) {
            if ( 0 === strpos( $part, 'v1=' ) ) {
                return substr( $part, 3 );
            }
        }
        return '';
    }
}
