#!/bin/bash

set -e

# This script generates a POT file for a WordPress plugin or theme using WP-CLI.
# This script will run with npm run makepot command.
#
# @since 2.0.0

if ! command -v wp &>/dev/null; then
	echo "Error: wp cli could not be found. Please install wp cli and try again." >&2
	exit 1
fi

# The PHP and JavaScript files that ship in the release package (see .distignore).
FILES='distributor.php,assets/img/*,dist/**/*,includes/**/*,templates/**/*,vendor/yahnis-elsts/plugin-update-checker/**/*'

# Run the WP-CLI command.
# This command will generate a POT file in the root directory of the plugin and store it in lang directory.
wp i18n make-pot . --include="$FILES"

echo '.pot file updated'
