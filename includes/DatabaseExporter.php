<?php

namespace Ariadne\BackupRestore;

/**
 * Exportador SQL con prefijo neutro y reemplazo de URLs sin tocar la BD origen.
 *
 * Lee cada tabla por bloques (clave primaria cuando existe, LIMIT/OFFSET como
 * respaldo) para no cargar tablas grandes completas en memoria. Pensado para
 * sitios pequeños, medianos y bases con postmeta muy voluminosa en hosting
 * compartido con memory_limit ajustado.
 */
final class DatabaseExporter {

	use Singleton;

	/**
	 * Filas por consulta. Con filas de ~2-3 KB el lote ronda unos pocos MB;
	 * suficiente para mantener bajo el pico de memoria sin multiplicar consultas.
	 */
	const CHUNK_ROWS = 500;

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

		$tables = $this->list_tables( $source_prefix );
		$stats  = array(
			'tables'        => 0,
			'rows'          => 0,
			'bytes'         => 0,
			'views_skipped' => 0,
		);

		foreach ( $tables as $table => $table_type ) {
			if ( in_array( $table, $excluded, true ) ) {
				continue;
			}

			// Las vistas no se pueden reconstruir con el prefijo neutro sin
			// arrastrar nombres de BD/definer del origen; se omiten y se
			// informa el conteo en las estadísticas.
			if ( 'BASE TABLE' !== $table_type ) {
				$stats['views_skipped']++;
				continue;
			}

			$short   = substr( $table, strlen( $source_prefix ) );
			$neutral = $token . $short;

			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_A );
			$ddl    = (string) ( $create['Create Table'] ?? '' );
			// El nombre neutral ya incluye el sufijo de la tabla: hay que
			// sustituir solo el prefijo, no pegar el nombre completo otra vez.
			$ddl = str_replace( '`' . $source_prefix, '`' . $token, $ddl );
			$ddl = str_replace( 'CONSTRAINT `' . $source_prefix, 'CONSTRAINT `' . $token, $ddl );

			gzwrite( $gz, 'DROP TABLE IF EXISTS `' . $neutral . "`;\n" );
			gzwrite( $gz, $ddl . ";\n\n" );

			$columns = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
					$table
				)
			);
			if ( empty( $columns ) ) {
				continue;
			}

			$column_list = '`' . implode( '`, `', $columns ) . '`';
			$primary_key = $this->primary_key( $table );
			$stats['tables']++;

			$last_id = null;
			$offset  = 0;

			do {
				if ( '' !== $primary_key ) {
					if ( null === $last_id ) {
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT * FROM `{$table}` ORDER BY `{$primary_key}` ASC LIMIT %d",
								self::CHUNK_ROWS
							),
							ARRAY_A
						);
					} else {
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT * FROM `{$table}` WHERE `{$primary_key}` > %s ORDER BY `{$primary_key}` ASC LIMIT %d",
								$last_id,
								self::CHUNK_ROWS
							),
							ARRAY_A
						);
					}
				} else {
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT * FROM `{$table}` LIMIT %d OFFSET %d",
							self::CHUNK_ROWS,
							$offset
						),
						ARRAY_A
					);
				}

				if ( empty( $rows ) ) {
					break;
				}

				$this->write_rows( $gz, $neutral, $column_list, $columns, $rows, $source_prefix, $token, $url_pairs, $insert_size, $stats );

				if ( '' !== $primary_key ) {
					$last_row = end( $rows );
					$last_id  = (string) ( $last_row[ $primary_key ] ?? '' );
				} else {
					$offset += count( $rows );
				}
			} while ( count( $rows ) >= self::CHUNK_ROWS );

			gzwrite( $gz, "\n" );
		}

		gzclose( $gz );
		$stats['bytes'] = is_file( $out_file ) ? filesize( $out_file ) : 0;

		return $stats;
	}

	/**
	 * Tablas base y vistas con el prefijo indicado.
	 *
	 * @param string $prefix
	 * @return array<string,string> nombre => tipo
	 */
	private function list_tables( $prefix ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ),
			ARRAY_N
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row[0] ) ) {
				continue;
			}
			$out[ (string) $row[0] ] = (string) ( $row[1] ?? 'BASE TABLE' );
		}
		return $out;
	}

	/**
	 * Devuelve la columna si la tabla tiene una clave primaria de una sola
	 * columna; de lo contrario '' para usar LIMIT/OFFSET.
	 *
	 * @param string $table
	 * @return string
	 */
	private function primary_key( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( ! is_array( $keys ) || 1 !== count( $keys ) ) {
			return '';
		}
		return (string) ( $keys[0]['Column_name'] ?? '' );
	}

	/**
	 * Procesa un bloque de filas y escribe los INSERT de 20 en 20.
	 *
	 * @param resource $gz
	 * @param string   $neutral
	 * @param string   $column_list
	 * @param array    $columns
	 * @param array    $rows
	 * @param string   $source_prefix
	 * @param string   $token
	 * @param array    $url_pairs
	 * @param int      $insert_size
	 * @param array    $stats
	 * @return void
	 */
	private function write_rows( $gz, $neutral, $column_list, array $columns, array $rows, $source_prefix, $token, array $url_pairs, $insert_size, array &$stats ) {
		global $wpdb;
		$buffer = array();
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $columns as $column ) {
				$value = array_key_exists( $column, $row ) ? $row[ $column ] : null;

				if ( null === $value ) {
					$values[] = 'NULL';
					continue;
				}

				$value = $this->replace_in_value( $value, $url_pairs );

				if ( in_array( $column, array( 'option_name', 'meta_key' ), true ) ) {
					$value = $this->replace_prefix_in_value( $value, $source_prefix, $token );
				}

				// `wpdb::prepare()` protege los `%` de los valores con un hash
				// temporal que normalmente restaura el filtro `query` al
				// ejecutar la consulta. Aquí el SQL se escribe directo al
				// volcado, así que hay que restaurar ese `%` a mano; si no,
				// post_name/URLs con percent-encoding salen corruptos.
				$quoted = (string) $wpdb->prepare( '%s', $value );
				if ( method_exists( $wpdb, 'remove_placeholder_escape' ) ) {
					$quoted = $wpdb->remove_placeholder_escape( $quoted );
				}
				$values[] = $quoted;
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
