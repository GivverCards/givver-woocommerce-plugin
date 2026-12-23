<?php
/**
 * CLI checks for the order confirmation after a customer returns from payment (no WordPress required).
 *
 * Run: php tests/order-confirmation.php
 */
define( 'ABSPATH', true );

$GLOBALS['givver_test_transients'] = array();
$GLOBALS['givver_test_orders']     = array();

function __( $text, $domain = 'default' ) {
    return $text;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
}

function absint( $value ) {
    return abs( (int) $value );
}

function nocache_headers() {
}

function get_transient( $key ) {
    return isset( $GLOBALS['givver_test_transients'][ $key ] ) ? $GLOBALS['givver_test_transients'][ $key ] : false;
}

function delete_transient( $key ) {
    unset( $GLOBALS['givver_test_transients'][ $key ] );
    return true;
}

function wc_get_order( $order_id ) {
    return isset( $GLOBALS['givver_test_orders'][ $order_id ] ) ? $GLOBALS['givver_test_orders'][ $order_id ] : false;
}

class Givver_Test_Json_Sent extends Exception {
    public $data;

    public function __construct( $data ) {
        parent::__construct( 'json sent' );
        $this->data = $data;
    }
}

function wp_send_json( $data ) {
    throw new Givver_Test_Json_Sent( $data );
}

abstract class WC_Payment_Gateway {
    public $id;
}

class Givver_Test_Order {
    public $id;
    public $status;
    public $payment_method;
    public $meta = array();

    public function __construct( $id, $status, $payment_method = 'givver_card' ) {
        $this->id             = $id;
        $this->status         = $status;
        $this->payment_method = $payment_method;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_status() {
        return $this->status;
    }

    public function get_payment_method() {
        return $this->payment_method;
    }

    public function is_paid() {
        return in_array( $this->status, array( 'processing', 'completed' ), true );
    }

    public function get_order_key() {
        return 'wc_order_abc123';
    }

    public function get_checkout_order_received_url() {
        return 'https://shop.example/checkout/order-received/' . $this->id . '/?key=wc_order_abc123';
    }

    public function get_meta( $key ) {
        return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
    }

    public function delete_meta_data( $key ) {
        unset( $this->meta[ $key ] );
    }

    public function save() {
    }
}

require dirname( __DIR__ ) . '/includes/class-givver-logger.php';
require dirname( __DIR__ ) . '/includes/class-givver-api-client.php';
require dirname( __DIR__ ) . '/includes/class-givver-webhook.php';
require dirname( __DIR__ ) . '/includes/class-wc-gateway-givver-base.php';
require dirname( __DIR__ ) . '/includes/class-wc-gateway-givver-card.php';

$failed = 0;

function givver_assert( $ok, $label ) {
    global $failed;
    if ( $ok ) {
        echo "ok  $label\n";
        return;
    }
    $failed++;
    echo "FAIL  $label\n";
}

function givver_poll( $order ) {
    $GLOBALS['givver_test_orders']     = array( $order->get_id() => $order );
    $GLOBALS['givver_test_transients'] = array( 'givver_return_poll_' . $order->get_id() => 1 );
    $order->meta['_givver_pending_confirm'] = 'yes';
    $_GET = array( 'order_id' => (string) $order->get_id(), 'from_popup' => '1' );

    $gateway = ( new ReflectionClass( 'WC_Gateway_Givver_Card' ) )->newInstanceWithoutConstructor();
    try {
        $gateway->ajax_order_status();
    } catch ( Givver_Test_Json_Sent $sent ) {
        return $sent->data;
    }
    return null;
}

$order = new Givver_Test_Order( 571, 'failed' );
$data  = givver_poll( $order );
givver_assert( false === $data['completed'], 'a failed order from an earlier attempt is not reported as completed' );
givver_assert( false !== get_transient( 'givver_return_poll_571' ), 'a failed order keeps the poll window open' );
givver_assert( 'yes' === $order->get_meta( '_givver_pending_confirm' ), 'a failed order keeps the pending confirmation' );

$order = new Givver_Test_Order( 572, 'processing' );
$data  = givver_poll( $order );
givver_assert( true === $data['completed'], 'a paid order is reported as completed' );
givver_assert( false === get_transient( 'givver_return_poll_572' ), 'a paid order closes the poll window' );
givver_assert( '' === $order->get_meta( '_givver_pending_confirm' ), 'a paid order clears the pending confirmation' );

$popup = file_get_contents( dirname( __DIR__ ) . '/includes/class-wc-gateway-givver-card.php' );
givver_assert( false === strpos( $popup, 'data.failed' ), 'the popup does not stop waiting on a failed status' );

$received = 'https://shop.example/checkout/order-received/573/?key=wc_order_abc123';
givver_assert(
    $received === WC_Gateway_Givver_Card::paid_order_received_url( new Givver_Test_Order( 573, 'processing' ), 'wc_order_abc123' ),
    'the pay page of a paid Givver order leads to the order received page'
);
givver_assert(
    '' === WC_Gateway_Givver_Card::paid_order_received_url( new Givver_Test_Order( 573, 'processing' ), 'wc_order_other1' ),
    'a wrong order key gets no order received page'
);
givver_assert(
    '' === WC_Gateway_Givver_Card::paid_order_received_url( new Givver_Test_Order( 573, 'processing' ), '' ),
    'a missing order key gets no order received page'
);
givver_assert(
    '' === WC_Gateway_Givver_Card::paid_order_received_url( new Givver_Test_Order( 573, 'failed' ), 'wc_order_abc123' ),
    'an unpaid order stays on the pay page'
);
givver_assert(
    '' === WC_Gateway_Givver_Card::paid_order_received_url( new Givver_Test_Order( 573, 'processing', 'stripe' ), 'wc_order_abc123' ),
    'an order of another gateway is left alone'
);
givver_assert(
    '' === WC_Gateway_Givver_Card::paid_order_received_url( false, 'wc_order_abc123' ),
    'an unknown order is left alone'
);

if ( $failed > 0 ) {
    echo "\n$failed check(s) failed\n";
    exit( 1 );
}
echo "\nAll checks passed\n";
