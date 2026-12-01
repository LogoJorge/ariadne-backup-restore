<?php
/**
 * Plugin Name: Ariadne Backup & Restore
 * Description: Backup y restauración completos desde el backend de WordPress, con un único archivo .wpbk, prefijo refactorizable y rollback.
 * Version: 0.1.7
 * Requires at least: 6.0
 * Author: Ariadne
 * License: GPL-2.0 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ariadne-backup-restore
 */

namespace Ariadne\BackupRestore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARIADNE_VERSION', '0.1.7' );
define( 'ARIADNE_FILE', __FILE__ );
define( 'ARIADNE_DIR', plugin_dir_path( __FILE__ ) );
define( 'ARIADNE_URL', plugin_dir_url( __FILE__ ) );
define( 'ARIADNE_FORMAT_VERSION', '1' );
define( 'ARIADNE_PREFIX_TOKEN', '__BKPREFIX__' );

spl_autoload_register(
	function ( $class ) {
		$prefix = 'Ariadne\\BackupRestore\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$file     = ARIADNE_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Única instancia del plugin.
 *
 * @return Plugin
 */
function ariadne_plugin() {
	static $instance = null;
	if ( null === $instance ) {
		$instance = new Plugin();
	}
	return $instance;
}

ariadne_plugin()->init();
