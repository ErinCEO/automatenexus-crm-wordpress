/**
 * The editor side of the "CRM form" and "Booking page" blocks: choose the form
 * or booking page, show it on the page or behind a button, its width and
 * corners. The canvas shows the real form, as visitors will see it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { createElement as el, Fragment } from '@wordpress/element';
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import * as components from '@wordpress/components';
import { mark } from './icon';
import CrmFrame from './crm-frame';
import { useEmbeds } from './use-embeds';

const {
	Button,
	ExternalLink,
	Notice,
	PanelBody,
	Placeholder,
	SelectControl,
	Spinner,
	TextControl,
	ToolbarButton,
	ToolbarDropdownMenu,
	ToolbarGroup,
} = components;
const ToggleGroupControl =
	components.ToggleGroupControl ||
	components.__experimentalToggleGroupControl;
const ToggleGroupControlOption =
	components.ToggleGroupControlOption ||
	components.__experimentalToggleGroupControlOption;

function wordsFor( kind ) {
	if ( kind === 'form' ) {
		return {
			title: __( 'CRM form', 'automatenexus-crm' ),
			panel: __( 'Form', 'automatenexus-crm' ),
			choose: __( 'Choose a form', 'automatenexus-crm' ),
			instructions: __(
				"Show one of your CRM's published forms. Entries go straight into the CRM.",
				'automatenexus-crm'
			),
			none: __(
				'This workspace has no published forms yet.',
				'automatenexus-crm'
			),
			make: __( 'Make a form in the CRM', 'automatenexus-crm' ),
			gone: __(
				'A form that is no longer published',
				'automatenexus-crm'
			),
			listed: ( workspace ) =>
				sprintf(
					/* translators: %s: a workspace, such as "Bloom & Stem · Main". */
					__( 'Published forms in %s', 'automatenexus-crm' ),
					workspace
				),
			buttonDefault: __( 'Open the form', 'automatenexus-crm' ),
			opens: __(
				'On the page, this button opens the form in a window.',
				'automatenexus-crm'
			),
			edit: __( 'Edit in CRM', 'automatenexus-crm' ),
			hint: __(
				"Colours and fields are set in the CRM's form builder.",
				'automatenexus-crm'
			),
			connect: __(
				'Connect this site to AutomateNexus CRM to choose a form.',
				'automatenexus-crm'
			),
		};
	}
	return {
		title: __( 'Booking page', 'automatenexus-crm' ),
		panel: __( 'Booking page', 'automatenexus-crm' ),
		choose: __( 'Choose a booking page', 'automatenexus-crm' ),
		instructions: __(
			"Show one of your CRM's booking pages. Bookings go straight into the CRM.",
			'automatenexus-crm'
		),
		none: __(
			'This workspace has no public booking pages yet.',
			'automatenexus-crm'
		),
		make: __( 'Make a booking page in the CRM', 'automatenexus-crm' ),
		gone: __(
			'A booking page that is no longer public',
			'automatenexus-crm'
		),
		listed: ( workspace ) =>
			sprintf(
				/* translators: %s: a workspace, such as "Bloom & Stem · Main". */
				__( 'Public booking pages in %s', 'automatenexus-crm' ),
				workspace
			),
		buttonDefault: __( 'Book a time', 'automatenexus-crm' ),
		opens: __(
			'On the page, this button opens the booking page in a window.',
			'automatenexus-crm'
		),
		edit: __( 'Open in CRM', 'automatenexus-crm' ),
		hint: __(
			'Times, questions and colours are set in the CRM.',
			'automatenexus-crm'
		),
		connect: __(
			'Connect this site to AutomateNexus CRM to choose a booking page.',
			'automatenexus-crm'
		),
	};
}

