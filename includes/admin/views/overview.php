<?php
/**
 * Overview: who connected the site, the forms, booking pages, site chat, Meta
 * pixel and the store's sync; Disconnect.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm Nothing.
 */

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Cache;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Endpoints;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Woo\Counts;

defined( 'ABSPATH' ) || exit;

$ancrm_connection = Connection::connection();
$ancrm_forms      = Cache::list_of( 'forms' );
$ancrm_pages      = Cache::list_of( 'booking_pages' );
$ancrm_tools      = Settings::tools();
$ancrm_messenger  = Connection::messenger();
$ancrm_pixel      = Connection::pixel();
$ancrm_other      = Pixel::other_meta_plugin();

// Who connected it, and when.
$ancrm_when = '';
if ( ! empty( $ancrm_connection['connected_at'] ) ) {
	$ancrm_ts   = strtotime( $ancrm_connection['connected_at'] );
	$ancrm_when = $ancrm_ts ? wp_date( gmdate( 'Y' ) === gmdate( 'Y', $ancrm_ts ) ? 'j F' : 'j F Y', $ancrm_ts ) : '';
}
if ( ! empty( $ancrm_connection['connected_by_name'] ) && '' !== $ancrm_when ) {
	/* translators: 1: a person's name, 2: a date such as "24 October". */
	$ancrm_by = sprintf( __( 'Connected by %1$s on %2$s.', 'automatenexus-crm' ), $ancrm_connection['connected_by_name'], $ancrm_when );
} elseif ( '' !== $ancrm_when ) {
	/* translators: %s: a date such as "24 October". */
	$ancrm_by = sprintf( __( 'Connected on %s.', 'automatenexus-crm' ), $ancrm_when );
} else {
	$ancrm_by = __( 'Connected.', 'automatenexus-crm' );
}

// Site chat.
if ( '' === $ancrm_messenger['key'] ) {
	$ancrm_chat = array( 'wait', __( 'Not set up', 'automatenexus-crm' ), __( 'Set up the site chat in the CRM first.', 'automatenexus-crm' ) );
} elseif ( ! $ancrm_messenger['enabled'] ) {
	$ancrm_chat = array( 'off', __( 'Off in the CRM', 'automatenexus-crm' ), __( 'The site chat is turned off in the CRM.', 'automatenexus-crm' ) );
} elseif ( ! $ancrm_tools['chat'] ) {
	$ancrm_chat = array( 'off', __( 'Off', 'automatenexus-crm' ), __( 'Replies arrive in the CRM.', 'automatenexus-crm' ) );
} elseif ( 'pages' === $ancrm_tools['chat_where'] ) {
	$ancrm_n = count( $ancrm_tools['chat_pages'] );
	/* translators: %s: a number of pages. */
	$ancrm_chat = array( 'on', sprintf( _n( 'On, %s page', 'On, %s pages', $ancrm_n, 'automatenexus-crm' ), number_format_i18n( $ancrm_n ) ), __( 'Replies arrive in the CRM.', 'automatenexus-crm' ) );
} else {
	$ancrm_chat = array( 'on', __( 'On, every page', 'automatenexus-crm' ), __( 'Replies arrive in the CRM.', 'automatenexus-crm' ) );
}

