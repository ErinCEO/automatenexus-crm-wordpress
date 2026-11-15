<?php
/**
 * The screen's messages: what the last action did, and the connection's state
 * (disconnected in the CRM, or paused because the account has no active plan).
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm flash.
 */

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Endpoints;
use AutomateNexus\CRM\Queue;

defined( 'ABSPATH' ) || exit;

$ancrm_flash  = $ancrm['flash'];
$ancrm_status = Connection::status();

if ( is_array( $ancrm_flash ) ) :
	$ancrm_type = in_array( $ancrm_flash['type'], array( 'success', 'info', 'warning', 'error' ), true ) ? $ancrm_flash['type'] : 'info';
	?>
	<div class="notice notice-<?php echo esc_attr( $ancrm_type ); ?> inline ancrm-notice">
		<p><?php echo esc_html( $ancrm_flash['message'] ); ?></p>
	</div>
	<?php
endif;

if ( '' !== Connection::key() && 'disconnected' === $ancrm_status['state'] ) :
	?>
	<div class="notice notice-error inline ancrm-notice">
		<p><strong><?php esc_html_e( 'This site was disconnected in the CRM. Connect again.', 'automatenexus-crm' ); ?></strong>
		<?php esc_html_e( 'Nothing is sent until it is connected; what waits to be sent is kept.', 'automatenexus-crm' ); ?></p>
	</div>
	<?php
elseif ( 'paused' === $ancrm_status['state'] ) :
	?>
	<div class="notice notice-warning inline ancrm-notice">
		<p><strong><?php echo esc_html( '' !== $ancrm_status['message'] ? $ancrm_status['message'] : __( 'The CRM account this site is connected to has no active plan, so nothing is sent until it does.', 'automatenexus-crm' ) ); ?></strong>
		<?php esc_html_e( 'Sync is paused and nothing is lost: what waits is sent once the plan is active again. This site checks every hour.', 'automatenexus-crm' ); ?>
		<a href="<?php echo esc_url( Endpoints::page( '/settings/plans' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Plans in the CRM', 'automatenexus-crm' ); ?></a></p>
	</div>
	<?php
endif;

$ancrm_overdue = Connection::is_connected() && 'ok' === $ancrm_status['state'] && ! Connection::is_copy() ? Queue::overdue_since() : 0;
if ( $ancrm_overdue && time() - $ancrm_overdue > 30 * MINUTE_IN_SECONDS ) :
	?>
	<div class="notice notice-warning inline ancrm-notice">
		<p><strong><?php esc_html_e( 'Some changes have waited more than half an hour to be sent to the CRM.', 'automatenexus-crm' ); ?></strong>
		<?php esc_html_e( 'This usually means WordPress\'s scheduled tasks are not running on this site: a site with few visitors behind a page cache, or one where they are switched off (DISABLE_WP_CRON) with nothing running them instead. Ask your host to run wp-cron.php every five minutes.', 'automatenexus-crm' ); ?></p>
	</div>
	<?php
endif;