export function makeEdit( kind ) {
	const isForm = kind === 'form';
	const refKey = isForm ? 'formId' : 'slug';
	const words = wordsFor( kind );

	return function Edit( { attributes, setAttributes } ) {
		const data = useEmbeds();
		const blockProps = useBlockProps( {
			className: 'ancrm-block ancrm-block--' + kind,
		} );
		const items = ( isForm ? data.forms : data.pages ) || [];
		const ref = attributes[ refKey ] || '';
		const chosen = items.find( ( item ) =>
			isForm ? item.id === ref : item.slug === ref
		);
		const set = ( name ) => ( value ) =>
			setAttributes( { [ name ]: value } );

		const options = [ { value: '', label: words.choose } ].concat(
			items.map( ( item ) => ( {
				value: isForm ? item.id : item.slug,
				label: item.name,
			} ) )
		);
		if ( ref && ! chosen && ! data.loading ) {
			options.push( { value: ref, label: words.gone } );
		}

		const picker = ( hideLabel ) =>
			el( SelectControl, {
				label: words.panel,
				hideLabelFromVision: hideLabel,
				value: ref,
				options,
				onChange: set( refKey ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
				help: data.workspace
					? words.listed( data.workspace )
					: undefined,
			} );

		const editUrl =
			chosen && isForm
				? chosen.edit
				: data.manage &&
					( isForm ? data.manage.forms : data.manage.booking );

		const inspector = el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: words.panel },
				picker( true ),
				el(
					Button,
					{
						variant: 'link',
						onClick: data.refresh,
						disabled: data.loading,
						className: 'ancrm-block__refresh',
					},
					__( 'Refresh the list', 'automatenexus-crm' )
				)
			),
			el(
				PanelBody,
				{ title: __( 'Show it', 'automatenexus-crm' ) },
				el(
					ToggleGroupControl,
					{
						label: __( 'Show it', 'automatenexus-crm' ),
						hideLabelFromVision: true,
						value: attributes.display,
						isBlock: true,
						onChange: set( 'display' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					},
					el( ToggleGroupControlOption, {
						value: 'inline',
						label: __( 'On the page', 'automatenexus-crm' ),
					} ),
					el( ToggleGroupControlOption, {
						value: 'button',
						label: __( 'Behind a button', 'automatenexus-crm' ),
					} )
				),
				attributes.display === 'button' &&
					el( TextControl, {
						label: __( 'Button text', 'automatenexus-crm' ),
						value: attributes.buttonText,
						placeholder: words.buttonDefault,
						onChange: set( 'buttonText' ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} )
			),
			el(
				PanelBody,
				{ title: __( 'Width', 'automatenexus-crm' ) },
				el( SelectControl, {
					label: __( 'Width', 'automatenexus-crm' ),
					value: attributes.width,
					options: [
						{
							value: 'full',
							label: __( 'Full width', 'automatenexus-crm' ),
						},
						{
							value: 'wide',
							label: __( 'Wide (720 px)', 'automatenexus-crm' ),
						},
						{
							value: 'narrow',
							label: __( 'Narrow (480 px)', 'automatenexus-crm' ),
						},
					],
					onChange: set( 'width' ),
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				el( SelectControl, {
					label: __( 'Corners', 'automatenexus-crm' ),
					value: attributes.corners,
					options: [
						{
							value: 'rounded',
							label: __( 'Rounded', 'automatenexus-crm' ),
						},
						{
							value: 'square',
							label: __( 'Square', 'automatenexus-crm' ),
						},
					],
					onChange: set( 'corners' ),
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				el( 'p', { className: 'ancrm-block__hint' }, words.hint )
			)
		);

		const toolbar = el(
			BlockControls,
			{ group: 'block' },
			el(
				ToolbarGroup,
				null,
				el( ToolbarDropdownMenu, {
					icon: null,
					text:
						attributes.display === 'button'
							? __( 'Button', 'automatenexus-crm' )
							: __( 'Inline', 'automatenexus-crm' ),
					label: __( 'Show it', 'automatenexus-crm' ),
					controls: [
						{
							title: __( 'On the page', 'automatenexus-crm' ),
							isActive: attributes.display !== 'button',
							onClick: () =>
								setAttributes( { display: 'inline' } ),
						},
						{
							title: __( 'Behind a button', 'automatenexus-crm' ),
							isActive: attributes.display === 'button',
							onClick: () =>
								setAttributes( { display: 'button' } ),
						},
					],
				} ),
				editUrl &&
					el( ToolbarButton, {
						text: words.edit + ' ↗',
						label: words.edit,
						href: editUrl,
						target: '_blank',
						rel: 'noopener noreferrer',
					} )
			)
		);

		let body;
		if (
			data.loading &&
			! data.forms.length &&
			! data.pages.length &&
			data.connected === undefined
		) {
			body = el(
				Placeholder,
				{ icon: mark, label: words.title },
				el( Spinner )
			);
		} else if ( data.connected === false ) {
			body = el(
				Placeholder,
				{ icon: mark, label: words.title, instructions: words.connect },
				data.connect &&
					el(
						Button,
						{
							variant: 'primary',
							href: data.connect,
							target: '_blank',
						},
						__(
							'Connect to AutomateNexus CRM',
							'automatenexus-crm'
						)
					)
			);
		} else if ( ! ref ) {
			body = el(
				Placeholder,
				{
					icon: mark,
					label: words.title,
					instructions: items.length
						? words.instructions
						: words.none,
				},
				items.length
					? picker( true )
					: editUrl &&
							el( ExternalLink, { href: editUrl }, words.make ),
				data.loading && el( Spinner )
			);
		} else if ( attributes.display === 'button' ) {
			body = el(
				'div',
				{ className: 'ancrm-block__button' },
				el(
					'span',
					{ className: 'wp-element-button' },
					attributes.buttonText || words.buttonDefault
				),
				el( 'p', { className: 'ancrm-block__hint' }, words.opens )
			);
		} else {
			// In the editor Meta never hears of anyone: the CRM is told so in every frame's address.
			const src = chosen
				? chosen.url
				: data.origin +
					( isForm
						? '/form/' +
							encodeURIComponent( ref ) +
							'?ax_consent=denied'
						: '/book/' +
							encodeURIComponent( ref ) +
							'?embed=true&ax_consent=denied' );
			body = el(
				'div',
				{
					className:
						'ancrm-block__inline is-width-' + attributes.width,
				},
				el( CrmFrame, {
					src,
					origin: data.origin,
					title: chosen ? chosen.name : words.title,
					corners: attributes.corners,
					initialHeight: isForm ? 560 : 720,
				} )
			);
		}

		return el(
			Fragment,
			null,
			toolbar,
			inspector,
			el(
				'div',
				blockProps,
				data.error &&
					el(
						Notice,
						{ status: 'warning', isDismissible: false },
						data.error
					),
				body
			)
		);
	};
}
