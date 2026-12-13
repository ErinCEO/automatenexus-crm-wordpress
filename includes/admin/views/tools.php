<?php
/**
 * Site tools: site chat, the Meta pixel, leads to Meta, ad and visit capture,
 * and the forms of other form plugins.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm Nothing.
 */

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
use AutomateNexus\CRM\Endpoints;
use AutomateNexus\CRM\Forms\Form_Plugins;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Settings;

defined( 'ABSPATH' ) || exit;

$ancrm_tools     = Settings::tools();
$ancrm_messenger = Connection::messenger();
$ancrm_pixel     = Connection::pixel();
$ancrm_other     = Pixel::other_meta_plugin();
$ancrm_forms     = Form_Plugins::all_forms();
$ancrm_counts    = Queue::form_counts();
$ancrm_entries   = Queue::recent( 10, 0, 'form_entry' );
$ancrm_chat_ok   = '' !== $ancrm_messenger['key'];
$ancrm_pixel_ok  = '' !== $ancrm_pixel['pixel_id'] && '' === $ancrm_other['name'];
$ancrm_pages     = get_pages(
	array(
		'post_status' => 'publish',
		'number'      => 300,
		'sort_column' => 'menu_order,post_title',
	)
);

/**
 * A switch (a checkbox shown as a toggle).
 *
 * @param string $name    The field.
 * @param bool   $on      Whether it is on.
 * @param string $label   Its words.
 * @param bool   $enabled Whether it can be changed.
 * @param string $after   A select after the words.
 * @return void
 */
$ancrm_switch = static function ( $name, $on, $label, $enabled = true, $after = '' ) {
	?>
	<div class="ancrm-row">
		<label class="ancrm-switch">
			<input type="checkbox" role="switch" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on && $enabled ); ?> <?php disabled( ! $enabled ); ?>>
			<span class="ancrm-switch__track" aria-hidden="true"></span>
			<span class="ancrm-switch__label"><?php echo esc_html( $label ); ?></span>
		</label>
		<?php
		if ( '' !== $after ) {
			echo wp_kses(
				$after,
				array(
					'select' => array(
						'name'                 => true,
						'class'                => true,
						'aria-label'           => true,
						'data-ancrm-show-when' => true,
						'data-ancrm-target'    => true,
						'disabled'             => true,
					),
					'option' => array(
						'value'    => true,
						'selected' => true,
					),
				)
			);
		}
		?>
	</div>
	<?php
};

ob_start();
?>
<select name="chat_where" class="ancrm-chat-where" aria-label="<?php esc_attr_e( 'Where the chat shows', 'automatenexus-crm' ); ?>" data-ancrm-show-when="pages" data-ancrm-target="ancrm-chat-pages" <?php disabled( ! $ancrm_chat_ok ); ?>>
	<option value="all" <?php selected( 'all', $ancrm_tools['chat_where'] ); ?>><?php esc_html_e( 'Every page', 'automatenexus-crm' ); ?></option>
	<option value="pages" <?php selected( 'pages', $ancrm_tools['chat_where'] ); ?>><?php esc_html_e( 'Chosen pages', 'automatenexus-crm' ); ?></option>
