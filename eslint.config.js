const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaultConfig,
	{
		ignores: [
			'release/**',
			'dist/**',
			'docs-built/**',
			'gulp-tasks/**',
			'wp-hooks-docs/**',
			'artifacts/**',
		],
	},
	{
		settings: {
			'import/core-modules': [
				'@wordpress/a11y',
				'@wordpress/api-fetch',
				'@wordpress/api-request',
				'@wordpress/blob',
				'@wordpress/block-editor',
				'@wordpress/blocks',
				'@wordpress/components',
				'@wordpress/compose',
				'@wordpress/data',
				'@wordpress/date',
				'@wordpress/dom-ready',
				'@wordpress/dom',
				'@wordpress/edit-post',
				'@wordpress/element',
				'@wordpress/hooks',
				'@wordpress/i18n',
				'@wordpress/keyboard-shortcuts',
				'@wordpress/keycodes',
				'@wordpress/plugins',
				'@wordpress/primitives',
				'@wordpress/rich-text',
				'@wordpress/url',
				'jquery',
				'underscore',
			],
		},
		rules: {
			'import/no-extraneous-dependencies': [
				'error',
				{
					packageDir: [ './', './node_modules/@wordpress/scripts' ],
				},
			],
		},
	},
];
