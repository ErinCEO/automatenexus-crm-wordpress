<?php
/**
 * WooCommerce: what goes to the CRM, tags, purchases to Meta, past orders and
 * recent activity.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm Nothing.
 */

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Tags;
use AutomateNexus\CRM\Woo\History;

defined( 'ABSPATH' ) || exit;

$ancrm_store   = Settings::store();
$ancrm_tags    = Tags::all();
$ancrm_other   = Pixel::other_meta_plugin();
$ancrm_history = History::status();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page number of a list, read only.
$ancrm_paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$ancrm_rows   = Queue::recent( 21, ( $ancrm_paged - 1 ) * 20, 'order,cart,customer' );
$ancrm_more   = count( $ancrm_rows ) > 20;
$ancrm_rows   = array_slice( $ancrm_rows, 0, 20 );
$ancrm_picker = array();
foreach ( $ancrm_tags as $ancrm_tag ) {
	$ancrm_picker[] = array(
		'id'   => $ancrm_tag['id'],
		'name' => $ancrm_tag['name'],
	);
}

/**
 * The chips of a tag field.
 *
 * @param string   $name The field's name.
 * @param string[] $refs The tags.
 * @param array    $picker The workspace's tags.
 * @param string   $label The field's accessible name.
 * @return void
 */
$ancrm_chips = static function ( $name, array $refs, array $picker, $label ) {
	?>
	<div class="ancrm-tags" data-ancrm-tags data-name="<?php echo esc_attr( $name ); ?>" data-tags="<?php echo esc_attr( wp_json_encode( $picker ) ); ?>" role="group" aria-label="<?php echo esc_attr( $label ); ?>">
		<?php foreach ( $refs as $ref ) : ?>
			<?php $tag_name = Tags::name_of( $ref ); ?>
			<span class="ancrm-tag"><?php echo esc_html( $tag_name ); ?>
				<?php /* translators: %s: a tag's name. */ ?>
				<button type="button" class="ancrm-tag__x" aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s', 'automatenexus-crm' ), $tag_name ) ); ?>">&#x2715;</button>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $ref ); ?>">
			</span>
		<?php endforeach; ?>
		<input type="text" class="ancrm-tags__input" list="ancrm-tag-list" maxlength="60" aria-label="<?php esc_attr_e( 'Tag name', 'automatenexus-crm' ); ?>" hidden>
		<button type="button" class="button-link ancrm-link ancrm-tags__add"><?php esc_html_e( '+ Add tag', 'automatenexus-crm' ); ?></button>
	</div>
	<?php
};
?>
<datalist id="ancrm-tag-list">
	<?php foreach ( $ancrm_tags as $ancrm_tag ) : ?>
		<option value="<?php echo esc_attr( $ancrm_tag['name'] ); ?>"></option>
	<?php endforeach; ?>
