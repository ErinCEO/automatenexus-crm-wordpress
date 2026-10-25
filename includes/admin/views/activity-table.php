<?php
/**
 * The "Recent activity" table.
 *
 * @package AutomateNexus\CRM
 *
 * @var array $ancrm rows, back.
 */

use AutomateNexus\CRM\Activity;
use AutomateNexus\CRM\Admin;

defined( 'ABSPATH' ) || exit;
?>
<table class="widefat striped ancrm-activity">
	<thead>
		<tr>
			<th scope="col"><?php esc_html_e( 'When', 'automatenexus-crm' ); ?></th>
			<th scope="col"><?php esc_html_e( 'What', 'automatenexus-crm' ); ?></th>
			<th scope="col"><?php echo 'tools' === $ancrm['back'] ? esc_html__( 'Form', 'automatenexus-crm' ) : esc_html__( 'Order or cart', 'automatenexus-crm' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Result', 'automatenexus-crm' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $ancrm['rows'] as $ancrm_row ) : ?>
			<?php $ancrm_info = Activity::describe( $ancrm_row ); ?>
			<tr>
				<td><?php echo esc_html( $ancrm_info['when'] ); ?></td>
				<td><?php echo esc_html( $ancrm_info['what'] ); ?></td>
				<td><?php echo esc_html( $ancrm_info['subject'] ); ?></td>
				<td>
					<span class="ancrm-pill is-<?php echo esc_attr( $ancrm_info['state'] ); ?>"><?php echo esc_html( $ancrm_info['pill'] ); ?></span>
					<?php if ( $ancrm_info['retry'] ) : ?>
						<a class="ancrm-link" href="<?php echo esc_url( Admin::retry_url( (int) $ancrm_row->id, $ancrm['back'] ) ); ?>"><?php esc_html_e( 'Retry now', 'automatenexus-crm' ); ?></a>
					<?php endif; ?>
					<?php if ( '' !== $ancrm_info['note'] ) : ?>
						<div class="ancrm-note"><?php echo esc_html( $ancrm_info['note'] ); ?></div>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
