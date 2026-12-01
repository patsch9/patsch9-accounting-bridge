<?php
/** Shared WooCommerce workflow with all four plugins; no external writes. */
use Patsch9\Orderdate\Plugin;
use Patsch9\Orderdate\Rules;
use Patsch9\Orderdate\Blocks;
use Patsch9\Orderdate\PickupManager;
use Patsch9\Orderdate\OrderDeadline;
use PATSCH9FS\ProductData;
use PATSCH9FS\Checkout;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'P9_FAMILY_TESTS' ) ) {
    throw new RuntimeException( 'Disposable family test installation required.' );
}
foreach ( array( Plugin::class, ProductData::class, RMWC_Plugin::class, PATSACBR_Queue_Handler::class ) as $class ) {
    if ( ! class_exists( $class ) ) { throw new RuntimeException( 'Missing family plugin: ' . $class ); }
}
global $wpdb;
$checks = 0;
$assert = static function ( $ok, $message ) use ( &$checks ) {
    if ( ! $ok ) { throw new RuntimeException( $message ); }
    ++$checks;
};
$rejects = static function ( $callback ) {
    try { $callback(); } catch ( Throwable $error ) { return true; }
    return false;
};
$mail = static fn() => true;
$http = static fn() => new WP_Error( 'p9_test_http_blocked', 'All external HTTP is blocked during this fixture.' );
add_filter( 'pre_wp_mail', $mail );
add_filter( 'pre_http_request', $http );
$products = array();
$order = null;
$refund = null;
$old_post = $_POST;
$settings = get_option( 'p9od_settings', null );
try {
    wc_load_cart();
    WC()->cart->empty_cart();
    update_option( 'p9od_settings', array( 'horizon' => 30, 'blocked' => array(), 'time_windows' => array() ) );
    update_option( 'patsacbr_invoice_on_payment', 'pickup' );
    update_option( 'patsacbr_payment_scope', 'all' );
    $food = new WC_Product_Simple();
    $food->set_name( 'Family cake fixture' );
    $food->set_status( 'publish' );
    $food->set_regular_price( 10 );
    $food->update_meta_data( Plugin::META, Rules::normalize( array( 'mode' => 'checkout', 'weekdays' => range( 1, 7 ) ), wp_timezone() ) );
    $data = ProductData::defaults();
    $data['enabled'] = true;
    $data['ingredients'] = 'Sugar';
    $data['withdrawal_ack'] = true;
    $data['review_hash'] = ProductData::fingerprint( $data );
    $food->update_meta_data( ProductData::META, $data );
    $food->update_meta_data( ProductData::WITHDRAWAL_META, 'yes' );
    $food->save();
    $products[] = $food;
    $assert( (bool) WC()->cart->add_to_cart( $food->get_id() ), 'A food product with checkout pickup rules enters the shared cart.' );
    $assert( Checkout::cart_data()['requires_ack'], 'Food confirmation remains required alongside pickup extension data.' );
    $order = wc_create_order();
    $order->set_currency( 'EUR' );
    $order->set_payment_method( 'p9od_pay_on_pickup' );
    $food_item_id = $order->add_product( $food );
    $order->calculate_totals();
    $order->save();
    $request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
    $assert( $rejects( static fn() => Blocks::checkout( $order, $request ) ), 'Manipulated Store API checkout cannot omit a pickup date.' );
    $assert( $rejects( static fn() => Checkout::handle_block_acknowledgement( $order, $request ) ), 'Manipulated Store API checkout cannot omit food confirmation.' );
    $dates = Plugin::dates( Plugin::checkout_rules() );
    $request->set_param( 'extensions', array( Blocks::NS => array( 'date' => $dates[0], 'time' => '' ) ) );
    Blocks::checkout( $order, $request );
    $fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
    $fields->persist_field_for_order( 'patsch9-foodsettings/withdrawal-ack', true, $order, 'other', false );
    Checkout::handle_block_acknowledgement( $order, $request );
    $item = $order->get_item( $food_item_id );
    \PATSCH9FS\Frontend::snapshot( $item );
    $item->save();
    $snapshot = $item->get_meta( '_patsch9fs_food_snapshot', true );
    $assert( $snapshot && ! isset( $snapshot['recipe'], $snapshot['yield'] ), 'Food snapshot retains the public declaration without private recipe quantities.' );
    $assert( $dates[0] === $item->get_meta( Plugin::DATE, true ), 'Pickup metadata survives food snapshot creation.' );

    $rental = new WC_Product_Simple();
    $rental->set_name( 'Family rental fixture' );
    $rental->set_status( 'publish' );
    $rental->set_regular_price( 10 );
    $rental->save();
    $products[] = $rental;
    foreach ( array( '_rmwc_rental_enabled' => 'yes', '_rmwc_capacity' => 1, '_rmwc_allow_pickup' => 'yes' ) as $key => $value ) {
        update_post_meta( $rental->get_id(), $key, $value );
    }
    $rental_item_id = $order->add_product( $rental );
    $rental_item = $order->get_item( $rental_item_id );
    $rental_item->update_meta_data( '_rmwc_rental_data', array( 'product_id' => $rental->get_id(), 'start' => current_datetime()->modify( '+10 days' )->format( 'Y-m-d' ), 'end' => current_datetime()->modify( '+12 days' )->format( 'Y-m-d' ) ) );
    $rental_item->save();
    $deposit = new WC_Order_Item_Fee();
    $deposit->set_name( 'Deposit' );
    $deposit->set_total( 2 );
    $deposit->update_meta_data( '_rmwc_deposit', 'yes' );
    $order->add_item( $deposit );
    $order->calculate_totals();
    $order->update_status( 'on-hold' );
    $order->update_status( PickupManager::READY );
    $order->payment_complete( 'family-offline-confirmation' );
    $order = wc_get_order( $order->get_id() );
    $assert( $order->get_date_paid() && $order->has_status( PickupManager::READY ), 'Offline payment preserves the ready-for-pickup stage.' );
    $order->update_status( PickupManager::COLLECTED );
    $queued = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND action='create_invoice'", $wpdb->prefix . 'patsacbr_queue', $order->get_id() ) );
    $assert( 1 === $queued, 'The shared pickup/payment workflow creates exactly one invoice queue item.' );
    $reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND status='reserved'", $wpdb->prefix . 'rmwc_bookings', $order->get_id() ) );
    $assert( 1 === $reserved, 'Rental stock remains reserved alongside food and pickup data.' );
    $order->update_meta_data( '_patsacbr_lexware_invoice_id', '12345678-1234-4234-8234-123456789abc' );
    $order->save();
    $refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 1, 'refund_payment' => false, 'restock_items' => false ) );
    $assert( ! is_wp_error( $refund ) && ! wc_get_order( $order->get_id() )->has_status( 'refunded' ), 'A partial refund does not turn the entire mixed order into a full refund.' );
    $voids = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND action='void_invoice'", $wpdb->prefix . 'patsacbr_queue', $order->get_id() ) );
    $assert( 0 === $voids, 'A partial refund does not queue a full invoice cancellation.' );
    $food->update_meta_data( OrderDeadline::META, time() - 1 );
    $food->save();
    $errors = new WP_Error();
    OrderDeadline::store_cart_errors( $errors );
    $assert( $errors->has_errors(), 'An expired deadline still blocks a cart containing food and pickup fields.' );
    $order->update_status( 'cancelled' );
    $reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND status='reserved'", $wpdb->prefix . 'rmwc_bookings', $order->get_id() ) );
    $assert( 0 === $reserved, 'Cancellation releases mixed-order rental reservations.' );
} finally {
    if ( WC()->cart ) { WC()->cart->empty_cart(); }
    if ( $refund instanceof WC_Order_Refund ) { $refund->delete( true ); }
    if ( $order ) {
        $wpdb->delete( $wpdb->prefix . 'patsacbr_queue', array( 'order_id' => $order->get_id() ), array( '%d' ) );
        $wpdb->delete( $wpdb->prefix . 'rmwc_bookings', array( 'order_id' => $order->get_id() ), array( '%d' ) );
        $order->delete( true );
    }
    foreach ( $products as $product ) { $product->delete( true ); }
    null === $settings ? delete_option( 'p9od_settings' ) : update_option( 'p9od_settings', $settings );
    $_POST = $old_post;
    remove_filter( 'pre_wp_mail', $mail );
    remove_filter( 'pre_http_request', $http );
}
WP_CLI::success( "Plugin family: $checks checks passed." );