</datalist>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ancrm-stack">
	<input type="hidden" name="action" value="ancrm_save_store">
	<?php wp_nonce_field( 'ancrm_save_store' ); ?>

	<div class="ancrm-box">
		<h2><?php esc_html_e( 'What goes to the CRM', 'automatenexus-crm' ); ?></h2>
		<label class="ancrm-row"><input type="checkbox" name="sync_customers" value="1" <?php checked( $ancrm_store['sync']['customers'] ); ?>> <span class="ancrm-grow"><?php esc_html_e( 'Customers, as people and accounts', 'automatenexus-crm' ); ?></span></label>
		<label class="ancrm-row"><input type="checkbox" name="sync_orders" value="1" <?php checked( $ancrm_store['sync']['orders'] ); ?>> <span class="ancrm-grow"><?php esc_html_e( 'Orders and refunds', 'automatenexus-crm' ); ?></span></label>
		<div class="ancrm-row">
			<input type="checkbox" id="ancrm-sync-carts" name="sync_carts" value="1" <?php checked( $ancrm_store['sync']['carts'] ); ?>>
			<label for="ancrm-sync-carts"><?php esc_html_e( 'Abandoned carts, counted after', 'automatenexus-crm' ); ?></label>
			<input type="number" class="small-text" name="cart_minutes" min="15" max="1440" step="1" value="<?php echo esc_attr( (string) $ancrm_store['cart_minutes'] ); ?>" aria-label="<?php esc_attr_e( 'Minutes before a cart counts as left', 'automatenexus-crm' ); ?>">
			<span><?php esc_html_e( 'minutes, once an email is typed at checkout', 'automatenexus-crm' ); ?></span>
		</div>
	</div>

	<div class="ancrm-box">
		<h2><?php esc_html_e( 'Tags', 'automatenexus-crm' ); ?></h2>
		<div class="ancrm-row ancrm-row--top">
			<span class="ancrm-label"><?php esc_html_e( 'Every buyer gets', 'automatenexus-crm' ); ?></span>
			<?php $ancrm_chips( 'buyer_tags[]', $ancrm_store['buyer_tags'], $ancrm_picker, __( 'Every buyer gets', 'automatenexus-crm' ) ); ?>
		</div>
		<div class="ancrm-row ancrm-row--top">
			<span class="ancrm-label"><?php esc_html_e( 'Left a cart', 'automatenexus-crm' ); ?></span>
			<?php $ancrm_chips( 'cart_tags[]', $ancrm_store['cart_tags'], $ancrm_picker, __( 'Left a cart', 'automatenexus-crm' ) ); ?>
			<span class="ancrm-muted"><?php esc_html_e( 'taken off when they buy', 'automatenexus-crm' ); ?></span>
		</div>
		<p class="ancrm-muted"><?php esc_html_e( 'Tags for buyers of one product are set on that product, in its "AutomateNexus CRM" box.', 'automatenexus-crm' ); ?></p>
	</div>

	<div class="ancrm-box" id="ancrm-purchases">
		<h2><?php esc_html_e( 'Purchases to Meta', 'automatenexus-crm' ); ?></h2>
		<div class="ancrm-row">
			<label class="ancrm-switch">
				<input type="checkbox" role="switch" name="meta_purchases" value="1" <?php checked( Settings::tool( 'meta_purchases' ) ); ?>>
				<span class="ancrm-switch__track" aria-hidden="true"></span>
				<span class="ancrm-switch__label"><?php esc_html_e( 'Let the CRM send paid orders to Meta (Facebook)', 'automatenexus-crm' ); ?></span>
			</label>
		</div>
		<p class="ancrm-muted"><?php esc_html_e( 'On, the CRM tells Meta what was bought and the total, with the buyer\'s name, email address, phone number and address in scrambled (hashed) form. Off, nothing of an order goes to Meta.', 'automatenexus-crm' ); ?></p>
		<?php if ( '' !== $ancrm_other['name'] ) : ?>
			<?php /* translators: %s: a plugin's name, such as "Meta for WooCommerce". */ ?>
			<p class="ancrm-muted"><?php echo esc_html( sprintf( __( '%s is active on this site, so this plugin adds no pixel. If it already sends purchases to Meta, leave this off so none is counted twice.', 'automatenexus-crm' ), $ancrm_other['name'] ) ); ?></p>
		<?php elseif ( '' === Connection::pixel()['pixel_id'] ) : ?>
			<p class="ancrm-muted">
				<?php esc_html_e( 'Meta is not connected in the CRM yet, so nothing goes until it is.', 'automatenexus-crm' ); ?>
				<a href="<?php echo esc_url( Admin::meta_in_crm() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect Meta in the CRM', 'automatenexus-crm' ); ?></a>
			</p>
		<?php else : ?>
			<p class="ancrm-muted">
				<?php echo esc_html( Admin::meta_consent_sentence( 'purchases' ) ); ?>
				<?php if ( Consent::asks() && ! Consent::has_cookie_plugin() && '' !== Admin::consent_api_install() ) : ?>
					<a href="<?php echo esc_url( Admin::consent_api_install() ); ?>"><?php esc_html_e( 'Add WP Consent API', 'automatenexus-crm' ); ?></a>
				<?php endif; ?>
			</p>
			<p class="ancrm-muted">
				<?php
				printf(
					/* translators: %s: a link to the Site tools screen. */
					esc_html__( 'The pixel on this site (%s), when it is on, counts the same purchase with the same event ID, so Meta counts it once.', 'automatenexus-crm' ),
					'<a href="' . esc_url( Admin::url( 'tools' ) . '#ancrm-pixel' ) . '">' . esc_html__( 'Site tools', 'automatenexus-crm' ) . '</a>'
				);
				?>
			</p>
		<?php endif; ?>
	</div>

	<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'automatenexus-crm' ); ?></button></p>
