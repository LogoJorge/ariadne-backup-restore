<?php

namespace Ariadne\BackupRestore;

/**
 * Construye el archivo .wpbk por fases, para poder mostrar progreso real.
 */
final class PackageBuilder {

	use Singleton;

	const PHASES = array( 'init', 'manifest', 'sql', 'files', 'checksums', 'zip', 'done' );

	/**
	 * @param array $options
	 * @return string operation_id
	 */
	public function start( array $options ) {
		// Antes de empezar se podan restos de exportaciones anteriores. La
		// retención (.bak) no se toca: es la única copia del paquete anterior.
		$this->cleanup( false );

		$operation_id = StateStore::instance()->new_operation_id();
		$base = ariadne_plugin()->private_dir() . '/packages';
		wp_mkdir_p( $base );

		$stage = $base . '/' . $operation_id . '-stage';
		wp_mkdir_p( $stage );
		$created_at = current_time( 'c' );

		StateStore::instance()->create(
			$operation_id,
			array(
				'kind'               => 'export',
				'phase'              => 'init',
				'options'            => $options,
				'stage'              => $stage,
				'created_at'         => $created_at,
				'created_at_display' => Tools::instance()->format_datetime( $created_at ),
				'progress'           => array( 'percent' => 0, 'message' => __( 'Preparando…', 'ariadne-backup-restore' ) ),
			)
		);

		return $operation_id;
	}

	/**
	 * @param string $operation_id
	 * @return array
	 */
	public function step( $operation_id ) {
		ignore_user_abort( true );
		@set_time_limit( 0 );

		$state = StateStore::instance()->get( $operation_id );
		if ( null === $state ) {
			return array( 'error' => __( 'Operación no encontrada.', 'ariadne-backup-restore' ) );
		}

		$phase = (string) $state['phase'];
		$stage = (string) $state['stage'];
		$options = (array) $state['options'];
		$manifest = (array) ( $state['manifest'] ?? array() );

		try {
			switch ( $phase ) {
				case 'init':
					$manifest = Manifest::instance()->build( $options );
					file_put_contents( $stage . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'    => 'manifest',
							'manifest' => $manifest,
							'progress' => array( 'percent' => 12, 'message' => __( 'Manifiesto creado.', 'ariadne-backup-restore' ) ),
						)
					);
					break;

				case 'manifest':
					$plan = array(
						'format_version' => ARIADNE_FORMAT_VERSION,
						'engine_version' => ARIADNE_VERSION,
						'phase_order'    => StateStore::PHASES,
						'prefix_mode'    => $options['prefix_mode'] ?? 'auto',
						'user_strategy'  => 'replace',
						'url_pairs'      => $manifest['url_pairs'] ?? array(),
						'preserve_old'   => true,
						'cleanup_mode'   => 'manual',
						'generated_at'   => current_time( 'c' ),
					);
					file_put_contents( $stage . '/restore-plan.json', wp_json_encode( $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'    => 'sql',
							'progress' => array( 'percent' => 22, 'message' => __( 'Plan de restauración creado.', 'ariadne-backup-restore' ) ),
						)
					);
					break;

				case 'sql':
					$manifest = (array) $state['manifest'];
					if ( empty( $options['include_db'] ) ) {
						$gz = gzopen( $stage . '/database.sql.gz', 'wb' );
						if ( false !== $gz ) {
							gzwrite( $gz, "-- Base de datos no incluida en este paquete.\n" );
							gzclose( $gz );
						}
						$stats = array( 'tables' => 0, 'rows' => 0, 'bytes' => is_file( $stage . '/database.sql.gz' ) ? filesize( $stage . '/database.sql.gz' ) : 0 );
					} else {
						$stats = DatabaseExporter::instance()->export( $options, $stage . '/database.sql.gz', (array) $manifest['url_pairs'] );
					}
					$manifest['stats'] = $stats;
					file_put_contents( $stage . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'    => 'files',
							'manifest' => $manifest,
							'stats'    => $stats,
							'progress' => array( 'percent' => 58, 'message' => sprintf( __( 'SQL exportado: %d tablas, %d filas.', 'ariadne-backup-restore' ), $stats['tables'], $stats['rows'] ) ),
						)
					);
					break;

				case 'files':
					$collector = FileCollector::instance();
					$files     = $collector->collect( $options, $stage );
					$excluded  = $collector->excluded();
					$excluded_bytes = 0;
					foreach ( $excluded as $item ) {
						$excluded_bytes += (int) $item['size'];
					}
					$excluded_summary = array(
						'count'     => count( $excluded ),
						'bytes'     => $excluded_bytes,
						'threshold' => FileCollector::LARGE_ARCHIVE_BYTES,
						'files'     => array_slice( $excluded, 0, 100 ),
					);

					$index = array();
					foreach ( $files as $relative ) {
						$full = $stage . '/' . $relative;
						if ( is_file( $full ) ) {
							$index[] = array(
								'path'   => $relative,
								'size'   => filesize( $full ),
								'sha256' => hash_file( 'sha256', $full ),
							);
						}
					}
					file_put_contents( $stage . '/files-index.json', wp_json_encode( $index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

					// El manifiesto viaja dentro del paquete: deja constancia
					// de qué paquetes comprimidos grandes se omitieron y por qué.
					$manifest['excluded_large_archives'] = $excluded_summary;
					file_put_contents( $stage . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

					$message = sprintf( __( 'Archivos copiados: %d.', 'ariadne-backup-restore' ), count( $files ) );
					if ( $excluded_summary['count'] > 0 ) {
						$message .= ' ' . sprintf( __( 'Se omitieron %d archivos comprimidos de 100 MB o más.', 'ariadne-backup-restore' ), $excluded_summary['count'] );
					}
					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'             => 'checksums',
							'files_count'       => count( $files ),
							'manifest'          => $manifest,
							'excluded_archives' => $excluded_summary,
							'progress'          => array( 'percent' => 76, 'message' => $message ),
						)
					);
					break;

				case 'checksums':
					$checksummer = Checksums::instance();
					$lines = array();
					foreach ( array( 'manifest.json', 'restore-plan.json', 'database.sql.gz', 'files-index.json' ) as $name ) {
						$lines[] = $checksummer->hash_file( $stage . '/' . $name ) . '  ' . $name;
					}
					file_put_contents( $stage . '/checksums.sha256', implode( "\n", $lines ) . "\n" );
					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'    => 'zip',
							'progress' => array( 'percent' => 86, 'message' => __( 'Checksums calculados.', 'ariadne-backup-restore' ) ),
						)
					);
					break;

