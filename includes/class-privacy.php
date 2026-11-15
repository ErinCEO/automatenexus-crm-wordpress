<?php
/**
 * WordPress's personal data tools (Tools, Export Personal Data and Erase Personal
 * Data): what this plugin keeps of a person on the site (their left carts and
 * the log of what went to the CRM for their orders, account and form entries)
 * is exported and erased with the rest. What the CRM already has stays there,
 * to be erased in the CRM.
 *
 * An order WooCommerce anonymizes is not sent again: it would reach the CRM as
 * a person called "deleted@site.invalid".
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

use AutomateNexus\CRM\Woo\Order_Payload;
use AutomateNexus\CRM\Woo\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Personal data export and erasure.
 */
final class Privacy {

	const ID = 'automatenexus-crm';

	/**
	 * Hooks the exporter, the eraser and WooCommerce's order anonymizing.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'before_order_erased' ) );
	}

	/**
	 * The plugin's exporter.
	 *
	 * @param array $exporters The exporters.
	 * @return array
	 */
	public static function exporters( $exporters ) {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'AutomateNexus CRM', 'automatenexus-crm' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * The plugin's eraser.
	 *
	 * @param array $erasers The erasers.
	 * @return array
	 */
	public static function erasers( $erasers ) {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'AutomateNexus CRM', 'automatenexus-crm' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * What the plugin keeps of one person.
	 *
	 * @param string $email Their email address.
	 * @return array{data:array,done:bool}
	 */
	public static function export( $email ) {
		$email = sanitize_email( (string) $email );
		$data  = array();
		if ( '' === $email ) {
			return array(
				'data' => $data,
				'done' => true,
			);
		}

		foreach ( self::carts( $email ) as $cart ) {
			$contents = json_decode( (string) $cart->contents, true );
			$products = array();
			foreach ( is_array( $contents ) && isset( $contents['items'] ) && is_array( $contents['items'] ) ? $contents['items'] : array() as $item ) {
				if ( is_array( $item ) && isset( $item['name'] ) && is_scalar( $item['name'] ) ) {
					$products[] = (string) $item['name'];
				}
			}
			$data[] = array(
				'group_id'    => 'ancrm-carts',
				'group_label' => __( 'Left carts (AutomateNexus CRM)', 'automatenexus-crm' ),
				'item_id'     => 'ancrm-cart-' . (int) $cart->id,
				'data'        => array(
					array(
						'name'  => __( 'Email address', 'automatenexus-crm' ),
						'value' => (string) $cart->email,
					),
					array(
						'name'  => __( 'Name', 'automatenexus-crm' ),
						'value' => trim( $cart->first_name . ' ' . $cart->last_name ),
					),
					array(
						'name'  => __( 'Phone', 'automatenexus-crm' ),
						'value' => (string) $cart->phone,
					),
					array(
						'name'  => __( 'Products', 'automatenexus-crm' ),
						'value' => implode( ', ', $products ),
					),
					array(
						'name'  => __( 'Total', 'automatenexus-crm' ),
						'value' => trim( $cart->total . ' ' . $cart->currency ),
					),
					array(
						'name'  => __( 'Last changed', 'automatenexus-crm' ),
						'value' => (string) $cart->updated_at,
					),
				),
			);
		}

		foreach ( self::log_rows( $email ) as $row ) {
			$summary = json_decode( (string) $row->summary, true );
			$parts   = array();
			foreach ( is_array( $summary ) ? $summary : array() as $key => $value ) {
				if ( 'hash' !== $key && is_scalar( $value ) && '' !== (string) $value && ! is_bool( $value ) ) {
					$parts[] = (string) $value;
				}
			}
			$data[] = array(
				'group_id'    => 'ancrm-log',
				'group_label' => __( 'Sent to AutomateNexus CRM', 'automatenexus-crm' ),
				'item_id'     => 'ancrm-log-' . (int) $row->id,
				'data'        => array(
					array(
						'name'  => __( 'What', 'automatenexus-crm' ),
						'value' => (string) $row->type,
					),
					array(
						'name'  => __( 'Details', 'automatenexus-crm' ),
						'value' => implode( ', ', $parts ),
					),
					array(
						'name'  => __( 'Status', 'automatenexus-crm' ),
						'value' => (string) $row->status,
					),
					array(
						'name'  => __( 'When', 'automatenexus-crm' ),
						'value' => (string) $row->created_at,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases what the plugin keeps of one person; nothing of theirs that still waits is sent.
	 *
	 * @param string $email Their email address.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email ) {
		global $wpdb;
		$email   = sanitize_email( (string) $email );
		$removed = 0;
		if ( '' !== $email ) {
			$carts = wp_list_pluck( self::carts( $email ), 'id' );
			$rows  = wp_list_pluck( self::log_rows( $email ), 'id' );
			foreach ( array(
				Installer::carts_table()  => $carts,
				Installer::events_table() => $rows,
			) as $table => $ids ) {
				$ids = array_map( 'intval', $ids );
				if ( ! $ids ) {
					continue;
				}
				$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own tables; $in is a list of %d placeholders.
				$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in)", array_merge( array( $table ), $ids ) ) );
			}
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array( __( 'What AutomateNexus CRM already has of this person stays in the CRM: erase them there too.', 'automatenexus-crm' ) ),
			'done'           => true,
		);
	}

	/**
	 * WooCommerce is about to anonymize an order: its visit and Meta browser cookies go, and what
	 * of it still waits to be sent is not sent.
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function before_order_erased( $order ) {
		global $wpdb;
		if ( ! $order instanceof \WC_Order || ! class_exists( Orders::class ) ) {
			return;
		}
		$order->delete_meta_data( Order_Payload::META_VISIT );
		$order->delete_meta_data( Order_Payload::META_BROWSER );
		Orders::save_own_meta( $order, array() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', message = %s, payload = NULL, updated_at = %s WHERE object_key = %s AND status IN ('queued', 'sending')", Installer::events_table(), __( 'Not sent: the order\'s personal data was erased.', 'automatenexus-crm' ), Queue::now(), 'order:' . $order->get_id() ) );
	}

	/**
	 * One person's left carts.
	 *
	 * @param string $email Their email address.
	 * @return object[]
	 */
	private static function carts( $email ) {
		global $wpdb;
		if ( ! self::table_exists( Installer::carts_table() ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', Installer::carts_table(), $email ) );
	}

	/**
	 * The log rows about one person: their orders, their account and their form entries.
	 *
	 * @param string $email Their email address.
	 * @return object[]
	 */
	private static function log_rows( $email ) {
		global $wpdb;
		$keys = array();
		if ( function_exists( 'wc_get_orders' ) ) {
			foreach ( (array) wc_get_orders(
				array(
					'billing_email' => $email,
					'type'          => 'shop_order',
					'limit'         => -1,
					'return'        => 'ids',
				)
			) as $order_id ) {
				$keys[] = 'order:' . (int) $order_id;
			}
		}
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$keys[] = 'customer:' . (int) $user->ID;
		}
		$like = '%' . $wpdb->esc_like( $email ) . '%';
		$rows = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE summary LIKE %s OR payload LIKE %s', Installer::events_table(), $like, $like ) ) as $row ) {
			$rows[ (int) $row->id ] = $row;
		}
		if ( $keys ) {
			$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; $in is a list of %s placeholders.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE object_key IN ($in)", array_merge( array( Installer::events_table() ), $keys ) ) ) as $row ) {
				$rows[ (int) $row->id ] = $row;
			}
		}
		return array_values( $rows );
	}

	/**
	 * Whether one of the plugin's tables is there (the carts table comes with WooCommerce).
	 *
	 * @param string $table The table.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off check on the plugin's own table.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