</select>
<?php
$ancrm_where = (string) ob_get_clean();
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ancrm-stack">
	<input type="hidden" name="action" value="ancrm_save_tools">
	<?php wp_nonce_field( 'ancrm_save_tools' ); ?>

	<div class="ancrm-box" id="ancrm-chat">
		<h2><?php esc_html_e( 'Site chat', 'automatenexus-crm' ); ?></h2>
		<?php $ancrm_switch( 'chat', $ancrm_tools['chat'], __( 'Show the chat', 'automatenexus-crm' ), $ancrm_chat_ok, $ancrm_where ); ?>
		<?php if ( ! $ancrm_chat_ok ) : ?>
			<p class="ancrm-muted">
				<?php esc_html_e( 'The site chat is not set up in the CRM yet.', 'automatenexus-crm' ); ?>
				<a href="<?php echo esc_url( Endpoints::page( '/support?tab=messenger' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Set it up in the CRM', 'automatenexus-crm' ); ?></a>
			</p>
		<?php elseif ( ! $ancrm_messenger['enabled'] ) : ?>
			<p class="ancrm-muted"><?php esc_html_e( 'The site chat is turned off in the CRM, so it does not show until it is turned on there.', 'automatenexus-crm' ); ?></p>
		<?php else : ?>
			<p class="ancrm-muted"><?php esc_html_e( 'Replies arrive in the CRM.', 'automatenexus-crm' ); ?></p>
		<?php endif; ?>
		<fieldset id="ancrm-chat-pages" class="ancrm-pages" <?php echo 'pages' === $ancrm_tools['chat_where'] ? '' : 'hidden'; ?>>
			<legend class="screen-reader-text"><?php esc_html_e( 'Pages that show the chat', 'automatenexus-crm' ); ?></legend>
			<?php if ( ! $ancrm_pages ) : ?>
				<p class="ancrm-muted"><?php esc_html_e( 'This site has no published pages yet.', 'automatenexus-crm' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $ancrm_pages as $ancrm_page ) : ?>
				<label class="ancrm-row"><input type="checkbox" name="chat_pages[]" value="<?php echo esc_attr( (string) $ancrm_page->ID ); ?>" <?php checked( in_array( (int) $ancrm_page->ID, $ancrm_tools['chat_pages'], true ) ); ?>> <?php echo esc_html( '' !== $ancrm_page->post_title ? $ancrm_page->post_title : __( '(no title)', 'automatenexus-crm' ) ); ?></label>
			<?php endforeach; ?>
		</fieldset>
	</div>

	<div class="ancrm-box" id="ancrm-pixel">
		<h2><?php esc_html_e( 'Meta pixel', 'automatenexus-crm' ); ?></h2>
		<?php $ancrm_switch( 'pixel', $ancrm_tools['pixel'], __( 'Load the workspace\'s pixel on this site', 'automatenexus-crm' ), $ancrm_pixel_ok ); ?>
		<?php if ( '' === $ancrm_pixel['pixel_id'] ) : ?>
			<p class="ancrm-muted">
				<?php esc_html_e( 'Meta is not connected in the CRM yet, so there is no pixel to load.', 'automatenexus-crm' ); ?>
				<a href="<?php echo esc_url( Admin::meta_in_crm() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect Meta in the CRM', 'automatenexus-crm' ); ?></a>
			</p>
		<?php elseif ( '' !== $ancrm_other['name'] ) : ?>
			<?php /* translators: %s: a plugin's name, such as "PixelYourSite". */ ?>
			<p class="ancrm-muted"><?php echo esc_html( sprintf( __( '%s already adds a pixel to this site, so this one stays off and nothing is counted twice.', 'automatenexus-crm' ), $ancrm_other['name'] ) ); ?></p>
		<?php else : ?>
			<p class="ancrm-muted">
				<?php echo esc_html( Pixel::dataset_label( $ancrm_pixel['pixel_id'] ) . '. ' . Pixel::consent_sentence( false ) ); ?>
				<?php if ( Consent::asks() && ! Consent::has_cookie_plugin() && '' !== Admin::consent_api_install() ) : ?>
					<a href="<?php echo esc_url( Admin::consent_api_install() ); ?>"><?php esc_html_e( 'Add WP Consent API', 'automatenexus-crm' ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<p class="ancrm-muted">
					<?php
					printf(
						/* translators: %s: a link to the WooCommerce screen's "Purchases to Meta". */
						esc_html__( 'It counts purchases only while %s is on too.', 'automatenexus-crm' ),
						'<a href="' . esc_url( Admin::url( 'store' ) . '#ancrm-purchases' ) . '">' . esc_html__( 'Purchases to Meta', 'automatenexus-crm' ) . '</a>'
					);
					?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
	</div>

	<div class="ancrm-box" id="ancrm-leads">
		<h2><?php esc_html_e( 'Leads to Meta', 'automatenexus-crm' ); ?></h2>
		<?php $ancrm_switch( 'meta_leads', $ancrm_tools['meta_leads'], __( 'Let the CRM send leads from this site to Meta (Facebook)', 'automatenexus-crm' ) ); ?>
		<p class="ancrm-muted"><?php esc_html_e( 'On, the CRM tells Meta of each lead from this site\'s form plugins, the CRM\'s forms and booking pages and the site chat, with the email address, phone number and name in scrambled (hashed) form. Off, nothing of a lead goes to Meta, and the CRM\'s forms and booking pages load no pixel here.', 'automatenexus-crm' ); ?></p>
		<?php if ( '' === $ancrm_pixel['pixel_id'] ) : ?>
			<p class="ancrm-muted">
				<?php esc_html_e( 'Meta is not connected in the CRM yet, so nothing goes until it is.', 'automatenexus-crm' ); ?>
				<a href="<?php echo esc_url( Admin::meta_in_crm() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect Meta in the CRM', 'automatenexus-crm' ); ?></a>
			</p>
		<?php else : ?>
			<p class="ancrm-muted">
				<?php echo esc_html( Admin::meta_consent_sentence( 'leads' ) ); ?>
				<?php if ( Consent::asks() && ! Consent::has_cookie_plugin() && '' !== Admin::consent_api_install() ) : ?>
					<a href="<?php echo esc_url( Admin::consent_api_install() ); ?>"><?php esc_html_e( 'Add WP Consent API', 'automatenexus-crm' ); ?></a>
				<?php endif; ?>
			</p>
		<?php endif; ?>
	</div>

	<div class="ancrm-box">
		<h2><?php esc_html_e( 'Ad and visit capture', 'automatenexus-crm' ); ?></h2>
		<?php $ancrm_switch( 'capture', $ancrm_tools['capture'], __( 'Remember the ad and utm tags a visitor came from', 'automatenexus-crm' ) ); ?>
		<p class="ancrm-muted"><?php esc_html_e( 'Kept in this site\'s own cookie for 90 days and sent to the CRM with orders, carts and form entries, and with the CRM\'s forms and booking pages on this site, so a sale or lead is credited to the ad in the CRM. With a cookie plugin, only after the visitor says yes.', 'automatenexus-crm' ); ?></p>
	</div>

	<div class="ancrm-box">
		<h2><?php esc_html_e( 'Other form plugins', 'automatenexus-crm' ); ?></h2>
		<?php if ( ! $ancrm_forms ) : ?>
			<p class="ancrm-muted"><?php esc_html_e( 'No forms from Contact Form 7, WPForms, Gravity Forms, Elementor Pro or Fluent Forms on this site. When there are, each can send its entries to the CRM as leads.', 'automatenexus-crm' ); ?></p>
		<?php else : ?>
			<?php foreach ( $ancrm_forms as $ancrm_form ) : ?>
				<?php $ancrm_n = isset( $ancrm_counts[ $ancrm_form['key'] ] ) ? $ancrm_counts[ $ancrm_form['key'] ] : 0; ?>
				<div class="ancrm-row">
					<input type="hidden" name="forms_shown[]" value="<?php echo esc_attr( $ancrm_form['key'] ); ?>">
					<label class="ancrm-grow"><input type="checkbox" name="forms_on[]" value="<?php echo esc_attr( $ancrm_form['key'] ); ?>" <?php checked( ! in_array( $ancrm_form['key'], $ancrm_tools['forms_off'], true ) ); ?>>
						<?php echo esc_html( $ancrm_form['plugin_name'] . ' · "' . $ancrm_form['name'] . '"' ); ?></label>
					<?php if ( $ancrm_n ) : ?>
						<?php /* translators: %s: a number of form entries. */ ?>
						<span class="ancrm-muted"><?php echo esc_html( sprintf( _n( '%s sent this week', '%s sent this week', $ancrm_n, 'automatenexus-crm' ), number_format_i18n( $ancrm_n ) ) ); ?></span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<p class="ancrm-muted"><?php esc_html_e( 'Ticked forms send each entry to the CRM as a lead, marked "WordPress: form name": name, email, phone, company and message are matched by type, anything else is kept with the entry.', 'automatenexus-crm' ); ?></p>
		<?php endif; ?>
	</div>

	<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'automatenexus-crm' ); ?></button></p>
</form>

<?php if ( $ancrm_entries ) : ?>
	<div class="ancrm-box">
		<h2><?php esc_html_e( 'Recent form entries', 'automatenexus-crm' ); ?></h2>
		<?php
		Admin::view(
			'activity-table',
			array(
				'rows' => $ancrm_entries,
				'back' => 'tools',
			)
		);
		?>
	</div>
<?php endif; ?>
