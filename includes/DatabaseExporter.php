<?php

namespace Ariadne\BackupRestore;

/**
 * Exportador SQL con prefijo neutro y reemplazo de URLs sin tocar la BD origen.
 *
 * Pensado para sitios pequeños y medianos en el banco de pruebas. El bucle
 * por filas evita cargar todas las tablas en memoria a la vez.
 */
final class DatabaseExporter {

	use Singleton;

	/**
	 * @param array  $options
	 * @param string $out_file
	 * @param array  $url_pairs
	 * @return array Estadísticas.
	 */
	public function export( array $options, $out_file, array $url_pairs ) {
		global $wpdb;

		$source_prefix = $wpdb->prefix;
		$token         = ARIADNE_PREFIX_TOKEN;
		$excluded      = array_map( 'strval', (array) ( $options['excluded_tables'] ?? array() ) );
		$insert_size   = 20;

		$gz = gzopen( $out_file, 'wb' );
		if ( false === $gz ) {
			throw new \RuntimeException( __( 'No se pudo crear el SQL comprimido.', 'ariadne-backup-restore' ) );
		}

		gzwrite( $gz, "-- Ariadne Backup & Restore\n" );
		gzwrite( $gz, '-- Prefijo neutro: ' . $token . "\n" );
		gzwrite( $gz, "-- Generado: " . current_time( 'c' ) . "\n\n" );

		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $source_prefix ) . '%' ) );
		$stats  = array(
			'tables' => 0,
			'rows'   => 0,
			'bytes'  => 0,
		);

		foreach ( $tables as $table ) {
			if ( in_array( $table, $excluded, true ) ) {
				continue;
			}

			$short = substr( $table, strlen( $source_prefix ) );
			$neutral = $token . $short;

			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_A );
			$ddl = (string) ( $create['Create Table'] ?? '' );
			// El nombre neutral ya incluye el sufijo de la tabla: hay que
			// sustituir solo el prefijo, no pegar el nombre completo otra vez.
			$ddl = str_replace( '`' . $source_prefix, '`' . $token, $ddl );
			$ddl = str_replace( 'CONSTRAINT `' . $source_prefix, 'CONSTRAINT `' . $token, $ddl );

			gzwrite( $gz, 'DROP TABLE IF EXISTS `' . $neutral . "`;\n" );
			gzwrite( $gz, $ddl . ";\n\n" );

			$columns = $wpdb->get_col( "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' ORDER BY ORDINAL_POSITION" );
			if ( empty( $columns ) ) {
				continue;
			}

			$column_list = '`' . implode( '`, `', $columns ) . '`';
			$rows        = $wpdb->get_results( "SELECT * FROM `{$table}`", ARRAY_A );
			$stats['tables']++;

			$buffer = array();
			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $columns as $column ) {
					$value = $row[ $column ] ?? null;

					if ( null === $value ) {
						$values[] = 'NULL';
						continue;
					}

					$value = $this->replace_in_value( $value, $url_pairs );

					if ( in_array( $column, array( 'option_name', 'meta_key' ), true ) ) {
						$value = $this->replace_prefix_in_value( $value, $source_prefix, $token );
					}

					$values[] = (string) $wpdb->prepare( '%s', $value );
				}

				$buffer[] = '(' . implode( ',', $values ) . ')';
				$stats['rows']++;

				if ( count( $buffer ) >= $insert_size ) {
					$this->write_insert( $gz, $neutral, $column_list, $buffer );
					$buffer = array();
				}
			}

			if ( ! empty( $buffer ) ) {
				$this->write_insert( $gz, $neutral, $column_list, $buffer );
			}

			gzwrite( $gz, "\n" );
		}

		gzclose( $gz );
		$stats['bytes'] = is_file( $out_file ) ? filesize( $out_file ) : 0;

		return $stats;
	}

	/**
	 * @param resource $gz
	 * @param string   $table
	 * @param string   $columns
	 * @param array    $rows
	 * @return void
	 */
	private function write_insert( $gz, $table, $columns, array $rows ) {
		gzwrite( $gz, 'INSERT INTO `' . $table . '` (' . $columns . ") VALUES\n" );
		gzwrite( $gz, implode( ",\n", $rows ) . ";\n" );
	}

	/**
	 * Reemplazo seguro con datos serializados. Centralizado en UrlRewriter
	 * para que exportación y restauración usen exactamente la misma regla.
	 *
	 * @param mixed $value
	 * @param array $pairs
	 * @return mixed
	 */
	private function replace_in_value( $value, array $pairs ) {
		return UrlRewriter::instance()->replace( $value, $pairs );
	}

	/**
	 * @param mixed  $value
	 * @param string $old_prefix
	 * @param string $token
	 * @return mixed
	 */
	private function replace_prefix_in_value( $value, $old_prefix, $token ) {
		if ( is_string( $value ) && 0 === strpos( $value, $old_prefix ) ) {
			return $token . substr( $value, strlen( $old_prefix ) );
		}
		return $value;
	}
}
