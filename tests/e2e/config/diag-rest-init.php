<?php
// Temporary SQUARE-477 diagnostics: log what fires rest_api_init during a WP-CLI command, and peak memory.
WP_CLI::add_wp_hook(
	'rest_api_init',
	function () {
		static $logged = false;
		if ( $logged ) {
			return;
		}
		$logged = true;
		$trace  = implode( "\n  ", wp_debug_backtrace_summary( null, 0, false ) );
		fwrite( STDERR, 'DIAG rest_api_init at ' . round( memory_get_usage( true ) / 1048576 ) . "MB, called from:\n  " . $trace . "\n" );
	},
	0
);
register_shutdown_function(
	function () {
		fwrite( STDERR, 'DIAG peak memory ' . round( memory_get_peak_usage( true ) / 1048576 ) . "MB\n" );
	}
);
