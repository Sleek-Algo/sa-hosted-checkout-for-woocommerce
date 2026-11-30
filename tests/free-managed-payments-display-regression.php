<?php
/** Display-only tests for verified customer tax; no WordPress/database/provider. */
namespace SAHCFWC\Classes {
	class SAHCFWC_Managed_Payments_Completion { public static function validate_final_order( $o, $ledger ) { return $o->valid; } }
	class SAHCFWC_Money { public static function multiplier( $currency ) { return 'jpy' === $currency ? 1 : ( 'kwd' === $currency ? 1000 : 100 ); } }
}
namespace {
	use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting as Accounting;
	function __( $text, $domain = '' ) { return $text; }
	function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
	function wc_price( $amount, $args ) { return $args['currency'] . ' ' . $amount; }
	function get_option( $key, $default = '' ) { return $GLOBALS['tax_display'] ?? $default; }
	function sanitize_title( $s ) { return strtolower( $s ); }
	class WC_Order {
		public $valid = true, $managed = true, $refund = 0, $ledger, $calls = array();
		public function __construct() { $this->ledger = array( 'version' => 1, 'currency' => 'usd', 'session_id' => 'cs_fixture', 'subtotal_minor' => 1000, 'tax_minor' => 200, 'total_minor' => 1200 ); }
		public function get_type() { return 'shop_order'; } public function get_payment_method() { return 'sahcfwc_stripe_checkout'; }
		public function get_meta( $key, $single = true ) {
			if ( 'sahcfwc_payment_model' === $key ) { return $this->managed ? 'managed' : ''; }
			if ( 'sahcfwc_mp_final_ledger' === $key ) { return $this->ledger; }
			if ( 'sahcfwc_mp_finalized_session_id' === $key ) { return 'cs_fixture'; } return '';
		}
		public function get_tax_totals() { return array( 'SAHCFWC-MANAGED-PAYMENTS' => (object) array() ); }
		public function get_total_refunded() { return $this->refund; }
		public function get_formatted_order_total( $mode ) { $this->calls[] = $mode; return $this->refund ? '<del>USD 12.00</del><ins>USD 10.00</ins>' : 'USD 12.00'; }
	}
	require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-accounting.php';
	$assertions = 0;
	function check( $pass, $message ) { ++$GLOBALS['assertions']; if ( ! $pass ) { throw new \RuntimeException( $message ); } }
	function capture( $fn ) { ob_start(); try { $fn(); return ob_get_contents(); } finally { ob_end_clean(); } }
	$o = new WC_Order();
	$base = array( 'cart_subtotal' => array( 'label' => 'Subtotal:', 'value' => 'USD 12.00' ), 'discount' => array( 'label' => 'Discount:', 'value' => '-USD 2.00' ), 'order_total' => array( 'label' => 'Total:', 'value' => 'USD 12.00' ), 'custom' => array( 'label' => 'Reference:', 'value' => 'kept' ) );
	$original_ledger = $o->ledger;
	$rows = Accounting::customer_totals( $base, $o, 'excl' );
	check( 'USD 2.00' === $rows['sahcfwc_customer_tax']['value'], 'Tax-disabled exclusive order hides tax.' );
	check( array_keys( $rows ) === array( 'cart_subtotal', 'discount', 'sahcfwc_customer_tax', 'order_total', 'custom' ), 'Tax inserted in wrong position.' );
	check( $rows['cart_subtotal'] === $base['cart_subtotal'] && $rows['discount'] === $base['discount'] && $rows['order_total'] === $base['order_total'] && $rows['custom'] === $base['custom'], 'Other display rows changed.' );
	foreach ( array( 'tax', 'sahcfwc-managed-payments', 'arbitrary_tax_key' ) as $key ) {
		$input = $base; $input[$key] = array( 'label' => 'Tax', 'value' => 'USD 2.00' ); if ( 'arbitrary_tax_key' === $key ) { $input[$key]['type'] = 'tax'; }
		$out = Accounting::customer_totals( $input, $o, 'excl' ); check( ! isset( $out[$key] ) && isset( $out['sahcfwc_customer_tax'] ), 'Native tax duplicated.' );
	}
	$inclusive = $base; $inclusive['cart_subtotal']['value'] = 'USD 14.00'; $inclusive['order_total']['value'] .= ' old included tax';
	$rows = Accounting::customer_totals( $inclusive, $o, 'incl' );
	check( ! isset( $rows['sahcfwc_customer_tax'] ) && false !== strpos( $rows['order_total']['value'], '(includes USD 2.00 customer tax)' ), 'Inclusive tax was hidden or added twice.' );
	check( false === strpos( $rows['order_total']['value'], 'old included tax' ) && 'USD 14.00' === $rows['cart_subtotal']['value'], 'Inclusive native subtotal or duplicate annotation changed.' );
	check( array( 'excl' ) === $o->calls, 'Native refunded total formatting used wrong tax mode.' );
	$GLOBALS['tax_display'] = 'incl'; check( Accounting::customer_totals( $inclusive, $o, '' ) === $rows, 'Default inclusive mode ignored.' );
	$o->refund = 2;
	$rows = Accounting::customer_totals( $base, $o, 'incl' );
	check( false !== strpos( $rows['order_total']['value'], '<del>USD 12.00</del><ins>USD 10.00</ins>' ), 'Refund strike-through lost.' );
	check( false !== strpos( $rows['order_total']['value'], 'original customer tax before refunds' ) && false === strpos( $rows['order_total']['value'], '(includes' ), 'Refund tax allocation was implied.' );
	$rows = Accounting::customer_totals( $base, $o, 'excl' ); check( 'Original customer tax (before refunds):' === $rows['sahcfwc_customer_tax']['label'], 'Original refund tax not labeled.' );
	$o->managed = false; check( $base === Accounting::customer_totals( $base, $o, 'excl' ), 'Standard checkout display changed.' );
	$o->managed = true; $o->valid = false; check( $base === Accounting::customer_totals( $base, $o, 'excl' ), 'Unverified ledger displayed as verified.' );
	$o->valid = true; $o->ledger['tax_minor'] = 0; check( $base === Accounting::customer_totals( $base, $o, 'excl' ), 'Zero tax fabricated a tax charge.' );
	$o->ledger = $original_ledger; $o->ledger['currency'] = 'jpy'; $rows = Accounting::customer_totals( $base, $o, 'excl' ); check( 'JPY 200' === $rows['sahcfwc_customer_tax']['value'], 'Zero-decimal customer tax rendered wrong.' );
	$o->ledger = $original_ledger; Accounting::customer_totals( $base, $o, 'incl' ); check( $o->ledger === $original_ledger, 'Display mutated customer ledger.' );
	$o->ledger['presentment'] = array( 'currency' => 'pkr', 'amount_minor' => 319808 );
	$notice = capture( function () use ( $o ) { Accounting::customer_notice( $o ); } );
	check( false !== strpos( $notice, 'The original payment was presented as PKR 3198.08. This order is recorded in USD.' ), 'Verified presentment not explained to customer.' );
	check( false !== strpos( $notice, 'not a tax invoice' ), 'Original tax-document disclosure lost.' );
	foreach ( array( false, true ) as $plain ) {
		$email = capture( function () use ( $o, $plain ) { Accounting::email_notice( $o, false, $plain ); } );
		check( false !== strpos( $email, 'PKR 3198.08' ) && false !== strpos( $email, 'recorded in USD' ), 'Email lost presentment currency explanation.' );
		if ( $plain ) { check( false === strpos( $email, '<' ), 'HTML leaked into plain email.' ); }
	}
	foreach ( array( null, array(), array( 'currency' => 'usd', 'amount_minor' => 1200 ), array( 'currency' => '<x>', 'amount_minor' => 1 ),
		array( 'currency' => 'pkr', 'amount_minor' => 0 ), array( 'currency' => 'pkr', 'amount_minor' => -1 ),
		array( 'currency' => 'pkr', 'amount_minor' => 1.0 ), array( 'currency' => 'pkr', 'amount_minor' => '319808' ) ) as $bad ) {
		$o->ledger['presentment'] = $bad; $notice = capture( function () use ( $o ) { Accounting::customer_notice( $o ); } );
		check( false === strpos( $notice, 'original payment was presented' ), 'Invalid or same-currency presentment disclosed.' );
	}
	foreach ( array( array( 'jpy', 3198, 'JPY 3198' ), array( 'kwd', 12345, 'KWD 12.345' ),
		array( 'pkr', PHP_INT_MAX, 'PKR ' . intdiv( PHP_INT_MAX, 100 ) . '.' . str_pad( (string) ( PHP_INT_MAX % 100 ), 2, '0', STR_PAD_LEFT ) ) ) as $case ) {
		$o->ledger['presentment'] = array( 'currency' => $case[0], 'amount_minor' => $case[1] );
		$notice = capture( function () use ( $o ) { Accounting::customer_notice( $o ); } ); check( false !== strpos( $notice, $case[2] ), 'Presentment scale or integer precision lost.' );
	}
	$o->valid = false; $notice = capture( function () use ( $o ) { Accounting::customer_notice( $o ); } );
	check( false === strpos( $notice, 'original payment was presented' ), 'Unverified presentment disclosed as verified.' );
	$o->valid = true; $o->managed = false; check( '' === capture( function () use ( $o ) { Accounting::customer_notice( $o ); Accounting::email_notice( $o ); } ), 'Standard order presentment display changed.' );
	echo json_encode( array( 'result' => 'passed', 'assertions' => $assertions, 'scope' => 'display-only mocked no database/provider' ), JSON_PRETTY_PRINT ) . PHP_EOL;
}
