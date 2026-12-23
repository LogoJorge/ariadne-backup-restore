<?php

namespace Ariadne\BackupRestore;

/**
 * Motor de restauración por fases, ejecutado solo desde WP-Admin.
 */
final class RestoreEngine {

	use Singleton;

	const BATCH_BYTES = 2 * 1024 * 1024;

	/**
	 * Comprobación ligera del paquete ya extraído.
	 *
	 * La verificación SHA-256 es opcional desde 0.1.5: en hosting compartido
	 * recorrer el paquete completo consume demasiados recursos. El operador
	 * puede pedirla con «Verificación SHA-256 completa» y, aunque falle, el
	 * error se trata como aviso en Ajax.php; nunca bloquea la restauración.
	 *
	 * @param string $package_dir
	 * @param string $target_prefix
	 * @param bool   $verify_integrity
	 * @return true|\WP_Error
	 */
	public function preflight( $package_dir, $target_prefix, $verify_integrity = false ) {
		if ( ! empty( $verify_integrity ) ) {
			$integrity = Checksums::instance()->verify_directory( $package_dir );
			if ( is_wp_error( $integrity ) ) {
				return $integrity;
			}
		}

		$manifest = Manifest::instance()->validate_file( $package_dir . '/manifest.json' );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		if ( ! PrefixMapper::instance()->valid_prefix( $target_prefix ) ) {
			return new \WP_Error( 'ariadne_bad_prefix', __( 'Prefijo destino no válido.', 'ariadne-backup-restore' ) );
		}

		$plan = json_decode( (string) file_get_contents( $package_dir . '/restore-plan.json' ), true );
		if ( is_array( $plan ) && ! empty( $plan['engine_version'] ) && version_compare( (string) $plan['engine_version'], ARIADNE_VERSION, '>' ) ) {
			return new \WP_Error(
				'ariadne_engine_version',
				sprintf( __( 'El paquete necesita el motor %s; este sitio tiene %s.', 'ariadne-backup-restore' ), $plan['engine_version'], ARIADNE_VERSION )
			);
		}

		return true;
	}

	/**
	 * Genera los pares de reescritura desde el paquete hasta ESTE sitio.
	 *
	 * Se llama en «Analizar archivo» y también dentro de la fase preflight del
	 * motor. Así, aunque se pulse «Iniciar restauración» sin analizar, las
	 * opciones home y siteurl se reescriben igualmente. El destino nunca se
	 * guarda en el manifiesto: se calcula aquí, en el sitio que restauró.
	 *
	 * @param array $manifest Datos leídos de manifest.json.
	 * @param array $extra    Pares escritos a mano en el panel.
	 * @return array
	 */
	public function destination_url_pairs( array $manifest, array $extra = array() ) {
		$pairs = array();
		foreach ( $extra as $pair ) {
			if ( is_array( $pair ) ) {
				$pairs[] = $pair;
			}
		}

		$source_home = (string) ( $manifest['source_site_url'] ?? '' );
		$source_site = (string) ( $manifest['source_admin_url'] ?? '' );
		$home        = home_url();
		$site        = site_url();

		// Paquetes antiguos no traían source_admin_url. Si el destino usa una
		// subcarpeta distinta para WordPress, se deduce la ruta de origen.
		if ( '' === $source_site && '' !== $source_home ) {
			$home_path = rtrim( (string) ( wp_parse_url( $home, PHP_URL_PATH ) ?? '' ), '/' );
			$site_path = rtrim( (string) ( wp_parse_url( $site, PHP_URL_PATH ) ?? '' ), '/' );
			$source_site = $home_path === $site_path
				? $source_home
				: rtrim( $source_home, '/' ) . $site_path;
		}

		if ( '' !== $source_home ) {
			$pairs[] = array( 'from' => $source_home, 'to' => $home );
		}
		if ( '' !== $source_site && untrailingslashit( $source_site ) !== untrailingslashit( $source_home ) ) {
			$pairs[] = array( 'from' => $source_site, 'to' => $site );
		}

		return UrlRewriter::instance()->normalize( $pairs );
	}

