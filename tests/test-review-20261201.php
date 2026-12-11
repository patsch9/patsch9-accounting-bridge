<?php
/** Real DB/CRUD with intercepted HTTP; never contacts Lexware or sends mail. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'PATSACBR_RUN_UPGRADE_TESTS' ) ) {
    throw new RuntimeException( 'Disposable database required.' );
}
global $wpdb;
$checks = 0;
$check = static function ( $ok, $message ) use ( &$checks ) {
    if ( ! $ok ) { throw new RuntimeException( $message ); }
    ++$checks;
};
$saved = array();
foreach ( array( 'patsacbr_invoice_on_payment', 'patsacbr_payment_scope', 'patsacbr_payment_methods', 'patsacbr_auto_sync_contacts', 'patsacbr_finalize_immediately', 'patsacbr_email_on_error', 'patsacbr_auto_send_email', 'patsacbr_api_key', 'patsacbr_invoice_reconciliation_cutoff' ) as $key ) {
    $saved[ $key ] = get_option( $key, null );
}
$order = wc_create_order();
$product = new WC_Product_Simple();
$product->set_name( 'Accounting review fixture' );
$product->set_regular_price( 10 );
$product->save();
$mail = static fn() => true;
add_filter( 'pre_wp_mail', $mail );
try {
    update_option( 'patsacbr_email_on_error', 'no' );
    update_option( 'patsacbr_auto_send_email', 'no' );
    update_option( 'patsacbr_auto_sync_contacts', 'no' );
    update_option( 'patsacbr_finalize_immediately', 'no' );
    update_option( 'patsacbr_invoice_reconciliation_cutoff', 1 );
    $secret = PATSACBR_Secrets::encrypt( 'review-key', 'patsacbr_review_secret' );
    $check( ! is_wp_error( $secret ) && ! str_contains( $secret, 'review-key' ), 'Stored secret is encrypted.' );
    update_option( 'patsacbr_review_secret', $secret, false );
    $check( 'review-key' === PATSACBR_Secrets::read( 'patsacbr_review_secret' ), 'Encrypted secret decrypts on its original installation/option.' );
    update_option( 'patsacbr_review_wrong_option', $secret, false );
    $check( '' === PATSACBR_Secrets::read( 'patsacbr_review_wrong_option' ), 'Ciphertext copied to another option fails authentication.' );

    $client = new PATSACBR_API_Client();
    ( new ReflectionProperty( $client, 'api_key' ) )->setValue( $client, 'review-test-token-1234567890' );
    $request = new ReflectionMethod( $client, 'request' );
    $calls = 0;
    $rate_limit = static function () use ( &$calls ) {
        ++$calls;
        return array( 'response' => array( 'code' => 429 ), 'headers' => array( 'retry-after' => '120' ), 'body' => '{}' );
    };
    add_filter( 'pre_http_request', $rate_limit );
    $started = microtime( true );
    $result = $request->invoke( $client, 'POST', 'invoices', array() );
    remove_filter( 'pre_http_request', $rate_limit );
    $check( is_wp_error( $result ) && 120 === $result->get_error_data()['retry_after'], '429 carries Retry-After to the queue.' );
    $check( 1 === $calls && microtime( true ) - $started < 5, '429 returns without blocking retries.' );

    $order->set_currency( 'EUR' );
    $order->set_payment_method( 'p9od_pay_on_pickup' );
    $order->set_status( 'on-hold' );
    $order->set_date_paid( time() );
    $order->set_address( array( 'first_name' => 'Test', 'last_name' => 'Customer', 'country' => 'DE', 'email' => 'test@example.org' ), 'billing' );
    $order->add_product( $product );
    $order->calculate_totals();
    $order->save();
    update_option( 'patsacbr_invoice_on_payment', 'pickup' );
    update_option( 'patsacbr_payment_scope', 'selected' );
    update_option( 'patsacbr_payment_methods', array( 'paypal' ) );
    $integration = PATSACBR_WooCommerce_Integration::get_instance();
    $integration->handle_payment_complete( $order->get_id() );
    $table = $wpdb->prefix . 'patsacbr_queue';
    $count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id=%d', $table, $order->get_id() ) );
    $check( 0 === $count(), 'Payment trigger respects excluded payment methods.' );
    update_option( 'patsacbr_payment_scope', 'all' );
    $integration->handle_payment_complete( $order->get_id() );
    $integration->handle_payment_complete( $order->get_id() );
    $check( 1 === $count(), 'Confirmed pickup payment creates one deduplicated queue item.' );

    $cancel_during_post = static function ( $preempt, $args, $url ) use ( $order ) {
        if ( 'POST' === $args['method'] && str_contains( $url, '/invoices' ) ) {
            $concurrent = wc_get_order( $order->get_id() );
            $concurrent->update_status( 'cancelled' );
            return array( 'response' => array( 'code' => 201 ), 'headers' => array(), 'body' => wp_json_encode( array( 'id' => '12345678-1234-4234-8234-123456789abc' ) ) );
        }
        return new WP_Error( 'unexpected_test_http', 'Unexpected request blocked by test.' );
    };
    add_filter( 'pre_http_request', $cancel_during_post, 10, 3 );
    // Test key is never transmitted: every HTTP request is intercepted above.
    update_option( 'patsacbr_api_key', 'review-test-token-1234567890' );
    $created = PATSACBR_Queue_Handler::process_order_action( $order->get_id(), 'create_invoice' );
    remove_filter( 'pre_http_request', $cancel_during_post, 10 );
    $check( ! is_wp_error( $created ), 'Invoice creation with concurrent cancellation completes locally.' . ( is_wp_error( $created ) ? ' ' . $created->get_error_code() . ': ' . $created->get_error_message() : '' ) );
    $credits = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND action='void_invoice' AND status='pending'", $table, $order->get_id() ) );
    $check( 1 === $credits, 'Fresh post-request status queues a compensating credit for concurrent cancellation.' );
} finally {
    remove_filter( 'pre_http_request', $rate_limit ?? '__return_false' );
    remove_filter( 'pre_http_request', $cancel_during_post ?? '__return_false', 10 );
    remove_filter( 'pre_wp_mail', $mail );
    $wpdb->delete( $wpdb->prefix . 'patsacbr_queue', array( 'order_id' => $order->get_id() ), array( '%d' ) );
    $order->delete( true );
    $product->delete( true );
    delete_option( 'patsacbr_review_secret' );
    delete_option( 'patsacbr_review_wrong_option' );
    foreach ( $saved as $key => $value ) {
        null === $value ? delete_option( $key ) : update_option( $key, $value );
    }
}
WP_CLI::success( "Accounting review: $checks checks passed." );
