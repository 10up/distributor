<?php
/**
 * Add connection AMP template
 *
 * @package  distributor
 */

// phpcs:disable WordPressVIPMinimum.Security.Mustache.OutputNotation -- the browser fills in these templates.
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
?>

<script id="dt-add-connection" type="text/plain" template="amp-mustache" data-ampdevmode>
	{{#connection}}
		<button
			class="add-connection{{#added}} added{{/added}}{{#syndicated}} syndicated{{/syndicated}}"
			data-connection-type="{{{type}}}"
			data-connection-id="{{{id}}}"
		>
			{{#internal}}
				<span>{{{url}}}</span>
			{{/internal}}
			{{^internal}}
				<span>{{{name}}}</span>
			{{/internal}}

			{{#syndicated}}
				<a href="{{{syndicated}}}"><?php esc_html_e( 'View', 'distributor' ); ?></a>
			{{/syndicated}}
		</button>
	{{/connection}}
</script>