	/**
	 * @param string $operation_id
	 * @param string $phase
	 * @param array  $options
	 * @return array
	 */
	public function execute_phase( $operation_id, $phase, array $options ) {
		global $wpdb;

		ignore_user_abort( true );
		@set_time_limit( 0 );

		$state = StateStore::instance()->get( $operation_id );
		if ( null === $state ) {
			return array( 'error' => __( 'Operación no encontrada.', 'ariadne-backup-restore' ) );
		}

		if ( ! in_array( $phase, StateStore::PHASES, true ) ) {
			return array( 'error' => __( 'Fase desconocida.', 'ariadne-backup-restore' ) );
		}

		// El navegador puede enviar una fase antigua (botón «Reanudar» de una
		// carga previa). Solo se permite la fase guardada o la siguiente.
		$allowed = $this->phase_allowed( $phase, (string) ( $state['phase'] ?? 'init' ) );
		if ( true !== $allowed ) {
			return array( 'error' => $allowed, 'phase' => $phase );
		}

		$dry_run      = ! empty( $options['dry_run'] );
		$target       = (string) ( $options['prefix_target'] ?? $wpdb->prefix );
		$current      = (string) ( $state['prefix_current'] ?? $wpdb->prefix );
		$old          = $target . 'old_';
		$extract_dir  = (string) ( $state['extract_dir'] ?? '' );
		$error        = null;
		$result       = array();

		// Modo mantenimiento solo durante este lote. WordPress devuelve 503
		// también a admin-ajax mientras .maintenance existe, así que hay que
		// retirarlo antes de responder para que el siguiente lote pueda entrar.
		if ( ! $dry_run && in_array( $phase, array( 'preserve', 'sql', 'prefix', 'users', 'urls', 'files' ), true ) ) {
			$this->set_maintenance( $operation_id, true );
		}

		switch ( $phase ) {
			case 'init':
				$result = array( 'mensaje' => __( 'Operación creada.', 'ariadne-backup-restore' ) );
				break;

			case 'preflight':
				// «Iniciar restauración» puede pulsarse sin haber analizado el
				// archivo en esta carga de página. Si no hay directorio extraído,
				// se reconstruye desde el .wpbk subido en vez de verificar la
				// raíz del servidor (que daba "no trae checksums.sha256").
				$prepared = $this->ensure_package_dir( $operation_id, $state, $extract_dir );
				if ( is_wp_error( $prepared ) ) {
					$error = $prepared->get_error_message();
					break;
				}
				$extract_dir = $prepared;
				$check = $this->preflight( $extract_dir, $target );
				if ( is_wp_error( $check ) ) {
					$error = $check->get_error_message();
					break;
				}

				$config_prefix = WpConfig::instance()->current_prefix();
				if ( ! $dry_run && '' !== $target && $target !== $config_prefix && empty( $options['sync_config'] ) ) {
					$error = sprintf(
						/* translators: 1: chosen prefix, 2: prefix in wp-config.php */
						__( 'El prefijo elegido (%1$s) no coincide con wp-config.php (%2$s). Activa «Actualizar wp-config.php automáticamente»; si no, la instalación dejará de cargar.', 'ariadne-backup-restore' ),
						$target,
						$config_prefix
					);
					break;
				}

				// Pares calculados aquí también: si no se calculan en este punto,
				// la fase «urls» no reescribe nada y WordPress sigue apuntando
				// al dominio declarado en el paquete.
				$manifest_raw = json_decode( (string) file_get_contents( $extract_dir . '/manifest.json' ), true );
				$manifest     = is_array( $manifest_raw ) ? $manifest_raw : array();
				$pairs        = $this->destination_url_pairs( $manifest, (array) ( $options['url_pairs'] ?? array() ) );
				$options['url_pairs']             = $pairs;
				$options['source_site_url']       = (string) ( $manifest['source_site_url'] ?? '' );
				$options['source_admin_url']      = (string) ( $manifest['source_admin_url'] ?? '' );
				$options['destination_url']       = home_url();
				$options['destination_admin_url'] = site_url();
				$options['created_at']            = (string) ( $manifest['created_at'] ?? '' );
				$options['prefix_current']        = $config_prefix;

				StateStore::instance()->update(
					$operation_id,
					array(
						'extract_dir'    => $extract_dir,
						'prefix_current' => $config_prefix,
						'options'        => $options,
						'preflight_ok'   => 1,
					)
				);

				$result = array(
					'mensaje'         => __( 'Preflight correcto.', 'ariadne-backup-restore' ),
					'url_pairs'       => $pairs,
					'source_site_url' => $options['source_site_url'],
					'destination_url' => $options['destination_url'],
				);
				// wp-config.php NO se toca aquí: se sincroniza justo antes de
				// importar el SQL para que un fallo en «preserve» no deje el
				// prefijo cambiado sin tablas.
				break;

			case 'preserve':
				if ( ! $dry_run ) {
					$this->drop_tables_with_prefix( $old );
					$renamed = $this->rename_tables( $current, $old );
					$this->restore_bootstrap_tables( $old, $target );
					$result = array( 'mensaje' => sprintf( __( 'Preservadas %d tablas y mantenido el arranque de WordPress.', 'ariadne-backup-restore' ), $renamed ) );
				} else {
					$result = array( 'mensaje' => __( 'Simulación: no se renombraron tablas.', 'ariadne-backup-restore' ) );
				}
				break;

			case 'sql':
				if ( $dry_run ) {
					$result = array( 'mensaje' => __( 'Simulación: SQL no ejecutado.', 'ariadne-backup-restore' ), 'done' => true );
					break;
				}
				// Sincronización del prefijo JUSTO ANTES del SQL. Si «preserve»
				// falla, wp-config.php sigue con el prefijo original y las
				// tablas *_old_* siguen intactas para revertir.
				if ( ! empty( $options['sync_config'] ) && empty( $state['config_synced'] ) ) {
					$synced = WpConfig::instance()->sync( $target, (string) ( $state['prefix_current'] ?? $current ) );
					if ( is_wp_error( $synced ) ) {
						$error = $synced->get_error_message();
						break;
					}
					$config_update = array( 'config_synced' => 1 );
					if ( ! empty( $synced['changed'] ) ) {
						$config_update['config_changed'] = 1;
						$config_update['config_backup']  = (string) $synced['backup'];
					}
					StateStore::instance()->update( $operation_id, $config_update );
					$state = (array) StateStore::instance()->get( $operation_id );
				}
				$sql_result = $this->import_sql_chunk( $extract_dir . '/database.sql.gz', (int) ( $state['offset'] ?? 0 ), $target );
				if ( is_wp_error( $sql_result ) ) {
					$error = $sql_result->get_error_message();
				} else {
					StateStore::instance()->update( $operation_id, array( 'offset' => $sql_result['offset'] ) );
					$result = $sql_result;
				}
				break;

			case 'prefix':
				$orphans = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM `{$target}options` WHERE option_name LIKE %s",
						$wpdb->esc_like( ARIADNE_PREFIX_TOKEN ) . '%'
					)
				);
				$result = array(
					'mensaje' => sprintf( __( 'Claves con prefijo neutro pendientes: %d.', 'ariadne-backup-restore' ), (int) $orphans ),
					'orphans' => (int) $orphans,
				);
				break;

