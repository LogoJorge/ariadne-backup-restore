<?php

namespace Ariadne\BackupRestore;

/**
 * Copia los archivos seleccionados al directorio de empaquetado.
 */
final class FileCollector {

	use Singleton;

	/**
	 * Umbral de exclusión automática: 100 MB (100 × 1024 × 1024 bytes).
	 * Se excluye solo si se cumplen las DOS condiciones: tamaño >= umbral
	 * Y extensión de archivo comprimido. Un vídeo de 500 MB viaja; un ZIP
	 * pequeño también. Así se evitan backups dentro del backup sin perder
	 * archivos del sitio por el simple hecho de ser grandes.
	 */
	const LARGE_ARCHIVE_BYTES = 104857600;

	/**
	 * Patrones excluidos por defecto (por categoría, no por tamaño).
	 *
	 * @var array
	 */
	private $default_excludes = array(
		'cache',
		'logs',
		'upgrade',
		'backups',
		'node_modules',
	);

	/**
	 * Extensiones de paquetes comprimidos, incluida la de este plugin.
	 * Se comparan por sufijo para cubrir .tar.gz, .tar.bz2, etc.
	 *
	 * @var array
	 */
	private $archive_suffixes = array(
		'.wpress',
		'.wpbk',
		'.zip',
		'.rar',
		'.7z',
		'.tar.gz',
		'.tar.bz2',
		'.tar.xz',
		'.tgz',
		'.tbz2',
		'.txz',
		'.gz',
		'.bz2',
		'.xz',
	);

	/**
	 * Archivos comprimidos grandes omitidos en la última recopilación.
	 *
	 * @var array
	 */
	private $excluded = array();

	/**
	 * @param array  $options
	 * @param string $staging_dir
	 * @return array Lista de rutas relativas copiadas.
	 */
	public function collect( array $options, $staging_dir ) {
		$copied = array();
		$this->excluded = array();

		$sources = array();

		if ( ! empty( $options['include_themes'] ) ) {
			$sources['themes'] = get_theme_root();
		}

		if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$sources['plugins'] = WP_PLUGIN_DIR;
		}

		if ( ! empty( $options['include_mu_plugins'] ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$sources['mu-plugins'] = WPMU_PLUGIN_DIR;
		}

		if ( ! empty( $options['include_uploads'] ) ) {
			$uploads = wp_upload_dir();
			if ( empty( $uploads['error'] ) ) {
				$sources['uploads'] = $uploads['basedir'];
			}
		}

		foreach ( $sources as $group => $source ) {
			$dest_base = rtrim( $staging_dir, '/' ) . '/files/' . $group;
			wp_mkdir_p( $dest_base );

			if ( 'plugins' === $group ) {
				foreach ( (array) $options['plugins'] as $slug ) {
					$slug = sanitize_key( $slug );
					$from = rtrim( $source, '/' ) . '/' . $slug;
					if ( is_dir( $from ) ) {
						$this->copy_tree( $from, $dest_base . '/' . $slug, $copied, 'files/' . $group . '/' . $slug );
					}
				}
				continue;
			}

			$this->copy_tree( $source, $dest_base, $copied, 'files/' . $group );
		}

		return $copied;
	}

	/**
	 * @param string $from
	 * @param string $to
	 * @param array  $copied
	 * @param string $relative_base
	 * @return void
	 */
	private function copy_tree( $from, $to, array &$copied, $relative_base ) {
		if ( ! is_dir( $from ) ) {
			return;
		}

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
		} catch ( \Exception $e ) {
			return;
		}

		foreach ( $iterator as $item ) {
			$relative = ltrim( substr( $item->getPathname(), strlen( $from ) ), '/' );
			if ( '' === $relative ) {
				continue;
			}
			if ( $this->is_excluded( $relative ) ) {
				continue;
			}

			$target = rtrim( $to, '/' ) . '/' . $relative;

			if ( $item->isDir() ) {
				if ( ! is_dir( $target ) ) {
					wp_mkdir_p( $target );
				}
				continue;
			}

			if ( ! $item->isFile() ) {
				continue;
			}

			// Regla 0.1.7: hace falta una extensión comprimida Y 100 MB o más.
			if ( $this->is_large_archive( $item->getPathname() ) ) {
				$this->excluded[] = array(
					'path' => rtrim( $relative_base, '/' ) . '/' . $relative,
					'size' => (int) @filesize( $item->getPathname() ),
				);
				continue;
			}

			if ( ! is_dir( dirname( $target ) ) ) {
				wp_mkdir_p( dirname( $target ) );
			}

			if ( copy( $item->getPathname(), $target ) ) {
				$copied[] = rtrim( $relative_base, '/' ) . '/' . $relative;
			}
		}
	}

	/**
	 * Exclusiones por categoría: directorios de caché/backups y volcados
	 * SQL o logs sueltos. Los paquetes comprimidos ya NO se excluyen aquí:
	 * desde 0.1.7 solo se omiten si además superan los 100 MB.
	 *
	 * @param string $relative
	 * @return bool
	 */
	private function is_excluded( $relative ) {
		$parts = explode( '/', str_replace( '\\', '/', $relative ) );

		foreach ( $parts as $part ) {
			foreach ( $this->default_excludes as $pattern ) {
				if ( 0 === strcasecmp( $part, $pattern ) ) {
					return true;
				}
			}
		}

		return (bool) preg_match( '/\.(sql|log)$/i', $relative );
	}

	/**
	 * @return array Archivos comprimidos grandes omitidos en collect().
	 */
	public function excluded() {
		return $this->excluded;
	}

	/**
	 * Condición 1 + condición 2. Se usa filesize() sobre el archivo real,
	 * nunca sobre el nombre, para no excluir un ZIP pequeño ni incluir un
	 * archivo grande que no sea un paquete comprimido.
	 *
	 * @param string $path
	 * @return bool
	 */
	private function is_large_archive( $path ) {
		$name = strtolower( basename( (string) $path ) );
		$is_archive = false;
		foreach ( $this->archive_suffixes as $suffix ) {
			if ( substr( $name, -strlen( $suffix ) ) === $suffix ) {
				$is_archive = true;
				break;
			}
		}
		if ( ! $is_archive ) {
			return false;
		}

		clearstatcache( true, $path );
		$size = @filesize( $path );

		return false !== $size && (float) $size >= (float) self::LARGE_ARCHIVE_BYTES;
	}
}