				case 'zip':
					if ( ! class_exists( '\\ZipArchive' ) ) {
						throw new \RuntimeException( __( 'Falta la extensión ZIP de PHP.', 'ariadne-backup-restore' ) );
					}
					$zip_path = ariadne_plugin()->private_dir() . '/packages/' . $operation_id . '.wpbk';
					$zip = new \ZipArchive();
					if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
						throw new \RuntimeException( __( 'No se pudo crear el .wpbk.', 'ariadne-backup-restore' ) );
					}
					$this->add_tree_to_zip( $zip, $stage, '' );
					$zip->close();
					$this->remove_tree( $stage );

					// El ZIP temporal se promueve a la ranura diaria. El
					// paquete anterior pasa a .bak (una sola retención).
					$backup    = $this->finalize_package( $operation_id, $zip_path );
					$created_at = (string) ( $backup['created_at'] ?? current_time( 'c' ) );

					StateStore::instance()->update(
						$operation_id,
						array(
							'phase'              => 'done',
							'package'            => $backup['path'],
							'filename'           => $backup['filename'],
							'backup_slot'        => $backup['slot'],
							'created_at'         => $created_at,
							'created_at_display' => Tools::instance()->format_datetime( $created_at ),
							'sha256'             => hash_file( 'sha256', $backup['path'] ),
							'progress'           => array( 'percent' => 100, 'message' => __( 'Paquete listo.', 'ariadne-backup-restore' ) ),
						)
					);
					break;

				case 'done':
					break;
			}
		} catch ( \Throwable $e ) {
			// No dejamos restos a medias que luego se confundan con paquetes
			// válidos. El estado se conserva para el log y el diagnóstico.
			$this->remove_tree( $stage );
			$partial_zip = ariadne_plugin()->private_dir() . '/packages/' . $operation_id . '.wpbk';
			if ( is_file( $partial_zip ) ) {
				@unlink( $partial_zip );
			}
			StateStore::instance()->log( $operation_id, 'ERROR en ' . $phase . ': ' . $e->getMessage() );
			StateStore::instance()->update(
				$operation_id,
				array(
					'error'    => $e->getMessage(),
					'progress' => array( 'percent' => 0, 'message' => $e->getMessage() ),
				)
			);
			return array( 'error' => $e->getMessage() );
		}

		$state = StateStore::instance()->get( $operation_id );
		$index = array_search( $phase, self::PHASES, true );
		$next = ( false !== $index && isset( self::PHASES[ $index + 1 ] ) ) ? self::PHASES[ $index + 1 ] : null;

		return array(
			'operation_id' => $operation_id,
			'phase'        => $phase,
			'next'         => $next,
			'done'         => 'done' === $state['phase'],
			'progress'     => $state['progress'],
			'error'        => $state['error'] ?? null,
			'package'            => $state['package'] ?? null,
			'filename'           => $state['filename'] ?? null,
			'backup_slot'        => $state['backup_slot'] ?? null,
			'created_at'         => $state['created_at'] ?? null,
			'created_at_display' => $state['created_at_display'] ?? null,
			'sha256'             => $state['sha256'] ?? null,
			'stats'              => $state['stats'] ?? array(),
			'manifest'           => $state['manifest'] ?? array(),
			'excluded_archives'  => $state['excluded_archives'] ?? array(),
		);
	}

	/**
	 * @param array $options
	 * @return array
	 */
	public function build( array $options ) {
		$operation_id = $this->start( $options );
		do {
			$result = $this->step( $operation_id );
		} while ( empty( $result['error'] ) && ! $result['done'] );

		$state = StateStore::instance()->get( $operation_id );
		return array(
			'operation_id'       => $operation_id,
			'package'            => $state['package'] ?? null,
			'filename'           => $state['filename'] ?? null,
			'backup_slot'        => $state['backup_slot'] ?? null,
			'created_at'         => $state['created_at'] ?? null,
			'created_at_display' => $state['created_at_display'] ?? null,
			'sha256'             => $state['sha256'] ?? null,
			'manifest'           => $state['manifest'] ?? array(),
			'stats'              => $state['stats'] ?? array(),
			'excluded_archives'  => $state['excluded_archives'] ?? array(),
		);
	}

	/**
	 * @return string
	 */
	private function backup_dir() {
		return ariadne_plugin()->private_dir() . '/backups';
	}

	/**
	 * @return array
	 */
	private function pointer_info() {
		$file = $this->backup_dir() . '/current.json';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Promueve el ZIP temporal a la ranura de hoy. Si ya existía un paquete,
	 * pasa a .bak y su estado apunta ahora a esa retención. Así solo hay un
	 * .wpbk vigente y una copia anterior, sin acumular paquetes por día.
	 *
	 * @param string $operation_id
	 * @param string $temp
	 * @return array
	 */
	private function finalize_package( $operation_id, $temp ) {
		$base = $this->backup_dir();
		wp_mkdir_p( $base );

		$slug = sanitize_title( get_bloginfo( 'name' ) );
		if ( '' === $slug ) {
			$slug = 'sitio';
		}
		$canonical = $base . '/' . $slug . '-' . current_time( 'Y-m-d' ) . '.wpbk';
		$pointer   = $base . '/current.json';
		$previous  = $this->pointer_info();

		if ( is_file( $canonical ) ) {
			$bak = $base . '/' . basename( $canonical ) . '.bak';
			if ( is_file( $bak ) && ! @unlink( $bak ) ) {
				throw new \RuntimeException( __( 'No se pudo reemplazar la retención .bak anterior.', 'ariadne-backup-restore' ) );
			}
			if ( ! @rename( $canonical, $bak ) ) {
				throw new \RuntimeException( __( 'No se pudo mover el paquete anterior a .bak.', 'ariadne-backup-restore' ) );
			}

			$old_operation = (string) ( $previous['operation_id'] ?? '' );
			if ( '' === $old_operation ) {
				foreach ( StateStore::instance()->all() as $id => $state ) {
					if ( (string) ( $state['package'] ?? '' ) === $canonical ) {
						$old_operation = (string) $id;
						break;
					}
				}
			}
			if ( '' !== $old_operation ) {
				$old_state = StateStore::instance()->get( $old_operation );
				if ( null !== $old_state ) {
					$old_created = (string) ( $old_state['created_at'] ?? (string) ( $previous['created_at'] ?? '' ) );
					StateStore::instance()->update(
						$old_operation,
						array(
							'package'            => $bak,
							'filename'           => basename( $bak ),
							'backup_slot'        => 'bak',
							'created_at_display' => Tools::instance()->format_datetime( $old_created ),
						)
					);
				}
			}
		}

		if ( ! @rename( $temp, $canonical ) ) {
			throw new \RuntimeException( __( 'No se pudo guardar el paquete en la ranura diaria.', 'ariadne-backup-restore' ) );
		}

		$created_at = current_time( 'c' );
		$info = array(
			'operation_id' => $operation_id,
			'path'         => $canonical,
			'filename'     => basename( $canonical ),
			'created_at'   => $created_at,
			'slot'         => 'current',
		);
		file_put_contents( $pointer, wp_json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX );

		return $info;
	}

	/**
	 * Paquetes vigente y retenido, con fecha y hora legibles.
	 *
	 * @return array
	 */
	public function packages() {
		$base   = $this->backup_dir();
		$states = StateStore::instance()->all();
		$pointer = $this->pointer_info();
		$out    = array();

		foreach ( array( 'current', 'bak' ) as $slot ) {
			$pattern = 'current' === $slot ? $base . '/*.wpbk' : $base . '/*.wpbk.bak';
			foreach ( (array) glob( $pattern ) as $file ) {
				$operation = '';
				$state     = null;
				if ( 'current' === $slot && (string) ( $pointer['path'] ?? '' ) === $file ) {
					$operation = (string) ( $pointer['operation_id'] ?? '' );
				}
				if ( '' === $operation ) {
					foreach ( $states as $id => $candidate ) {
						if ( (string) ( $candidate['package'] ?? '' ) === $file ) {
							$operation = (string) $id;
							$state     = (array) $candidate;
							break;
						}
					}
				}
				if ( null === $state && '' !== $operation && isset( $states[ $operation ] ) ) {
					$state = (array) $states[ $operation ];
				}

				$created_at = (string) ( $state['created_at'] ?? (string) ( $pointer['created_at'] ?? gmdate( 'c', (int) filemtime( $file ) ) ) );
				$out[] = array(
					'filename'           => basename( $file ),
					'path'               => $file,
					'size'               => is_file( $file ) ? (int) filesize( $file ) : 0,
					'sha256'             => (string) ( $state['sha256'] ?? '' ),
					'operation_id'       => $operation,
					'slot'               => $slot,
					'created_at'         => $created_at,
					'created_at_display' => Tools::instance()->format_datetime( $created_at ),
				);
			}
		}

		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( (string) $b['created_at'], (string) $a['created_at'] );
			}
		);

		return $out;
	}

	/**
	 * Poda de restos de exportación. Con $include_backups=true también deja
	 * una sola retención .bak; sin él se usa antes de cada exportación.
	 *
	 * @param bool $include_backups
	 * @return array
	 */
	public function cleanup( $include_backups = true ) {
		$private = ariadne_plugin()->private_dir();
		$states  = StateStore::instance()->all();
		$active  = array();
		$counts  = array(
			'stages'        => 0,
			'temp_packages' => 0,
			'orphan_states' => 0,
			'old_bak'       => 0,
			'freed_bytes'   => 0,
		);

		foreach ( $states as $id => $state ) {
			$is_export = 'export' === (string) ( $state['kind'] ?? '' );
			$pending   = ! in_array( (string) ( $state['phase'] ?? '' ), array( 'done', 'cleanup' ), true ) && empty( $state['error'] );
			if ( $is_export && $pending ) {
				$active[ (string) $id ] = true;
			}
		}

		foreach ( (array) glob( $private . '/packages/*-stage' ) as $dir ) {
			$id = (string) basename( $dir, '-stage' );
			if ( isset( $active[ $id ] ) || ! is_dir( $dir ) ) {
				continue;
			}
			$counts['freed_bytes'] += $this->dir_size( $dir );
			$this->remove_tree( $dir );
			++$counts['stages'];
		}

		foreach ( (array) glob( $private . '/packages/*.wpbk' ) as $file ) {
			$id = (string) basename( $file, '.wpbk' );
			if ( isset( $active[ $id ] ) || ! is_file( $file ) ) {
				continue;
			}
			$counts['freed_bytes'] += (int) filesize( $file );
			@unlink( $file );
			++$counts['temp_packages'];
		}

		foreach ( $states as $id => $state ) {
			if ( 'export' !== (string) ( $state['kind'] ?? '' ) || isset( $active[ (string) $id ] ) ) {
				continue;
			}
			$package = (string) ( $state['package'] ?? '' );
			if ( '' === $package || ! is_readable( $package ) ) {
				StateStore::instance()->delete( (string) $id );
				++$counts['orphan_states'];
			}
		}

		if ( $include_backups ) {
			$baks = (array) glob( $this->backup_dir() . '/*.wpbk.bak' );
			usort(
				$baks,
				function ( $a, $b ) {
					return (int) filemtime( $a ) - (int) filemtime( $b );
				}
			);
			array_pop( $baks ); // La retención más reciente se conserva.
			foreach ( $baks as $file ) {
				$counts['freed_bytes'] += (int) filesize( $file );
				if ( @unlink( $file ) ) {
					++$counts['old_bak'];
				}
			}
		}

		return $counts;
	}

	/**
	 * @param string $dir
	 * @return int
	 */
	private function dir_size( $dir ) {
		$size = 0;
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isFile() ) {
				$size += (int) $item->getSize();
			}
		}
		return $size;
	}

	/**
	 * @param \ZipArchive $zip
	 * @param string      $dir
	 * @param string      $prefix
	 * @return void
	 */
	private function add_tree_to_zip( \ZipArchive $zip, $dir, $prefix ) {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $item ) {
			$relative = ltrim( substr( $item->getPathname(), strlen( $dir ) ), '/' );
			$name = '' === $prefix ? $relative : $prefix . '/' . $relative;
			$item->isDir() ? $zip->addEmptyDir( $name ) : $zip->addFile( $item->getPathname(), $name );
		}
	}

	/**
	 * @param string $dir
	 * @return void
	 */
	private function remove_tree( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}
}