// Meta: the pixel, purchases and leads, each off until the owner turns it on.
if ( '' === $ancrm_pixel['pixel_id'] ) {
	$ancrm_px = array( 'off', __( 'Not available', 'automatenexus-crm' ), __( 'Connect Meta in the CRM to use its pixel, or send it purchases or leads, from this site.', 'automatenexus-crm' ) );
} else {
	if ( '' !== $ancrm_other['name'] ) {
		/* translators: %s: a plugin's name, such as "PixelYourSite". */
		$ancrm_bits = array( sprintf( __( 'No pixel: %s adds one', 'automatenexus-crm' ), $ancrm_other['name'] ) );
	} elseif ( $ancrm_tools['pixel'] ) {
		/* translators: %s: how it waits for visitors, such as "asks Complianz before it loads". */
		$ancrm_bits = array( sprintf( __( 'Pixel on, %s', 'automatenexus-crm' ), Pixel::consent_sentence( true ) ) );
	} else {
		$ancrm_bits = array( __( 'Pixel off', 'automatenexus-crm' ) );
	}
	if ( class_exists( 'WooCommerce' ) ) {
		$ancrm_bits[] = Settings::tool( 'meta_purchases' ) ? __( 'purchases on', 'automatenexus-crm' ) : __( 'purchases off', 'automatenexus-crm' );
	}
	$ancrm_bits[] = $ancrm_tools['meta_leads'] ? __( 'leads on', 'automatenexus-crm' ) : __( 'leads off', 'automatenexus-crm' );
	$ancrm_any    = ( $ancrm_tools['pixel'] && '' === $ancrm_other['name'] ) || $ancrm_tools['meta_leads'] || ( class_exists( 'WooCommerce' ) && Settings::tool( 'meta_purchases' ) );
	$ancrm_px     = array( $ancrm_any ? 'on' : 'off', $ancrm_any ? __( 'On', 'automatenexus-crm' ) : __( 'Off', 'automatenexus-crm' ), Pixel::dataset_label( $ancrm_pixel['pixel_id'] ) . '. ' . implode( ' · ', $ancrm_bits ) . '.' );
}

$ancrm_store = class_exists( 'WooCommerce' ) && current_user_can( 'manage_woocommerce' );
?>
<div class="notice notice-success inline ancrm-notice">
	<p><?php echo esc_html( $ancrm_by ); ?> <a href="<?php echo esc_url( Endpoints::app() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the CRM', 'automatenexus-crm' ); ?></a></p>
</div>