</form>

<div class="ancrm-box">
	<h2><?php esc_html_e( 'Past orders', 'automatenexus-crm' ); ?></h2>
	<?php if ( 'running' === $ancrm_history['state'] ) : ?>
		<form class="ancrm-row" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ancrm_import_stop">
			<?php wp_nonce_field( 'ancrm_import_stop' ); ?>
			<span class="ancrm-pill is-wait"><?php esc_html_e( 'Bringing them in', 'automatenexus-crm' ); ?></span>
			<span class="ancrm-muted">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: a number of orders, 2: how far back, such as "the last 90 days". */
						_n( '%1$s order from %2$s queued so far. They go quietly: no workflows start and nothing is sent to Meta.', '%1$s orders from %2$s queued so far. They go quietly: no workflows start and nothing is sent to Meta.', $ancrm_history['orders'], 'automatenexus-crm' ),
						number_format_i18n( $ancrm_history['orders'] ),
						History::range_phrase( $ancrm_history['range'] )
					)
				);
				?>
			</span>
			<button type="submit" class="button"><?php esc_html_e( 'Stop', 'automatenexus-crm' ); ?></button>
		</form>
	<?php else : ?>
		<form class="ancrm-row" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ancrm_import">
			<?php wp_nonce_field( 'ancrm_import' ); ?>
			<select name="history_range" aria-label="<?php esc_attr_e( 'How far back', 'automatenexus-crm' ); ?>">
				<?php foreach ( History::ranges() as $ancrm_value => $ancrm_name ) : ?>
					<option value="<?php echo esc_attr( $ancrm_value ); ?>" <?php selected( $ancrm_value, History::range() ); ?>><?php echo esc_html( $ancrm_name ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Import', 'automatenexus-crm' ); ?></button>
			<span class="ancrm-muted"><?php echo esc_html( History::status_sentence( $ancrm_history ) ); ?></span>
		</form>
	<?php endif; ?>
</div>

<div class="ancrm-box">
	<h2><?php esc_html_e( 'Recent activity', 'automatenexus-crm' ); ?></h2>
	<?php if ( ! $ancrm_rows ) : ?>
		<p class="ancrm-muted"><?php esc_html_e( 'Nothing yet. Orders, carts and customers show here as they go to the CRM.', 'automatenexus-crm' ); ?></p>
	<?php else : ?>
		<?php
		Admin::view(
			'activity-table',
			array(
				'rows' => $ancrm_rows,
				'back' => 'store',
			)
		);
		?>
		<?php if ( $ancrm_paged > 1 || $ancrm_more ) : ?>
			<p class="ancrm-pager">
				<?php if ( $ancrm_paged > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( Admin::url( 'store', array( 'paged' => $ancrm_paged - 1 ) ) ); ?>"><?php esc_html_e( 'Newer', 'automatenexus-crm' ); ?></a>
				<?php endif; ?>
				<?php if ( $ancrm_more ) : ?>
					<a class="button" href="<?php echo esc_url( Admin::url( 'store', array( 'paged' => $ancrm_paged + 1 ) ) ); ?>"><?php esc_html_e( 'Older', 'automatenexus-crm' ); ?></a>
				<?php endif; ?>
			</p>
		<?php endif; ?>
	<?php endif; ?>
</div>
