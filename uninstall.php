<?php
/**
 * Limpieza al desinstalar Ariadne Backup & Restore.
 *
 * No se borra wp-content/ariadne-private porque puede contener backups del
 * usuario. Solo se retiran la capacidad y la opción de configuración propias.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$roles = wp_roles();
foreach ( array_keys( (array) $roles->roles ) as $role_name ) {
	$role = get_role( $role_name );
	if ( $role && $role->has_cap( 'bk_manage_backups' ) ) {
		$role->remove_cap( 'bk_manage_backups' );
	}
}

delete_option( 'ariadne_account_free_gb' );
