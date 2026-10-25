<?php
/**
 * The slim header (the mark, the name, the connected workspace) and the tabs.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm tab, connected.
 */

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Brand;
use AutomateNexus\CRM\Connection;

defined( 'ABSPATH' ) || exit;

$ancrm_state = Connection::state();
if ( ! $ancrm['connected'] ) {
	$ancrm_dot   = 'is-off';
	$ancrm_where = __( 'Not connected', 'automatenexus-crm' );
} elseif ( 'paused' === $ancrm_state ) {
	$ancrm_dot   = 'is-wait';
	/* translators: %s: where the site is connected, such as "Bloom & Stem · Main workspace". */
	$ancrm_where = sprintf( __( '%s · paused', 'automatenexus-crm' ), Connection::label() );
} else {
	$ancrm_dot   = 'is-on';
	$ancrm_where = '' !== Connection::label() ? Connection::label() : __( 'Connected', 'automatenexus-crm' );
}

$ancrm_tabs = array( 'overview' => __( 'Overview', 'automatenexus-crm' ) );
if ( class_exists( 'WooCommerce' ) && current_user_can( 'manage_woocommerce' ) ) {
	$ancrm_tabs['store'] = __( 'WooCommerce', 'automatenexus-crm' );
}
$ancrm_tabs['tools'] = __( 'Site tools', 'automatenexus-crm' );
?>
<h1 class="screen-reader-text"><?php esc_html_e( 'AutomateNexus CRM', 'automatenexus-crm' ); ?></h1>
<div class="ancrm-header">
	<?php echo wp_kses( Brand::header_mark(), Brand::allowed_svg() ); ?>
	<span class="ancrm-header__name"><?php esc_html_e( 'AutomateNexus CRM', 'automatenexus-crm' ); ?></span>
	<span class="ancrm-header__ws"><span class="ancrm-dot <?php echo esc_attr( $ancrm_dot ); ?>" aria-hidden="true"></span><?php echo esc_html( $ancrm_where ); ?></span>
</div>
<?php if ( $ancrm['connected'] ) : ?>
	<nav class="nav-tab-wrapper ancrm-tabs" aria-label="<?php esc_attr_e( 'AutomateNexus CRM screens', 'automatenexus-crm' ); ?>">
		<?php foreach ( $ancrm_tabs as $ancrm_tab => $ancrm_name ) : ?>
			<a href="<?php echo esc_url( Admin::url( $ancrm_tab ) ); ?>" class="nav-tab<?php echo $ancrm_tab === $ancrm['tab'] ? ' nav-tab-active' : ''; ?>"<?php echo $ancrm_tab === $ancrm['tab'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ancrm_name ); ?></a>
		<?php endforeach; ?>
	</nav>
<?php endif; ?>
<hr class="wp-header-end">