<div class="ancrm-feat">
	<div class="ancrm-fi">
		<div class="ancrm-fi__top">
			<b><?php esc_html_e( 'Forms', 'automatenexus-crm' ); ?></b>
			<?php if ( $ancrm_forms['ok'] ) : ?>
				<?php /* translators: %s: a number of forms. */ ?>
				<span class="ancrm-pill<?php echo $ancrm_forms['items'] ? '' : ' is-off'; ?>"><?php echo esc_html( sprintf( _n( '%s published', '%s published', count( $ancrm_forms['items'] ), 'automatenexus-crm' ), number_format_i18n( count( $ancrm_forms['items'] ) ) ) ); ?></span>
			<?php else : ?>
				<span class="ancrm-pill is-wait"><?php esc_html_e( 'Not loaded', 'automatenexus-crm' ); ?></span>
			<?php endif; ?>
		</div>
		<span class="ancrm-muted">
			<?php
			printf(
				/* translators: 1: the block's name, 2: the shortcode. */
				esc_html__( 'Add one with the %1$s block or %2$s.', 'automatenexus-crm' ),
				'&ldquo;' . esc_html__( 'CRM form', 'automatenexus-crm' ) . '&rdquo;',
				'<code>[automatenexus_form]</code>'
			);
			?>
		</span>
		<button type="button" class="button-link ancrm-link" aria-expanded="false" aria-controls="ancrm-how-forms" data-ancrm-toggle="ancrm-how-forms"><?php esc_html_e( 'How to add a form', 'automatenexus-crm' ); ?></button>
		<div id="ancrm-how-forms" class="ancrm-how" hidden>
			<p><?php esc_html_e( 'In the page editor, add the "CRM form" block and choose the form; it shows the real form as visitors will see it. In a page builder or a widget, paste the form\'s shortcode:', 'automatenexus-crm' ); ?></p>
			<?php if ( $ancrm_forms['items'] ) : ?>
				<ul class="ancrm-codes">
					<?php foreach ( $ancrm_forms['items'] as $ancrm_form ) : ?>
						<li><span><?php echo esc_html( $ancrm_form['name'] ); ?></span> <code>[automatenexus_form id="<?php echo esc_html( $ancrm_form['id'] ); ?>"]</code></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="ancrm-muted"><?php esc_html_e( 'Publish a form in the CRM (Content, Forms) and it is listed here.', 'automatenexus-crm' ); ?></p>
			<?php endif; ?>
			<p class="ancrm-muted"><?php esc_html_e( 'Add display="button" text="Contact us" to open it from a button instead.', 'automatenexus-crm' ); ?></p>
		</div>
	</div>

	<div class="ancrm-fi">
		<div class="ancrm-fi__top">
			<b><?php esc_html_e( 'Booking pages', 'automatenexus-crm' ); ?></b>
			<?php if ( $ancrm_pages['ok'] ) : ?>
				<?php /* translators: %s: a number of booking pages. */ ?>
				<span class="ancrm-pill<?php echo $ancrm_pages['items'] ? '' : ' is-off'; ?>"><?php echo esc_html( sprintf( _n( '%s page', '%s pages', count( $ancrm_pages['items'] ), 'automatenexus-crm' ), number_format_i18n( count( $ancrm_pages['items'] ) ) ) ); ?></span>
			<?php else : ?>
				<span class="ancrm-pill is-wait"><?php esc_html_e( 'Not loaded', 'automatenexus-crm' ); ?></span>
			<?php endif; ?>
		</div>
		<span class="ancrm-muted">
			<?php
			printf(
				/* translators: %s: the block's name. */
				esc_html__( 'Add one with the %s block.', 'automatenexus-crm' ),
				'&ldquo;' . esc_html__( 'Booking page', 'automatenexus-crm' ) . '&rdquo;'
			);
			?>
		</span>
		<button type="button" class="button-link ancrm-link" aria-expanded="false" aria-controls="ancrm-how-booking" data-ancrm-toggle="ancrm-how-booking"><?php esc_html_e( 'How to add a booking page', 'automatenexus-crm' ); ?></button>
		<div id="ancrm-how-booking" class="ancrm-how" hidden>
			<p><?php esc_html_e( 'In the page editor, add the "Booking page" block and choose the page. In a page builder or a widget, paste its shortcode:', 'automatenexus-crm' ); ?></p>
			<?php if ( $ancrm_pages['items'] ) : ?>
				<ul class="ancrm-codes">
					<?php foreach ( $ancrm_pages['items'] as $ancrm_page ) : ?>
						<li><span><?php echo esc_html( $ancrm_page['name'] ); ?></span> <code>[automatenexus_booking page="<?php echo esc_html( $ancrm_page['slug'] ); ?>"]</code></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="ancrm-muted"><?php esc_html_e( 'Make a booking page public in the CRM (Comms, Booking) and it is listed here.', 'automatenexus-crm' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<div class="ancrm-fi">
		<div class="ancrm-fi__top"><b><?php esc_html_e( 'Site chat', 'automatenexus-crm' ); ?></b><span class="ancrm-pill is-<?php echo esc_attr( $ancrm_chat[0] ); ?>"><?php echo esc_html( $ancrm_chat[1] ); ?></span></div>
		<span class="ancrm-muted"><?php echo esc_html( $ancrm_chat[2] ); ?></span>
		<?php if ( '' === $ancrm_messenger['key'] || ! $ancrm_messenger['enabled'] ) : ?>
			<a class="ancrm-link" href="<?php echo esc_url( Endpoints::page( '/support?tab=messenger' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open site chat in the CRM', 'automatenexus-crm' ); ?></a>
		<?php else : ?>
			<a class="ancrm-link" href="<?php echo esc_url( Admin::url( 'tools' ) . '#ancrm-chat' ); ?>"><?php esc_html_e( 'Change', 'automatenexus-crm' ); ?></a>
		<?php endif; ?>
	</div>

	<div class="ancrm-fi">
		<div class="ancrm-fi__top"><b><?php esc_html_e( 'Meta', 'automatenexus-crm' ); ?></b><span class="ancrm-pill is-<?php echo esc_attr( $ancrm_px[0] ); ?>"><?php echo esc_html( $ancrm_px[1] ); ?></span></div>
		<span class="ancrm-muted"><?php echo esc_html( $ancrm_px[2] ); ?></span>
		<?php if ( '' === $ancrm_pixel['pixel_id'] ) : ?>
			<a class="ancrm-link" href="<?php echo esc_url( Admin::meta_in_crm() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect Meta in the CRM', 'automatenexus-crm' ); ?></a>
		<?php else : ?>
			<a class="ancrm-link" href="<?php echo esc_url( Admin::url( 'tools' ) . '#ancrm-pixel' ); ?>"><?php esc_html_e( 'Change', 'automatenexus-crm' ); ?></a>
		<?php endif; ?>
	</div>

	<?php
	if ( $ancrm_store ) :
		$ancrm_counts  = Counts::get();
		$ancrm_last    = Queue::last_sent( 'order' );
		$ancrm_waiting = Queue::waiting();
		if ( Connection::is_paused() ) {
			$ancrm_sync = array( 'wait', __( 'Paused', 'automatenexus-crm' ) );
		} elseif ( ! Settings::syncs( 'orders' ) && ! Settings::syncs( 'customers' ) && ! Settings::syncs( 'carts' ) ) {
			$ancrm_sync = array( 'off', __( 'Off', 'automatenexus-crm' ) );
		} else {
			$ancrm_sync = array( 'on', __( 'Syncing', 'automatenexus-crm' ) );
		}
		$ancrm_bits = array(
			sprintf(
				/* translators: 1: a number of orders, 2: a number of customers. */
				__( '%1$s and %2$s in the CRM', 'automatenexus-crm' ),
				/* translators: %s: a number of orders. */
				sprintf( _n( '%s order', '%s orders', $ancrm_counts['orders'], 'automatenexus-crm' ), number_format_i18n( $ancrm_counts['orders'] ) ),
				/* translators: %s: a number of customers. */
				sprintf( _n( '%s customer', '%s customers', $ancrm_counts['customers'], 'automatenexus-crm' ), number_format_i18n( $ancrm_counts['customers'] ) )
			),
		);
		if ( $ancrm_last && $ancrm_last->sent_at ) {
			/* translators: %s: a time span such as "2 minutes". */
			$ancrm_bits[] = sprintf( __( 'last order sent %s ago', 'automatenexus-crm' ), human_time_diff( (int) strtotime( $ancrm_last->sent_at . ' UTC' ), time() ) );
		}
		/* translators: %s: a number of changes. */
		$ancrm_bits[] = $ancrm_waiting ? sprintf( _n( '%s waiting', '%s waiting', $ancrm_waiting, 'automatenexus-crm' ), number_format_i18n( $ancrm_waiting ) ) : __( 'nothing waiting', 'automatenexus-crm' );
		?>
		<div class="ancrm-fi ancrm-fi--wide">
			<div class="ancrm-fi__top"><b><?php esc_html_e( 'WooCommerce', 'automatenexus-crm' ); ?></b><span class="ancrm-pill is-<?php echo esc_attr( $ancrm_sync[0] ); ?>"><?php echo esc_html( $ancrm_sync[1] ); ?></span></div>
			<span class="ancrm-muted"><?php echo esc_html( implode( ' · ', $ancrm_bits ) . '.' ); ?></span>
			<a class="ancrm-link" href="<?php echo esc_url( Admin::url( 'store' ) ); ?>"><?php esc_html_e( 'Store settings', 'automatenexus-crm' ); ?></a>
		</div>
	<?php endif; ?>
</div>

<form class="ancrm-row ancrm-disconnect" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ancrm-confirm="disconnect">
	<input type="hidden" name="action" value="ancrm_disconnect">
	<?php wp_nonce_field( 'ancrm_disconnect' ); ?>
	<button type="submit" class="button ancrm-button-danger"><?php esc_html_e( 'Disconnect', 'automatenexus-crm' ); ?></button>
	<span class="ancrm-muted"><?php esc_html_e( 'Disconnecting stops the forms, chat and sync on this site and turns off everything for Meta. What is already in the CRM stays.', 'automatenexus-crm' ); ?></span>
</form>