			case 'users':
				if ( $dry_run ) {
					$result = array( 'mensaje' => __( 'Simulación: usuarios no modificados.', 'ariadne-backup-restore' ) );
					break;
				}
				$users = $this->apply_user_strategy( $target, $old, (string) ( $options['user_strategy'] ?? 'replace' ), (int) ( $options['default_author'] ?? 0 ) );
				if ( is_wp_error( $users ) ) {
					$error = $users->get_error_message();
				} else {
					$result = $users;
				}
				break;

			case 'urls':
				$pairs = UrlRewriter::instance()->normalize( (array) ( $options['url_pairs'] ?? array() ) );
				if ( empty( $pairs ) ) {
					$result = array( 'mensaje' => __( 'No hay URLs que reescribir.', 'ariadne-backup-restore' ), 'done' => true );
					break;
				}
				$rewrite = $this->rewrite_urls(
					$target,
					$pairs,
					(int) ( $state['url_table_index'] ?? 0 ),
					(int) ( $state['url_offset'] ?? 0 )
				);
				if ( is_wp_error( $rewrite ) ) {
					$error = $rewrite->get_error_message();
				} else {
					StateStore::instance()->update(
						$operation_id,
						array(
							'url_table_index' => (int) $rewrite['table_index'],
							'url_offset'      => (int) $rewrite['offset'],
						)
					);
					$result = $rewrite;
				}
				break;

			case 'files':
				if ( $dry_run ) {
					$result = array( 'mensaje' => __( 'Simulación: archivos no copiados.', 'ariadne-backup-restore' ) );
					break;
				}
				$result = $this->restore_files( $extract_dir . '/files' );
				break;

			case 'verify':
				$result = $this->verify( $target );
				break;

			case 'done':
				$result = array( 'mensaje' => __( 'Restauración terminada.', 'ariadne-backup-restore' ) );
				break;

