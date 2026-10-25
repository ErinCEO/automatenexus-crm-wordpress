<?php
/**
 * Registered customers to the CRM, as people: when they register and when
 * their account or addresses are saved (docs/crm-contract.md, `customer`).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Log;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Customers.
 */
final class Customers {

	/**
	 * Customers changed in this request.
	 *
	 * @var array<int,bool>
	 */
	private static $touched = array();

	/**
	 * Hooks the customer changes.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'touch' ), 20 );
		add_action( 'woocommerce_update_customer', array( __CLASS__, 'touch' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'touch' ), 20 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
	}

	/**
	 * Notes that a customer changed.
	 *
	 * @param int $user_id The account.
	 * @return void
	 */
	public static function touch( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			self::$touched[ $user_id ] = true;
		}
	}

	/**
	 * The customers changed in this request, queued.
	 *
	 * @return void
	 */
	public static function flush() {
		if ( ! self::$touched ) {
			return;
		}
		$touched       = array_keys( self::$touched );
		self::$touched = array();
		if ( ! Store::sends( 'customers' ) ) {
			return;
		}
		$queued = false;
		foreach ( $touched as $user_id ) {
			try {
				$queued = self::queue( $user_id ) > 0 || $queued;
			} catch ( \Throwable $e ) {
				Log::error( sprintf( 'Customer %d was not queued: %s', $user_id, $e->getMessage() ) );
			}
		}
		if ( $queued ) {
			Scheduler::send_at( time() );
		}
	}

	/**
	 * Whether an account is a store customer (not someone who runs the site).
	 *
	 * @param \WP_User|false $user The account.
	 * @return bool
	 */
	public static function is_customer( $user ) {
		if ( ! $user instanceof \WP_User ) {
			return false;
		}
		if ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' ) ) {
			return false;
		}
		return in_array( 'customer', (array) $user->roles, true ) || (bool) get_user_meta( $user->ID, 'paying_customer', true );
	}

	/**
	 * Queues one customer.
	 *
	 * @param int $user_id The account.
	 * @return int The queue row, 0 when nothing was queued.
	 */
	public static function queue( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! self::is_customer( $user ) ) {
			return 0;
		}
		$data = self::build( new \WC_Customer( $user_id ) );
		if ( '' === $data['email'] ) {
			return 0;
		}
		$customer = new \WC_Customer( $user_id );
		$modified = Store::iso( $customer->get_date_modified() ? $customer->get_date_modified() : $customer->get_date_created() );
		$modified = $modified ? $modified : gmdate( 'Y-m-d\TH:i:s\Z' );
		return Queue::add(
			array(
				'id'          => 'customer:' . $user_id . ':' . $modified . ':' . substr( md5( (string) wp_json_encode( $data ) ), 0, 8 ),
				'type'        => 'customer',
				'occurred_at' => $modified,
				'data'        => $data,
			),
			array(
				'object_key' => 'customer:' . $user_id,
				'label'      => 'customer',
				'summary'    => array(
					'name'  => trim( $data['first_name'] . ' ' . $data['last_name'] ),
					'email' => $data['email'],
				),
				'coalesce'   => true,
			)
		);
	}

	/**
	 * A customer as the CRM takes it.
	 *
	 * @param \WC_Customer $customer The customer.
	 * @return array
	 */
	public static function build( \WC_Customer $customer ) {
		$email = (string) $customer->get_email();
		if ( '' === $email ) {
			$email = (string) $customer->get_billing_email();
		}
		$first = (string) $customer->get_first_name();
		$last  = (string) $customer->get_last_name();
		return array(
			'id'         => (int) $customer->get_id(),
			'email'      => $email,
			'first_name' => '' !== $first ? $first : (string) $customer->get_billing_first_name(),
			'last_name'  => '' !== $last ? $last : (string) $customer->get_billing_last_name(),
			'phone'      => (string) $customer->get_billing_phone(),
			'company'    => (string) $customer->get_billing_company(),
			'billing'    => array(
				'address_1' => (string) $customer->get_billing_address_1(),
				'address_2' => (string) $customer->get_billing_address_2(),
				'city'      => (string) $customer->get_billing_city(),
				'state'     => (string) $customer->get_billing_state(),
				'postcode'  => (string) $customer->get_billing_postcode(),
				'country'   => (string) $customer->get_billing_country(),
			),
			'created_at' => Store::iso( $customer->get_date_created() ),
		);
	}
}
