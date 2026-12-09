// WordPress provides @wordpress/* at runtime (as wp.* globals), so they aren't npm dependencies.
module.exports = [
	...require( '@wordpress/scripts/config/eslint.config.cjs' ),
	{
		settings: {
			'import/core-modules': [
				'@wordpress/blocks',
				'@wordpress/block-editor',
				'@wordpress/components',
				'@wordpress/i18n',
			],
		},
	},
];
