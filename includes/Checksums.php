<?php

namespace Ariadne\BackupRestore;

/**
 * Verificación de integridad del archivo .wpbk.
 *
 * No hay cifrado. La integridad se comprueba antes de cualquier escritura.
 */
final class Checksums {

	use Singleton;

	/**
	 * @param string $file
	 * @return string|false
	 */
	public function hash_file( $file ) {
		return is_readable( $file ) ? hash_file( 'sha256', $file ) : false;
	}

	/**
	 * Genera la línea manifest para un archivo.
	 *
	 * @param string $file
	 * @param string $relative
	 * @return array
	 */
	public function describe( $file, $relative = '' ) {
		return array(
			'path'   => '' === $relative ? basename( $file ) : ltrim( $relative, '/' ),
			'size'   => is_file( $file ) ? filesize( $file ) : 0,
			'sha256' => $this->hash_file( $file ),
		);
	}

	/**
	 * Parsea un checksums.sha256 con formato "<hash>  <nombre>".
	 *
	 * @param string $file
	 * @return array
	 */
	public function parse( $file ) {
		return is_readable( $file ) ? $this->parse_content( (string) file_get_contents( $file ) ) : array();
	}

	/**
	 * Parsea el contenido de un checksums.sha256 sin necesidad de archivo temporal.
	 *
	 * @param string $content
	 * @return array
	 */
	public function parse_content( $content ) {
		$out = array();
		foreach ( preg_split( '/\r?\n/', (string) $content ) as $line ) {
			if ( preg_match( '/^([a-f0-9]{64})\s+\*?(.+)$/', trim( $line ), $m ) ) {
				$out[ ltrim( $m[2], './' ) ] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * @param string $archive
	 * @param string $relative_name
	 * @return bool
	 */
	public function verify_member( $archive, $relative_name, $expected_hash ) {
		if ( ! class_exists( '\\ZipArchive' ) ) {
			return false;
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return false;
		}
		$stream = $zip->getStream( $relative_name );
		if ( false === $stream ) {
			$zip->close();
			return false;
		}

		// Se calcula el hash del flujo directamente: ni temporales ni el .wpbk completo
		// en memoria, aunque database.sql.gz sea grande.
		$context = hash_init( 'sha256' );
		while ( ! feof( $stream ) ) {
			$chunk = fread( $stream, 8192 );
			if ( false === $chunk ) {
				break;
			}
			hash_update( $context, $chunk );
		}
		fclose( $stream );
		$zip->close();

		return hash_equals( strtolower( (string) $expected_hash ), hash_final( $context ) );
	}

	/**
	 * Comprueba la lista de control de un .wpbk sin extraerlo a disco.
	 *
	 * @param string $archive
	 * @return true|\WP_Error
	 */
	public function verify_archive( $archive ) {
		if ( ! is_readable( $archive ) || ! class_exists( '\\ZipArchive' ) ) {
			return new \WP_Error( 'ariadne_unreadable_package', __( 'No se pudo leer el paquete para verificar su checksum.', 'ariadne-backup-restore' ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return new \WP_Error( 'ariadne_bad_package', __( 'No se pudo abrir el .wpbk para verificar su checksum.', 'ariadne-backup-restore' ) );
		}
		$stream = $zip->getStream( 'checksums.sha256' );
		if ( false === $stream ) {
			$zip->close();
			return new \WP_Error( 'ariadne_no_checksums', __( 'El paquete no trae checksums.sha256.', 'ariadne-backup-restore' ) );
		}
		$raw = '';
		while ( ! feof( $stream ) ) {
			$chunk = fread( $stream, 8192 );
			if ( false === $chunk ) {
				break;
			}
			$raw .= $chunk;
		}
		fclose( $stream );
		$zip->close();

		$checksums = $this->parse_content( $raw );
		if ( empty( $checksums ) ) {
			return new \WP_Error( 'ariadne_no_checksums', __( 'checksums.sha256 está vacío o no tiene un formato válido.', 'ariadne-backup-restore' ) );
		}

		foreach ( $checksums as $name => $expected ) {
			if ( ! $this->verify_member( $archive, $name, $expected ) ) {
				return new \WP_Error(
					'ariadne_bad_checksum',
					sprintf( __( 'Integridad inválida en %s.', 'ariadne-backup-restore' ), $name )
				);
			}
		}

		return true;
	}

	/**
	 * Comprueba la lista de control completa de un paquete ya extraído.
	 *
	 * @param string $dir
	 * @return true|\WP_Error
	 */
	public function verify_directory( $dir ) {
		$checksums = $this->parse( rtrim( $dir, '/' ) . '/checksums.sha256' );
		if ( empty( $checksums ) ) {
			return new \WP_Error(
				'ariadne_no_checksums',
				sprintf(
					/* translators: 1: ruta revisada */
					__( 'No se encontró checksums.sha256 en %1$s. Si no has analizado el archivo en esta página, vuelve a subirlo y pulsa «Analizar archivo».', 'ariadne-backup-restore' ),
					rtrim( $dir, '/' ) . '/'
				)
			);
		}

		foreach ( $checksums as $name => $expected ) {
			$file = rtrim( $dir, '/' ) . '/' . $name;
			if ( ! is_file( $file ) ) {
				return new \WP_Error( 'ariadne_missing_member', sprintf( __( 'Falta %s en el paquete.', 'ariadne-backup-restore' ), $name ) );
			}
			if ( ! hash_equals( $expected, (string) $this->hash_file( $file ) ) ) {
				return new \WP_Error( 'ariadne_bad_checksum', sprintf( __( 'Integridad inválida en %s.', 'ariadne-backup-restore' ), $name ) );
			}
		}

		return true;
	}
}
