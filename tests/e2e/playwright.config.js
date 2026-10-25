/**
 * Browser tests on the wp-env site (http://localhost:8888; WP_ENV_DIR and
 * WP_BASE_URL point them at another, such as tests/e2e/oldest on 8890) against
 * the stub CRM (tests/e2e/stub-crm.mjs, http://localhost:9123). See tests/README.md.
 */
const { defineConfig, devices } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: './specs',
	outputDir: './.results',
	timeout: 120000,
	expect: { timeout: 15000 },
	workers: 1,
	fullyParallel: false,
	retries: 0,
	reporter: [ [ 'list' ] ],
	globalSetup: require.resolve( './global-setup.js' ),
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8888',
		storageState: __dirname + '/.auth/admin.json',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		viewport: { width: 1280, height: 900 },
	},
	webServer: {
		command: 'node stub-crm.mjs',
		port: 9123,
		reuseExistingServer: true,
	},
} );
