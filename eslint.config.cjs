/**
 * wp-scripts' ESLint config, with the @wordpress packages the blocks import
 * known as what they are: provided by WordPress at run time (webpack maps them
 * to the wp.* globals), so not installed here.
 */
const defaults = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaults,
	{
		files: [ 'src/**/*.js' ],
		settings: {
			'import/core-modules': [
				'@wordpress/api-fetch',
				'@wordpress/block-editor',
				'@wordpress/blocks',
				'@wordpress/components',
				'@wordpress/element',
				'@wordpress/i18n',
				'@wordpress/primitives',
			],
		},
	},
	{
		files: [ 'tests/e2e/**/*.{js,mjs}' ],
		rules: {
			'no-console': 'off',
			'jest/no-done-callback': 'off',
			'jest/valid-title': 'off',
		},
	},
];
