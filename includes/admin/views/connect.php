<?php
/**
 * Before connecting: "Connect to AutomateNexus CRM", or paste a key.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm Nothing.
 */

use AutomateNexus\CRM\Connect;
use AutomateNexus\CRM\Endpoints;

defined( 'ABSPATH' ) || exit;

$ancrm_can   = current_user_can( 'manage_options' );
$ancrm_split = Connect::split_hosts();
?>
<div class="ancrm-box ancrm-connect">
	<h2 class="ancrm-connect__title"><?php esc_html_e( 'Connect this site to your CRM', 'automatenexus-crm' ); ?></h2>
	<p class="ancrm-muted ancrm-connect__lede">
		<?php esc_html_e( 'You\'ll sign in to AutomateNexus CRM and choose the account and workspace this site belongs to. Then you can add your forms, booking pages and site chat here, and your WooCommerce customers and orders go straight into the CRM.', 'automatenexus-crm' ); ?>
	</p>
	<?php if ( $ancrm_can && $ancrm_split ) : ?>
		<div class="notice notice-info inline">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: the site's address, such as example.com; 2: its admin's address, such as wp.example.com. */
						__( 'This site\'s address (%1$s) and its admin\'s address (%2$s) are not the same, so the Connect button cannot bring you back here. Connect with a key instead.', 'automatenexus-crm' ),
						$ancrm_split[0],
						$ancrm_split[1]
					)
				);
				?>
			</p>
		</div>
	<?php endif; ?>
	<?php if ( $ancrm_can ) : ?>
		<?php if ( ! $ancrm_split ) : ?>
		<div class="ancrm-row">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ancrm_connect">
				<?php wp_nonce_field( 'ancrm_connect' ); ?>
				<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Connect to AutomateNexus CRM', 'automatenexus-crm' ); ?></button>
			</form>
			<button type="button" class="button-link ancrm-link" aria-expanded="false" aria-controls="ancrm-paste-key" data-ancrm-toggle="ancrm-paste-key"><?php esc_html_e( 'Paste a connection key instead', 'automatenexus-crm' ); ?></button>
		</div>
		<?php endif; ?>
		<form id="ancrm-paste-key" class="ancrm-paste" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo $ancrm_split ? '' : ' hidden'; ?>>
			<input type="hidden" name="action" value="ancrm_paste_key">
			<?php wp_nonce_field( 'ancrm_paste_key' ); ?>
			<label for="ancrm-key"><?php esc_html_e( 'Connection key', 'automatenexus-crm' ); ?></label>
			<div class="ancrm-row">
				<input type="password" id="ancrm-key" name="ancrm_key" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="ans_…" pattern="ans_[0-9a-fA-F]{48}" required>
				<button type="submit" class="button"><?php esc_html_e( 'Connect', 'automatenexus-crm' ); ?></button>
			</div>
			<p class="description"><?php esc_html_e( 'Make one in the CRM: Settings, Integrations, WordPress, "Connect with a key". Use it for a site the Connect button cannot reach, such as a staging site behind a password.', 'automatenexus-crm' ); ?></p>
		</form>
	<?php else : ?>
		<p><?php esc_html_e( 'Ask an administrator of this site to connect it.', 'automatenexus-crm' ); ?></p>
	<?php endif; ?>
	<p class="ancrm-muted">
		<?php if ( class_exists( 'WooCommerce' ) ) : ?>
			<?php esc_html_e( 'Once connected, this store\'s customers, orders (with those of the last 90 days), abandoned carts and the entries of your form plugins go to the CRM; each can be turned off. Nothing goes to Meta unless you turn it on.', 'automatenexus-crm' ); ?>
		<?php else : ?>
			<?php esc_html_e( 'Once connected, the entries of your form plugins go to the CRM; each form can be turned off. Nothing goes to Meta unless you turn it on.', 'automatenexus-crm' ); ?>
		<?php endif; ?>
	</p>
	<p class="ancrm-muted">
		<?php
		printf(
			/* translators: 1: a link "Start a free trial", 2: a link "Privacy policy". */
			esc_html__( 'Don\'t have an account? %1$s. Connecting sends this site\'s address and name to AutomateNexus CRM. %2$s', 'automatenexus-crm' ),
			'<a href="' . esc_url( Endpoints::trial() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Start a free trial', 'automatenexus-crm' ) . '</a>',
			'<a href="' . esc_url( Endpoints::privacy() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy policy', 'automatenexus-crm' ) . '</a>'
		);
		?>
	</p>
</div>