			case 'cleanup':
				$result = array( 'mensaje' => __( 'Limpieza pendiente de confirmación.', 'ariadne-backup-restore' ) );
				break;
		}

		// Se retira al terminar el lote, antes de enviar la respuesta AJAX.
		$this->set_maintenance( $operation_id, false );

		if ( null !== $error ) {
			StateStore::instance()->update( $operation_id, array( 'phase' => $phase, 'error' => $error ) );
			StateStore::instance()->log( $operation_id, 'ERROR en ' . $phase . ': ' . $error );
			return array( 'error' => $error, 'phase' => $phase );
		}

		StateStore::instance()->log( $operation_id, 'Fase ' . $phase . ' completada' );
		StateStore::instance()->update( $operation_id, array( 'phase' => $phase, 'progress' => $result ) );

		$next = $this->next_phase( $phase, $result );
		return array_merge( $result, array( 'phase' => $phase, 'next' => $next ) );
	}

	/**
	 * @param string $phase
	 * @param array  $result
	 * @return string|null
	 */
	private function next_phase( $phase, array $result ) {
		if ( 'sql' === $phase && empty( $result['done'] ) ) {
			return 'sql';
		}
		if ( 'urls' === $phase && empty( $result['done'] ) ) {
			return 'urls';
		}
		if ( 'cleanup' === $phase ) {
			return null;
		}

		$index = array_search( $phase, StateStore::PHASES, true );
		if ( false === $index || ! isset( StateStore::PHASES[ $index + 1 ] ) ) {
			return null;
		}
		return StateStore::PHASES[ $index + 1 ];
	}

	/**
	 * Valida la transición de fases antes de ejecutar nada.
	 *
	 * El estado guardado es la única fuente de verdad. Un botón de una carga
	 * antigua no puede saltarse «preserve» ni marcar «done» sin verificar.
	 *
	 * @param string $phase   Fase solicitada.
	 * @param string $current Fase guardada en el estado.
	 * @return true|string true o el motivo del rechazo.
	 */
	private function phase_allowed( $phase, $current ) {
		$order = StateStore::PHASES;
		$want  = array_search( $phase, $order, true );
		$have  = array_search( $current, $order, true );

		if ( false === $want || false === $have ) {
			return __( 'El estado de la operación no es válido.', 'ariadne-backup-restore' );
		}

		if ( 'cleanup' === $phase ) {
			return __( 'La limpieza solo se ejecuta desde el botón con confirmación explícita.', 'ariadne-backup-restore' );
		}
		if ( 'preflight' === $phase ) {
			return in_array( $current, array( 'init', 'preflight' ), true )
				? true
				: __( 'La operación ya avanzó; usa «Reanudar» para continuar desde la fase guardada.', 'ariadne-backup-restore' );
		}
		if ( 'done' === $phase ) {
			return 'verify' === $current
				? true
				: __( 'La verificación debe ejecutarse antes de dar por terminada la restauración.', 'ariadne-backup-restore' );
		}

		if ( $want === $have || $want === $have + 1 ) {
			return true;
		}

		return sprintf(
			/* translators: 1: requested phase, 2: stored phase */
			__( 'Fase %1$s fuera de orden (estado guardado: %2$s). Usa «Reanudar».', 'ariadne-backup-restore' ),
			$phase,
			$current
		);
	}

	/**
	 * Decomprime database.sql.gz a un .sql plano una sola vez y lo devuelve.
	 * Leer el .gz con gzseek() en cada lote descomprime desde el inicio una y
	 * otra vez (O(n²)); el archivo plano permite fseek() O(1) por lote.
	 *
	 * @param string $file
	 * @return string|\WP_Error
	 */
	private function ensure_plain_sql( $file ) {
		if ( '.gz' !== substr( $file, -3 ) ) {
			return $file;
		}
		$plain = substr( $file, 0, -3 );
		if ( is_file( $plain ) && filesize( $plain ) > 0 ) {
			return $plain;
		}
		$gz = @gzopen( $file, 'rb' );
		if ( false === $gz ) {
			return new \WP_Error( 'ariadne_no_sql', __( 'No se encontró database.sql.gz en el paquete.', 'ariadne-backup-restore' ) );
		}
		$tmp = $plain . '.tmp';
		$out = @fopen( $tmp, 'wb' );
		if ( false === $out ) {
			gzclose( $gz );
			return new \WP_Error( 'ariadne_sql_plain', __( 'No se pudo preparar el SQL plano para importar.', 'ariadne-backup-restore' ) );
		}
		$ok = true;
		while ( ! gzeof( $gz ) ) {
			$chunk = gzread( $gz, 1048576 );
			if ( false === $chunk ) {
				$ok = false;
				break;
			}
			if ( '' === $chunk ) {
				continue;
			}
			if ( false === fwrite( $out, $chunk ) ) {
				$ok = false;
				break;
			}
		}
		gzclose( $gz );
		fclose( $out );
		if ( ! $ok || ! @rename( $tmp, $plain ) ) {
			@unlink( $tmp );
			return new \WP_Error( 'ariadne_sql_plain', __( 'No se pudo preparar el SQL plano para importar.', 'ariadne-backup-restore' ) );
		}
		return $plain;
	}

	/**
	 * @param string $file
	 * @param int    $offset
	 * @param string $target_prefix
	 * @return array|\WP_Error
	 */
	private function import_sql_chunk( $file, $offset, $target_prefix ) {
		global $wpdb;

		$plain = $this->ensure_plain_sql( $file );
		if ( is_wp_error( $plain ) ) {
			return $plain;
		}

		$handle = @fopen( $plain, 'rb' );
		if ( false === $handle ) {
			return new \WP_Error( 'ariadne_no_sql', __( 'No se encontró database.sql.gz en el paquete.', 'ariadne-backup-restore' ) );
		}
		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			fclose( $handle );
			return new \WP_Error( 'ariadne_sql_seek', __( 'No se pudo continuar la importación SQL.', 'ariadne-backup-restore' ) );
		}

		$buffer = '';
		$eof    = false;
		$target = self::BATCH_BYTES;
		$statements = array();
		while ( true ) {
			while ( ! $eof && strlen( $buffer ) < $target ) {
				$chunk = fread( $handle, 262144 );
				if ( false === $chunk || '' === $chunk ) {
					$eof = true;
					break;
				}
				$buffer .= $chunk;
				if ( feof( $handle ) ) {
					$eof = true;
				}
			}
			$statements = $this->split_statements( $buffer, $offset, $eof );
			if ( ! empty( $statements ) || $eof ) {
				break;
			}
			// Ninguna sentencia completa en el primer bloque (p. ej. una
			// sentencia de más de 2 MB): leer más antes de decidir.
			$target += self::BATCH_BYTES;
			if ( $target > 64 * 1024 * 1024 ) {
				fclose( $handle );
				return new \WP_Error( 'ariadne_sql_too_big', __( 'Una sentencia SQL individual supera el límite de 64 MB; no se puede importar de forma segura.', 'ariadne-backup-restore' ) );
			}
		}
		fclose( $handle );

		if ( empty( $statements ) ) {
			$done = $eof;
			if ( $done && $plain !== $file && is_file( $plain ) ) {
				@unlink( $plain );
			}
			return array(
				'offset'   => $offset,
				'executed' => 0,
				'done'     => $done,
				'mensaje'  => $done ? __( 'Fin del SQL.', 'ariadne-backup-restore' ) : __( 'Sin sentencias completas en este lote.', 'ariadne-backup-restore' ),
			);
		}

		$executed = 0;
		foreach ( $statements as $statement ) {
			$sql = PrefixMapper::instance()->resolve( $statement['sql'], $target_prefix );
			if ( is_wp_error( $sql ) ) {
				return $sql;
			}

			if ( false === $wpdb->query( $sql ) ) {
				return new \WP_Error( 'ariadne_sql_error', $wpdb->last_error );
			}
			$executed++;
			$offset = $statement['end'];
		}

		if ( $eof && $plain !== $file && is_file( $plain ) ) {
			@unlink( $plain );
		}

		return array(
			'offset'   => $offset,
			'executed' => $executed,
			'done'     => $eof,
			'mensaje'  => sprintf( __( 'Ejecutadas %d sentencias.', 'ariadne-backup-restore' ), $executed ),
		);
	}

	/**
	 * Separa sentencias SQL respetando cadenas, comillas escapadas ('' y \\'),
	 * identificadores con backticks y comentarios de línea o de bloque. Si
	 * $eof es true, incluye el resto final aunque no termine en punto y coma.
	 *
	 * @param string $buffer
	 * @param int    $offset
	 * @param bool   $eof
	 * @return array
	 */
	private function split_statements( $buffer, $offset = 0, $eof = false ) {
		$out = array();
		$start = 0;
		$len = strlen( $buffer );
		$quote = null;
		$escape = false;
		$line_comment = false;
		$block_comment = false;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $buffer[ $i ];
			$next = $i + 1 < $len ? $buffer[ $i + 1 ] : '';

			if ( $line_comment ) {
				if ( "\n" === $ch || "\r" === $ch ) {
					$line_comment = false;
				}
				continue;
			}
			if ( $block_comment ) {
				if ( '*' === $ch && '/' === $next ) {
					$block_comment = false;
					$i++;
				}
				continue;
			}
			if ( $escape ) {
				$escape = false;
				continue;
			}
			if ( null !== $quote ) {
				if ( '`' !== $quote && '\\' === $ch ) {
					$escape = true;
					continue;
				}
				if ( $ch === $quote ) {
					if ( $next === $quote ) {
						$i++;
						continue;
					}
					$quote = null;
				}
				continue;
			}
			if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
				$quote = $ch;
				continue;
			}
			if ( '-' === $ch && '-' === $next ) {
				$third = $i + 2 < $len ? $buffer[ $i + 2 ] : '';
				if ( '' === $third || ctype_space( $third ) ) {
					$line_comment = true;
					$i++;
					continue;
				}
			}
			if ( '#' === $ch ) {
				$line_comment = true;
				continue;
			}
			if ( '/' === $ch && '*' === $next ) {
				$block_comment = true;
				$i++;
				continue;
			}
			if ( ';' === $ch ) {
				$sql = substr( $buffer, $start, $i - $start + 1 );
				if ( $this->has_sql_content( $sql ) ) {
					$out[] = array( 'sql' => $sql, 'end' => $offset + $i + 1 );
				}
				$start = $i + 1;
			}
		}

		if ( $eof && $start < $len ) {
			$tail = substr( $buffer, $start );
			if ( $this->has_sql_content( $tail ) ) {
				$out[] = array( 'sql' => $tail, 'end' => $offset + $len );
			}
		}

		return $out;
	}

	/**
	 * Indica si una cadena contiene SQL real y no solo espacios/comentarios.
	 *
	 * @param string $sql
	 * @return bool
	 */
	private function has_sql_content( $sql ) {
		$clean = preg_replace( '/\/\*.*?\*\//s', '', (string) $sql );
		$clean = preg_replace( '/--[^\r\n]*/', '', (string) $clean );
		$clean = preg_replace( '/#[^\r\n]*/', '', (string) $clean );
		return '' !== trim( (string) $clean );
	}

	/**
	 * @param string $prefix
	 * @return int
	 */
	private function drop_tables_with_prefix( $prefix ) {
		global $wpdb;
		$tables = $this->tables_exactly_with_prefix( $prefix );
		foreach ( $tables as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $table . '`' );
		}
		return count( $tables );
	}

	/**
	 * Deja copias de las tablas imprescindibles para que WordPress siga
	 * cargando el plugin entre la fase preserve y la importación SQL.
	 *
	 * La importación las sustituye después por las del paquete.
	 *
	 * @param string $from
	 * @param string $to
	 * @return void
	 */
	private function restore_bootstrap_tables( $from, $to ) {
		global $wpdb;

		foreach ( array( 'options', 'users', 'usermeta' ) as $name ) {
			$source = $from . $name;
			$dest   = $to . $name;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $source ) ) );
			if ( null === $exists ) {
				continue;
			}
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $dest . '`' );
			$wpdb->query( 'CREATE TABLE `' . $dest . '` LIKE `' . $source . '`' );
			$wpdb->query( 'INSERT INTO `' . $dest . '` SELECT * FROM `' . $source . '`' );
		}
	}

	/**
	 * @param string $from
	 * @param string $to
	 * @return int
	 */
	private function rename_tables( $from, $to ) {
		global $wpdb;
		$renamed = 0;
		foreach ( $this->tables_exactly_with_prefix( $from ) as $table ) {
			$dest = $to . substr( $table, strlen( $from ) );
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $dest . '`' );
			if ( $wpdb->query( 'RENAME TABLE `' . $table . '` TO `' . $dest . '`' ) ) {
				$renamed++;
			}
		}
		return $renamed;
	}

	/**
	 * @param string $prefix
	 * @return array
	 */
	private function tables_exactly_with_prefix( $prefix ) {
		global $wpdb;
		$out = array();
		$all = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( $all as $table ) {
			if ( 0 !== strpos( $table, $prefix ) ) {
				continue;
			}
			if ( 0 === strpos( $table, $prefix . 'old_' ) ) {
				continue;
			}
			$out[] = $table;
		}
		return $out;
	}

	/**
	 * @param string $target
	 * @param string $old
	 * @param string $strategy
	 * @param int    $default_author
	 * @return array|\WP_Error
	 */
	private function apply_user_strategy( $target, $old, $strategy, $default_author ) {
		global $wpdb;

		if ( 'replace' === $strategy ) {
			return array( 'mensaje' => __( 'Usuarios del backup conservados.', 'ariadne-backup-restore' ) );
		}

		if ( 'keep' !== $strategy ) {
			return new \WP_Error( 'ariadne_bad_strategy', __( 'Estrategia de usuarios no soportada.', 'ariadne-backup-restore' ) );
		}

		$old_users = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old . 'users' ) ) );
		$old_meta  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old . 'usermeta' ) ) );
		if ( null === $old_users || null === $old_meta ) {
			return new \WP_Error( 'ariadne_no_old_users', __( 'No hay tablas *_old_users/*_old_usermeta para conservar usuarios.', 'ariadne-backup-restore' ) );
		}

		$backup_users = $wpdb->get_results( "SELECT ID, user_login FROM `{$target}users`", ARRAY_A );
		$map = array();
		foreach ( $backup_users as $user ) {
			$map[ (int) $user['ID'] ] = $user['user_login'];
		}

		$wpdb->query( "DELETE FROM `{$target}users`" );
		$wpdb->query( "DELETE FROM `{$target}usermeta`" );
		$wpdb->query( "INSERT INTO `{$target}users` SELECT * FROM `{$old}users`" );
		$wpdb->query( "INSERT INTO `{$target}usermeta` SELECT * FROM `{$old}usermeta`" );

		$role = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT option_value FROM `{$old}options` WHERE option_name = %s LIMIT 1",
				$old . 'user_roles'
			),
			ARRAY_A
		);
		if ( $role ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$target}options` SET option_value = %s WHERE option_name = %s",
					$role['option_value'],
					$target . 'user_roles'
				)
			);
		}

		$remapped = 0;
		$orphans  = 0;
		$posts    = (array) $wpdb->get_results( "SELECT ID, post_author FROM `{$target}posts`", ARRAY_A );
		$target_users = array();
		foreach ( (array) $wpdb->get_results( "SELECT ID, user_login FROM `{$target}users`", ARRAY_A ) as $user ) {
			$target_users[ (string) $user['user_login'] ] = (int) $user['ID'];
		}
		$updates = array();
		foreach ( $posts as $post ) {
			$backup_id = (int) $post['post_author'];
			$login     = $map[ $backup_id ] ?? null;
			$matched   = null !== $login && isset( $target_users[ $login ] );
			$new_id    = $matched ? $target_users[ $login ] : (int) $default_author;
			if ( ! $matched ) {
				$orphans++;
			}
			if ( $new_id > 0 ) {
				$updates[ $new_id ][] = (int) $post['ID'];
			}
		}
		foreach ( $updates as $new_id => $post_ids ) {
			foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$params       = array_merge( array( (int) $new_id ), $chunk );
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$target}posts` SET post_author = %d WHERE ID IN ({$placeholders})",
						$params
					)
				);
				$remapped += count( $chunk );
			}
		}

		return array(
			'mensaje'  => sprintf( __( 'Usuarios conservados; %d autores reasignados (%d sin coincidencia).', 'ariadne-backup-restore' ), $remapped, $orphans ),
			'remapped' => $remapped,
			'orphans'  => $orphans,
		);
	}

	/**
	 * @param string $files_dir
	 * @return array
	 */
	private function restore_files( $files_dir ) {
		if ( ! is_dir( $files_dir ) ) {
			return array( 'mensaje' => __( 'El paquete no trae archivos.', 'ariadne-backup-restore' ) );
		}

		$uploads = wp_upload_dir();
		$targets = array(
			'plugins'    => WP_PLUGIN_DIR,
			'themes'     => get_theme_root(),
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'uploads'    => empty( $uploads['error'] ) ? $uploads['basedir'] : '',
		);

		$count = 0;
		foreach ( $targets as $group => $destination ) {
			$source = $files_dir . '/' . $group;
			if ( '' === $destination || ! is_dir( $source ) ) {
				continue;
			}
			// Nunca se sustituye a sí mismo mientras la restauración sigue
			// ejecutándose: dejaría sin código al bucle de fases.
			$skip = 'plugins' === $group ? 'ariadne-backup-restore/' : '';
			$count += $this->copy_into( $source, $destination, $skip );
		}

		return array( 'mensaje' => sprintf( __( 'Copiados %d archivos.', 'ariadne-backup-restore' ), $count ) );
	}

	/**
	 * @param string $from
	 * @param string $to
	 * @param string $skip_prefix
	 * @return int
	 */
	private function copy_into( $from, $to, $skip_prefix = '' ) {
		$count = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() ) {
				continue;
			}
			$relative = ltrim( substr( $item->getPathname(), strlen( $from ) ), '/' );
			if ( '' !== $skip_prefix && 0 === strpos( $relative, $skip_prefix ) ) {
				continue;
			}
			$target = rtrim( $to, '/' ) . '/' . $relative;
			if ( ! is_dir( dirname( $target ) ) ) {
				wp_mkdir_p( dirname( $target ) );
			}
			if ( copy( $item->getPathname(), $target ) ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Reescribe URLs en las tablas ya restauradas, por bloques de 200 filas.
	 * Respeta datos serializados y no hidra objetos.
	 *
	 * @param string $target
	 * @param array  $pairs
	 * @param int    $table_index
	 * @param int    $offset
	 * @return array|\WP_Error
	 */
	private function rewrite_urls( $target, array $pairs, $table_index, $offset ) {
		global $wpdb;

		$tables = array();
		foreach ( $this->tables_with_raw_prefix( $target ) as $table ) {
			$table = (string) $table;
			if ( 0 !== strpos( $table, $target . 'old_' ) ) {
				$tables[] = $table;
			}
		}

		$table_count = count( $tables );
		if ( $table_index >= $table_count ) {
			return array(
				'mensaje'     => __( 'URLs reescritas.', 'ariadne-backup-restore' ),
				'table_index' => $table_index,
				'offset'      => 0,
				'changed'     => 0,
				'done'        => true,
			);
		}

		$table = $tables[ $table_index ];
		$columns = array_values(
			array_filter(
				(array) $wpdb->get_col(
					$wpdb->prepare(
						'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
						$table
					)
				),
				function ( $column ) {
					return preg_match( '/^[A-Za-z0-9_]+$/', (string) $column );
				}
			)
		);

		if ( empty( $columns ) ) {
			return array(
				'mensaje'     => sprintf( __( 'Omitida tabla sin columnas seguras: %s.', 'ariadne-backup-restore' ), $table ),
				'table_index' => $table_index + 1,
				'offset'      => 0,
				'changed'     => 0,
				'done'        => $table_index + 1 >= $table_count,
			);
		}

		$key = $this->row_key( $table, $columns );
		if ( '' === $key ) {
			return array(
				'mensaje'     => sprintf( __( 'Omitida tabla sin clave única: %s.', 'ariadne-backup-restore' ), $table ),
				'table_index' => $table_index + 1,
				'offset'      => 0,
				'changed'     => 0,
				'done'        => $table_index + 1 >= $table_count,
			);
		}

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		$limit = 200;
		$rows  = (array) $wpdb->get_results( "SELECT * FROM `{$table}` LIMIT {$offset}, {$limit}", ARRAY_A );
		$changed = 0;

		foreach ( $rows as $row ) {
			if ( ! isset( $row[ $key ] ) ) {
				continue;
			}
			foreach ( $columns as $column ) {
				$value = $row[ $column ] ?? null;
				$new   = UrlRewriter::instance()->replace( $value, $pairs );
				if ( $new === $value ) {
					continue;
				}
				$ok = $wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$table}` SET `{$column}` = %s WHERE `{$key}` = %s",
						$new,
						$row[ $key ]
					)
				);
				if ( false === $ok ) {
					return new \WP_Error( 'ariadne_url_error', $wpdb->last_error ?: __( 'No se pudieron reescribir las URLs.', 'ariadne-backup-restore' ) );
				}
				$changed++;
			}
		}

		$offset += count( $rows );
		if ( $offset >= $total || empty( $rows ) ) {
			$table_index++;
			$offset = 0;
		}

		return array(
			'mensaje'     => sprintf( __( 'URLs reescritas en %s: %d valores.', 'ariadne-backup-restore' ), $table, $changed ),
			'table_index' => $table_index,
			'offset'      => $offset,
			'changed'     => $changed,
			'done'        => $table_index >= $table_count,
		);
	}

	/**
	 * @param string $table
	 * @param array  $columns
	 * @return string
	 */
	private function row_key( $table, array $columns ) {
		global $wpdb;

		$indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		foreach ( $indexes as $index ) {
			if ( 'PRIMARY' === (string) ( $index['Key_name'] ?? '' ) && in_array( $index['Column_name'] ?? '', $columns, true ) ) {
				return (string) $index['Column_name'];
			}
		}
		foreach ( $indexes as $index ) {
			if ( '0' === (string) ( $index['Non_unique'] ?? '' ) && in_array( $index['Column_name'] ?? '', $columns, true ) ) {
				return (string) $index['Column_name'];
			}
		}
		return '';
	}

	/**
	 * Activa o retira .maintenance solo cuando lo creó esta operación.
	 *
	 * @param string $operation_id
	 * @param bool   $on
	 * @return bool
	 */
	private function set_maintenance( $operation_id, $on ) {
		$file   = ABSPATH . '.maintenance';
		$marker = ariadne_plugin()->private_dir() . '/state/' . sanitize_key( $operation_id ) . '.maintenance';

		if ( $on ) {
			if ( is_file( $file ) && ! is_file( $marker ) ) {
				return false;
			}
			file_put_contents( $file, "<?php\n\$upgrading = time();\n", LOCK_EX );
			file_put_contents( $marker, current_time( 'c' ), LOCK_EX );
			return true;
		}

		if ( is_file( $marker ) ) {
			@unlink( $file );
			@unlink( $marker );
		}
		return true;
	}

	/**
	 * @param string $target
	 * @return array
	 */
	private function verify( $target ) {
		global $wpdb;

		wp_cache_flush();

		$siteurl = $wpdb->get_var( "SELECT option_value FROM `{$target}options` WHERE option_name = 'siteurl' LIMIT 1" );
		$home    = $wpdb->get_var( "SELECT option_value FROM `{$target}options` WHERE option_name = 'home' LIMIT 1" );
		$posts   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$target}posts`" );
		$users   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$target}users`" );
		$roles   = $wpdb->get_var( "SELECT option_value FROM `{$target}options` WHERE option_name = '{$target}user_roles' LIMIT 1" );

		$expected_home = home_url();
		$expected_site = site_url();
		$urls_ok = untrailingslashit( (string) $home ) === untrailingslashit( $expected_home )
			&& untrailingslashit( (string) $siteurl ) === untrailingslashit( $expected_site );

		// Loopback con burst de caché y cabeceras de backend. Se prueba el
		// sitio desde el que se está administrando (site_url), no home_url:
		// si home apunta a producción, el test anterior validaba el sitio
		// equivocado. No enviamos cookies de administrador por HTTP.
		$probe = site_url( '/?ariadne_check=' . wp_generate_password( 12, false ) );
		$response = wp_remote_get(
			$probe,
			array(
				'timeout'     => 10,
				'redirection' => 2,
				'headers'     => array(
					'Referer'      => admin_url(),
					'Cache-Control' => 'no-cache, no-store, must-revalidate',
					'Pragma'       => 'no-cache',
				),
			)
		);
		$http_ok = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) && '' !== trim( (string) wp_remote_retrieve_body( $response ) );

		$mensaje = __( 'Verificación completada.', 'ariadne-backup-restore' );
		if ( ! $urls_ok ) {
			$mensaje .= ' ' . sprintf(
				/* translators: 1: home en BD, 2: home esperado, 3: siteurl en BD, 4: siteurl esperado */
				__( 'AVISO: las URLs guardadas no coinciden con este sitio (home: %1$s / esperado %2$s; siteurl: %3$s / esperado %4$s). Revisa los pares de reescritura.', 'ariadne-backup-restore' ),
				(string) $home,
				$expected_home,
				(string) $siteurl,
				$expected_site
			);
		}

		return array(
			'mensaje' => $mensaje,
			'report'  => array(
				'siteurl'          => $siteurl,
				'home'             => $home,
				'home_expected'    => $expected_home,
				'siteurl_expected' => $expected_site,
				'urls_ok'          => $urls_ok ? 'ok' : 'fail',
				'posts'            => $posts,
				'users'            => $users,
				'user_roles'       => '' !== $roles ? 'ok' : 'missing',
				'http_200'         => $http_ok ? 'ok' : 'fail',
				'probe'            => $probe,
				'old_tables'       => count( $this->tables_with_raw_prefix( $target . 'old_' ) ),
			),
		);
	}

	/**
	 * @param string $prefix
	 * @return array
	 */
	private function tables_with_raw_prefix( $prefix ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * @param string $operation_id
	 * @return array
	 */
	public function rollback( $operation_id ) {
		global $wpdb;

		$this->set_maintenance( $operation_id, false );
		$state = StateStore::instance()->get( $operation_id );
		if ( null === $state || empty( $state['options']['prefix_target'] ) ) {
			return array( 'error' => __( 'No hay datos de rollback.', 'ariadne-backup-restore' ) );
		}

		$target  = (string) $state['options']['prefix_target'];
		$current = (string) ( $state['prefix_current'] ?? $target );
		$old     = $target . 'old_';

		// Antes de borrar nada hay que confirmar que existe la copia. Si se
		// saltó «preserve», borrar las tablas target destruiría la restauración
		// sin poder devolver nada.
		if ( empty( $this->tables_with_raw_prefix( $old ) ) ) {
			return array( 'error' => __( 'No hay tablas *_old_* para revertir; no se ha borrado ninguna tabla.', 'ariadne-backup-restore' ) );
		}

		// Si hubo cambio de prefijo, devolver primero wp-config.php al prefijo
		// original. Si esa escritura falla, no se toca ninguna tabla: el sitio
		// sigue coherente con las tablas restauradas y se puede reintentar.
		$config_note = '';
		if ( ! empty( $state['config_changed'] ) ) {
			$config = WpConfig::instance()->restore_backup( (string) ( $state['config_backup'] ?? '' ) );
			if ( is_wp_error( $config ) ) {
				return array( 'error' => $config->get_error_message() );
			}
			$config_note = ' ' . sprintf(
				/* translators: 1: prefix restored */
				__( 'wp-config.php vuelto al prefijo %1$s.', 'ariadne-backup-restore' ),
				$current
			);
		}

		$old_count = count( $this->tables_with_raw_prefix( $old ) );
		$this->drop_tables_with_prefix( $target );
		$restored = $this->rename_tables( $old, $current );
		if ( $restored !== $old_count ) {
			$message = sprintf(
				/* translators: 1: restored tables, 2: expected tables */
				__( 'Rollback incompleto: se renombraron %1$d de %2$d tablas. Revisa las tablas con prefijo %3$s.', 'ariadne-backup-restore' ),
				$restored,
				$old_count,
				$old
			);
			StateStore::instance()->update( $operation_id, array( 'error' => $message ) );
			return array( 'error' => $message );
		}

		StateStore::instance()->update(
			$operation_id,
			array(
				'phase'          => 'done',
				'error'          => null,
				'config_synced'  => 0,
				'config_changed' => 0,
				'rolled_back'    => 1,
			)
		);

		return array( 'mensaje' => sprintf( __( 'Revertidas %d tablas.', 'ariadne-backup-restore' ), $restored ) . $config_note );
	}

	/**
	 * @param string $operation_id
	 * @return array
	 */
	public function cleanup( $operation_id ) {
		global $wpdb;

		$this->set_maintenance( $operation_id, false );
		$state = StateStore::instance()->get( $operation_id );
		if ( null === $state ) {
			return array( 'error' => __( 'Operación no encontrada.', 'ariadne-backup-restore' ) );
		}

		if ( ! empty( $state['rolled_back'] ) ) {
			return array( 'error' => __( 'Tras revertir, las tablas *_old_* son la única copia. No se pueden borrar desde aquí.', 'ariadne-backup-restore' ) );
		}

		$target = (string) ( $state['options']['prefix_target'] ?? $wpdb->prefix );
		$this->drop_tables_with_prefix( $target . 'old_' );

		// Un paquete detectado en el servidor puede ser el backup diario o un
		// archivo compartido. Solo se borra el .wpbk cuando la subida lo creó
		// para esta operación (package_owned = 1).
		$keys = empty( $state['package_owned'] ) ? array( 'extract_dir' ) : array( 'package', 'extract_dir' );
		foreach ( $keys as $key ) {
			if ( empty( $state[ $key ] ) ) {
				continue;
			}
			if ( is_dir( $state[ $key ] ) ) {
				Tools::remove_tree( $state[ $key ] );
			} elseif ( is_file( $state[ $key ] ) ) {
				unlink( $state[ $key ] );
			}
		}

		StateStore::instance()->delete( $operation_id );

		return array( 'mensaje' => __( 'Limpieza completada.', 'ariadne-backup-restore' ) );
	}

	/**
	 * Garantiza que el directorio de trabajo del paquete exista y esté extraído.
	 * El análisis de «Analizar archivo» lo guarda en el estado; si el usuario
	 * inicia la restauración directamente, se extrae aquí desde el archivo subido.
	 *
	 * @param string $operation_id
	 * @param array  $state
	 * @param string $extract_dir
	 * @return string|\WP_Error Ruta al directorio extraído.
	 */
	private function ensure_package_dir( $operation_id, $state, $extract_dir ) {
		if ( '' !== $extract_dir && is_dir( $extract_dir ) && is_file( $extract_dir . '/database.sql.gz' ) ) {
			return $extract_dir;
		}

		$package = (string) ( $state['package'] ?? '' );
		if ( '' === $package || ! is_readable( $package ) ) {
			return new \WP_Error(
				'ariadne_no_package',
				__( 'Primero sube el archivo .wpbk y espera a que termine la subida.', 'ariadne-backup-restore' )
			);
		}
		if ( ! class_exists( '\\ZipArchive' ) ) {
			return new \WP_Error( 'ariadne_no_zip', __( 'Falta la extensión ZIP de PHP en este servidor.', 'ariadne-backup-restore' ) );
		}

		$dir = '' !== $extract_dir
			? $extract_dir
			: trailingslashit( ariadne_plugin()->private_dir() ) . 'packages/' . $operation_id;
		if ( is_dir( $dir ) ) {
			Tools::remove_tree( $dir );
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'ariadne_no_dir', __( 'No se pudo crear el directorio de trabajo del paquete.', 'ariadne-backup-restore' ) );
		}

		try {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $package ) ) {
				return new \WP_Error( 'ariadne_bad_package', __( 'No se pudo abrir el .wpbk subido.', 'ariadne-backup-restore' ) );
			}
			$extract = SafeZip::extract( $zip, $dir );
			$zip->close();
			if ( is_wp_error( $extract ) ) {
				return $extract;
			}
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'ariadne_bad_extract', $e->getMessage() );
		}

		StateStore::instance()->update( $operation_id, array( 'extract_dir' => $dir ) );
		return $dir;
	}

}
