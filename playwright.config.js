const { defineConfig } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: './tests/e2e',
	timeout: 45_000,
	retries: 0,
	workers: 1,
	use: {
		baseURL: process.env.WP_BASE_URL || 'http://vibe-photo.local',
		headless: true,
		viewport: { width: 1440, height: 900 },
		screenshot: 'only-on-failure',
		trace: 'retain-on-failure',
	},
} );
