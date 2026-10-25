/**
 * The "Booking page" block. On the page it is drawn by the plugin's PHP
 * (AutomateNexus\CRM\Embeds), so it saves nothing of its own.
 */
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import { makeEdit } from '../../shared/embed-edit';
import { mark } from '../../shared/icon';
import '../../shared/editor.scss';

registerBlockType( metadata.name, {
	...metadata,
	icon: mark,
	edit: makeEdit( 'booking' ),
	save: () => null,
} );
