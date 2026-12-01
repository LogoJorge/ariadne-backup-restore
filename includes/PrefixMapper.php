<?php

namespace Ariadne\BackupRestore;

/**
 * Refactorización de prefijo de tablas y de claves internas.
 *
 * El error histórico que originó este plugin no fue importar el SQL, sino
 * dejar `wp_*` mientras wp-config.php leía otro prefijo, y no ajustar
 * `option_name`/`meta_key`.
 */
final class PrefixMapper {

	use Singleton;

	/**
	 * @param string $prefix
	 * @return bool
	 */
	public function valid_prefix( $prefix ) {
		return is_string( $prefix ) && preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) && strlen( $prefix ) <= 60;
	}

	/**
	 * Convierte el prefijo real del SQL al marcador neutro.
	 *
	 * @param string $sql
	 * @param string $source_prefix
	 * @return string
	 */
	public function neutralize( $sql, $source_prefix ) {
		if ( ! $this->valid_prefix( $source_prefix ) ) {
			return $sql;
		}

		$sql = str_replace( '`' . $source_prefix, '`' . ARIADNE_PREFIX_TOKEN, $sql );
		$sql = preg_replace( '/\b' . preg_quote( $source_prefix, '/' ) . '(?=[A-Za-z0-9_]*\s*\()/i', ARIADNE_PREFIX_TOKEN, $sql );

		// Claves internas: option_name, meta_key y user_roles.
		$sql = str_replace( "'" . $source_prefix, "'" . ARIADNE_PREFIX_TOKEN, $sql );

		return $sql;
	}

	/**
	 * Resuelve el marcador neutro al prefijo del destino.
	 *
	 * @param string $sql
	 * @param string $target_prefix
	 * @return string|\WP_Error
	 */
	public function resolve( $sql, $target_prefix ) {
		if ( ! $this->valid_prefix( $target_prefix ) ) {
			return new \WP_Error( 'ariadne_bad_prefix', __( 'El prefijo destino no es válido.', 'ariadne-backup-restore' ) );
		}
		return str_replace( ARIADNE_PREFIX_TOKEN, $target_prefix, $sql );
	}

	/**
	 * Ajusta option_name y meta_key cuando las tablas ya están renombradas.
	 *
	 * Se usa ESCAPE '|' en lugar de '\_' porque NO_BACKSLASH_ESCAPES puede
	 * estar activo en el servidor.
	 *
	 * @param string $old_prefix
	 * @param string $new_prefix
	 * @return true|\WP_Error
	 */
	public function rewrite_internal_keys( $old_prefix, $new_prefix ) {
		global $wpdb;

		if ( ! $this->valid_prefix( $old_prefix ) || ! $this->valid_prefix( $new_prefix ) ) {
			return new \WP_Error( 'ariadne_bad_prefix', __( 'Prefijo inválido.', 'ariadne-backup-restore' ) );
		}

		$pattern = $old_prefix . '|_%';

		$options = $wpdb->options;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$options}` SET option_name = CONCAT(%s, SUBSTRING(option_name, %d)) WHERE option_name LIKE %s ESCAPE '|'",
				$new_prefix,
				strlen( $old_prefix ) + 1,
				$pattern
			)
		);

		$usermeta = $wpdb->usermeta;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$usermeta}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s ESCAPE '|'",
				$new_prefix,
				strlen( $old_prefix ) + 1,
				$pattern
			)
		);

		return true;
	}

	/**
	 * Lista tablas que empiezan por un prefijo.
	 *
	 * @param string $prefix
	 * @return array
	 */
	public function tables_with_prefix( $prefix ) {
		global $wpdb;
		if ( ! $this->valid_prefix( $prefix ) ) {
			return array();
		}
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * Simulación de refactorización: qué tablas y claves cambiarían.
	 *
	 * @param string $old_prefix
	 * @param string $new_prefix
	 * @return array
	 */
	public function preview( $old_prefix, $new_prefix ) {
		global $wpdb;

		$tables = $this->tables_with_prefix( $old_prefix );
		$option_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM `{$wpdb->options}` WHERE option_name LIKE %s ESCAPE '|' LIMIT 200",
				$old_prefix . '|_%'
			)
		);

		return array(
			'old_prefix'   => $old_prefix,
			'new_prefix'   => $new_prefix,
			'tables'       => $tables,
			'option_keys'  => $option_keys,
			'would_rename' => count( $tables ),
		);
	}
}
