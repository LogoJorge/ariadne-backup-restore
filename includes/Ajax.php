<?php

namespace Ariadne\BackupRestore;

/**
 * Endpoints exclusivos de WP-Admin. Ninguno se expone por URL pública.
 */
final class Ajax {

	use Singleton;

	public function register() {
		$actions = array(
			'ariadne_export_start',
			'ariadne_export_step',
			'ariadne_create_package',
			'ariadne_upload_single',
			'ariadne_list_packages',
			'ariadne_use_package',
			'ariadne_delete_package',
			'ariadne_preflight',
			'ariadne_resume',
			'ariadne_step',
			'ariadne_rollback',
			'ariadne_cleanup',
			'ariadne_cleanup_exports',
			'ariadne_prefix_preview',
			'ariadne_apply_ini',
		);

		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, $action ) );
		}

		// La sustitución de wp_users puede cerrar la sesión a mitad del
		// proceso. Este único endpoint sigue disponible sin sesión, pero
		// solo con el token secreto de la operación en curso.
		add_action( 'wp_ajax_nopriv_ariadne_step', array( $this, 'ariadne_step' ) );
	}

	private function guard() {
		if ( ! current_user_can( 'bk_manage_backups' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permisos insuficientes.', 'ariadne-backup-restore' ) ), 403 );
		}
		check_ajax_referer( 'ariadne_admin', 'nonce' );
	}

	/**
	 * Guardia del bucle de restauración. Cuando la importación sustituye la
	 * tabla de usuarios, la sesión administrativa puede dejar de ser válida.
	 * En ese caso se autoriza cada lote con el token secreto de la operación,
	 * que solo se entregó a la página de administración que la inició.
	 */
	private function guard_operation() {
		if ( current_user_can( 'bk_manage_backups' ) ) {
			check_ajax_referer( 'ariadne_admin', 'nonce' );
			return;
		}

		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$token     = sanitize_key( wp_unslash( $_POST['operation_token'] ?? '' ) );
		$state     = StateStore::instance()->get( $operation );
		if ( '' !== $token && null !== $state && ! empty( $state['token'] ) && hash_equals( (string) $state['token'], $token ) ) {
			$expires = (int) ( $state['token_expires'] ?? 0 );
			if ( $expires > time() ) {
				return;
			}
		}

		wp_send_json_error( array( 'message' => __( 'Permisos insuficientes o token de operación caducado. Vuelve a analizar el archivo.', 'ariadne-backup-restore' ) ), 403 );
	}

	/**
	 * Exige que la operación sea de restauración. Exportación y restauración
	 * comparten almacén de estado; sin este control un id de exportación
	 * podría introducirse en el motor de restauración.
	 *
	 * @param string $operation
	 * @return array
	 */
	private function restore_state( $operation ) {
		$state = StateStore::instance()->get( $operation );
		if ( null === $state || 'restore' !== (string) ( $state['kind'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'Esa operación no es una restauración. Sube o elige un paquete .wpbk.', 'ariadne-backup-restore' ) ), 400 );
		}
		return $state;
	}

	/**
	 * Descarga binaria con soporte de HEAD, Content-Length y Range/206.
	 * El soporte de rangos permite reanudar y usar varios hilos con un gestor
	 * de descargas (cada hilo pide un tramo con `Range: bytes=inicio-fin`).
	 *
	 * @param string $path
	 * @param string $filename
	 * @param string $content_type
	 * @return void
	 */
	private function stream_file( $path, $filename, $content_type = 'application/octet-stream' ) {
		if ( ! is_readable( $path ) || is_dir( $path ) ) {
			wp_die( esc_html__( 'Archivo no encontrado.', 'ariadne-backup-restore' ) );
		}

		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'No se pudo abrir el archivo para descargar.', 'ariadne-backup-restore' ) );
		}
		$size = (int) filesize( $path );

		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		ignore_user_abort( true );
		@set_time_limit( 0 );
		@ini_set( 'zlib.output_compression', '0' );
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );
		}

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', (string) $filename ) . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate' );

		$start   = 0;
		$end     = $size - 1;
		$range   = isset( $_SERVER['HTTP_RANGE'] ) ? trim( (string) $_SERVER['HTTP_RANGE'] ) : '';
		if ( '' !== $range && 0 === stripos( $range, 'bytes=' ) && false === strpos( $range, ',' ) ) {
			$spec = trim( substr( $range, 6 ) );
			if ( preg_match( '/^(\d*)-(\d*)$/', $spec, $m ) ) {
				$has_start = '' !== $m[1];
				$has_end   = '' !== $m[2];
				if ( $has_start && $has_end ) {
					$start = (int) $m[1];
					$end   = (int) $m[2];
				} elseif ( $has_start ) {
					$start = (int) $m[1];
					$end   = $size - 1;
				} elseif ( $has_end ) {
					$suffix = (int) $m[2];
					if ( $suffix > 0 ) {
						$start = max( 0, $size - $suffix );
						$end   = $size - 1;
					} else {
						$start = 0;
						$end   = -1;
					}
				}
				if ( $start > $end || $start >= $size || $end < 0 ) {
					while ( ob_get_level() > 0 ) {
						@ob_end_clean();
					}
					header( 'HTTP/1.1 416 Range Not Satisfiable', true, 416 );
					header( 'Content-Range: bytes */' . $size );
					fclose( $handle );
					exit;
				}
				if ( $end >= $size ) {
					$end = $size - 1;
				}
				header( 'HTTP/1.1 206 Partial Content', true, 206 );
				header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
			}
		}

		$length = max( 0, $end - $start + 1 );
		header( 'Content-Length: ' . $length );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'HEAD' === $method ) {
			fclose( $handle );
			exit;
		}

		if ( 0 !== fseek( $handle, $start ) ) {
			fclose( $handle );
			exit;
		}
		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, (int) min( 1048576, $remaining ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- descarga binaria del paquete.
			flush();
			$remaining -= strlen( $chunk );
		}
		fclose( $handle );
		exit;
	}

	/**
	 * @param string $content
	 * @param string $filename
	 * @param string $content_type
	 * @return void
	 */
	private function stream_text( $content, $filename, $content_type ) {
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- descarga de texto generado por el plugin.
		exit;
	}

	/**
	 * @return array
	 */
	private function export_options() {
		return array(
			'include_db'         => ! empty( $_POST['include_db'] ),
			'include_themes'     => ! empty( $_POST['include_themes'] ),
			'include_mu_plugins' => ! empty( $_POST['include_mu_plugins'] ),
			'include_uploads'    => ! empty( $_POST['include_uploads'] ),
			'url_pairs'          => sanitize_textarea_field( wp_unslash( $_POST['url_pairs'] ?? '' ) ),
			'prefix_mode'        => sanitize_key( wp_unslash( $_POST['prefix_mode'] ?? 'auto' ) ),
			'plugins'            => array_values( array_map( 'sanitize_key', (array) ( $_POST['plugins'] ?? array() ) ) ),
			'excluded_tables'    => array_values( array_map( 'sanitize_text_field', (array) ( $_POST['excluded_tables'] ?? array() ) ) ),
		);
	}

	public function ariadne_export_start() {
		$this->guard();

		$space = SystemInfo::instance()->export_space_check();
		if ( empty( $space['ok'] ) ) {
			wp_send_json_error( array( 'message' => $space['message'] ) );
		}

		try {
			$operation_id = BackupEngine::instance()->start( $this->export_options() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		wp_send_json_success(
			array(
				'operation_id' => $operation_id,
				'percent'      => 0,
				'message'      => __( 'Preparando el paquete…', 'ariadne-backup-restore' ),
			)
		);
	}

	public function ariadne_export_step() {
		$this->guard();

		$operation_id = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		try {
			$result = BackupEngine::instance()->step( $operation_id );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'], 'phase' => $result['phase'] ?? '' ) );
		}

		if ( ! empty( $result['package'] ) ) {
			$download_url = $this->package_download_url( $operation_id );
			if ( '' !== $download_url ) {
				$result['download_url'] = $download_url;
			}
		}

		wp_send_json_success( $result );
	}

	/**
	 * Atajo de generación completa. La interfaz no lo usa; queda para scripts.
	 */
	public function ariadne_create_package() {
		$this->guard();

		try {
			$result = BackupEngine::instance()->create( $this->export_options() );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		if ( empty( $result['package'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo generar el paquete.', 'ariadne-backup-restore' ) ) );
		}

		wp_send_json_success(
			array(
				'message'            => __( 'Paquete .wpbk generado.', 'ariadne-backup-restore' ),
				'operation_id'       => $result['operation_id'],
				'filename'           => $result['filename'],
				'backup_slot'        => $result['backup_slot'] ?? null,
				'created_at'         => $result['created_at'] ?? null,
				'created_at_display' => $result['created_at_display'] ?? null,
				'sha256'             => $result['sha256'],
				'stats'              => $result['stats'],
				'manifest'           => $result['manifest'],
				'excluded_archives'  => $result['excluded_archives'] ?? array(),
				'download_url'       => $this->package_download_url( $result['operation_id'] ),
			)
		);
	}

	/**
	 * URL temporal firmada para descargar un paquete sin depender de la cookie
	 * de WordPress. Permite que un gestor multi-hilo (FDM, aria2c) abra varias
	 * conexiones y reanude con Range. Expira a las 24 horas y sirve solo ese
	 * paquete dentro del directorio privado.
	 *
	 * @param string $operation_id
	 * @return string
	 */
	public function package_download_url( $operation_id ) {
		$operation = sanitize_key( (string) $operation_id );
		if ( '' === $operation ) {
			return '';
		}
		$state = StateStore::instance()->get( $operation );
		if ( null === $state || empty( $state['package'] ) || ! in_array( (string) ( $state['kind'] ?? '' ), array( 'export', 'restore' ), true ) ) {
			return '';
		}
		$package = $this->resolve_private_package( $state['package'] );
		if ( is_wp_error( $package ) || ! is_readable( $package ) ) {
			return '';
		}
		$filename = sanitize_file_name( (string) ( $state['filename'] ?? basename( $package ) ) );
		if ( '' === $filename ) {
			$filename = basename( $package );
		}
		$expires   = time() + DAY_IN_SECONDS;
		$signature = hash_hmac( 'sha256', $operation . '|' . $filename . '|' . $expires, wp_salt( 'auth' ) );
		return add_query_arg(
			array(
				'action'    => 'ariadne_download_package',
				'id'        => $operation,
				'filename'  => $filename,
				'expires'   => $expires,
				'signature' => $signature,
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function ariadne_download_package() {
		$operation = sanitize_key( (string) ( $_REQUEST['id'] ?? '' ) );
		$state     = '' !== $operation ? StateStore::instance()->get( $operation ) : null;
		if ( null === $state || empty( $state['package'] ) || ! in_array( (string) ( $state['kind'] ?? '' ), array( 'export', 'restore' ), true ) ) {
			wp_die( esc_html__( 'Paquete no encontrado.', 'ariadne-backup-restore' ) );
		}
		// La descarga sirve solo para archivos creados por el plugin dentro de
		// su directorio privado; nunca para una ruta arbitraria del servidor.
		$package = $this->resolve_private_package( $state['package'] );
		if ( is_wp_error( $package ) || ! is_readable( $package ) ) {
			wp_die( esc_html__( 'Paquete no encontrado.', 'ariadne-backup-restore' ) );
		}

		// El nombre de la cabecera sale siempre del estado del servidor, no
		// de la URL; el parámetro `filename` solo se conserva por compatibilidad.
		$filename = sanitize_file_name( (string) ( $state['filename'] ?? basename( $package ) ) );
		if ( '' === $filename ) {
			$filename = basename( $package );
		}

		$authorized = false;
		if ( current_user_can( 'bk_manage_backups' ) && wp_verify_nonce( (string) ( $_REQUEST['nonce'] ?? '' ), 'ariadne_download' ) ) {
			$authorized = true;
		} elseif ( ! empty( $_REQUEST['signature'] ) && ! empty( $_REQUEST['expires'] ) ) {
			$expires = (int) $_REQUEST['expires'];
			if ( $expires >= time() ) {
				$expected = hash_hmac( 'sha256', $operation . '|' . $filename . '|' . $expires, wp_salt( 'auth' ) );
				if ( hash_equals( $expected, (string) $_REQUEST['signature'] ) ) {
					$authorized = true;
				}
			}
		}
		if ( ! $authorized ) {
			wp_die( esc_html__( 'Permisos insuficientes o enlace de descarga caducado.', 'ariadne-backup-restore' ), '', array( 'response' => 403 ) );
		}

		$this->stream_file( $package, $filename );
	}

	/**
	 * Descarga del log de una operación, para diagnóstico en producción.
	 */
	public function ariadne_download_log() {
		if ( ! current_user_can( 'bk_manage_backups' ) ) {
			wp_die( esc_html__( 'Permisos insuficientes.', 'ariadne-backup-restore' ) );
		}
		if ( ! wp_verify_nonce( (string) ( $_REQUEST['nonce'] ?? '' ), 'ariadne_download' ) ) {
			wp_die( esc_html__( 'Nonce inválido.', 'ariadne-backup-restore' ) );
		}

		$operation = sanitize_key( (string) ( $_REQUEST['id'] ?? '' ) );
		$log = ariadne_plugin()->private_dir() . '/logs/' . $operation . '.log';
		if ( '' === $operation || ! is_readable( $log ) ) {
			wp_die( esc_html__( 'Todavía no hay log para esta operación.', 'ariadne-backup-restore' ) );
		}
		$this->stream_file( $log, 'ariadne-' . $operation . '.log', 'text/plain; charset=utf-8' );
	}

	/**
	 * Subida de UN solo archivo, sin fragmentos.
	 */
	public function ariadne_upload_single() {
		$this->guard();

		// El id lo genera SIEMPRE el servidor. Si el navegador pudiera elegirlo,
		// podría reutilizar el token y la fase de una operación anterior.
		$operation = StateStore::instance()->new_operation_id();

		if ( empty( $_FILES['package'] ) ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: upload_max_filesize */
						__( 'No llegó el archivo. Revisa upload_max_filesize y post_max_size en cPanel (actuales: %1$s y %2$s).', 'ariadne-backup-restore' ),
						esc_html( (string) ini_get( 'upload_max_filesize' ) ),
						esc_html( (string) ini_get( 'post_max_size' ) )
					),
				)
			);
		}

		$file = $_FILES['package'];
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $error ) {
			wp_send_json_error( array( 'message' => $this->upload_error_message( $error ) ) );
		}
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'El archivo no pasó el control de subida de WordPress.', 'ariadne-backup-restore' ) ) );
		}

		$name = sanitize_file_name( (string) ( $file['name'] ?? 'paquete.wpbk' ) );
		if ( 'wpbk' !== strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			wp_send_json_error( array( 'message' => __( 'El archivo debe terminar en .wpbk.', 'ariadne-backup-restore' ) ) );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 ) {
			wp_send_json_error( array( 'message' => __( 'El archivo está vacío.', 'ariadne-backup-restore' ) ) );
		}

		$dir = ariadne_plugin()->private_dir() . '/uploads';
		wp_mkdir_p( $dir );
		$final = $dir . '/' . $operation . '.wpbk';

		if ( ! move_uploaded_file( $file['tmp_name'], $final ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo guardar el archivo en el directorio privado.', 'ariadne-backup-restore' ) ) );
		}

		// 0.1.5: no se lee el archivo completo al subir. La longitud y la huella
		// barata bastan para avisar de una subida truncada; el SHA-256 es opcional.
		$fingerprint = $this->file_fingerprint( $final );
		$token       = bin2hex( random_bytes( 16 ) );
		$data        = array(
			'kind'           => 'restore',
			'token'          => $token,
			'token_expires'  => time() + DAY_IN_SECONDS,
			'phase'          => 'preflight',
			'package'        => $final,
			'package_owned'  => 1,
			'prefix_current' => WpConfig::instance()->current_prefix(),
			'filename'       => $name,
			'sha256'         => '',
			'fingerprint'    => $fingerprint,
			'size'           => $size,
			'progress'       => array( 'percent' => 100, 'message' => __( 'Archivo subido.', 'ariadne-backup-restore' ) ),
		);

		if ( ! StateStore::instance()->create( $operation, $data ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo crear la operación de restauración.', 'ariadne-backup-restore' ) ) );
		}

		wp_send_json_success(
			array(
				'operation'  => $operation,
				'token'      => $token,
				'file'       => $name,
				'size'       => $size,
				'fingerprint'=> $fingerprint,
				'sha256'     => '',
				'percent'    => 100,
				'message'    => __( 'Archivo único subido. Longitud comprobada.', 'ariadne-backup-restore' ),
			)
		);
	}

	/**
	 * Lista los .wpbk que ya están en el servidor, para no volver a subirlos.
	 *
	 * @return void
	 */
	public function ariadne_list_packages() {
		$this->guard();

		$private = ariadne_plugin()->private_dir();
		$dirs    = array(
			'uploads' => $private . '/uploads',
			'backups' => $private . '/backups',
			'packages' => $private . '/packages',
		);
		$items   = array();

		foreach ( $dirs as $origin => $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*.wpbk' ) as $file ) {
				if ( ! is_file( $file ) || ! is_readable( $file ) ) {
					continue;
				}
				$size  = (int) filesize( $file );
				$mtime = (int) filemtime( $file );
				$date  = gmdate( 'c', $mtime );
				$check = $this->cached_checksum_status( $file, $size, $mtime );
				$items[] = array(
					'path'            => $file,
					'name'            => basename( $file ),
					'origin'          => $origin,
					'size'            => $size,
					'size_display'    => SystemInfo::instance()->format_bytes( $size ),
					'date'            => $date,
					'date_display'    => Tools::instance()->format_datetime( $date ),
					'sha256'          => $this->cached_hash( $file, $size, $mtime ),
					'checksum_ok'     => $check['ok'],
					'checksum_state'  => $check['state'],
					'checksum_detail' => $check['message'],
				);
			}
		}

		usort(
			$items,
			function ( $a, $b ) {
				return strcmp( (string) $b['date'], (string) $a['date'] );
			}
		);
		$items = array_slice( $items, 0, 30 );

		wp_send_json_success(
			array(
				'items' => $items,
				'count' => count( $items ),
			)
		);
	}

	/**
	 * Reutiliza un .wpbk ya presente en el directorio privado como operación
	 * nueva, equivalente a la subida completa pero sin transferir el archivo.
	 *
	 * @return void
	 */
	public function ariadne_use_package() {
		$this->guard();

		$real = $this->resolve_private_package( wp_unslash( $_POST['path'] ?? '' ) );
		if ( is_wp_error( $real ) ) {
			wp_send_json_error( array( 'message' => $real->get_error_message() ) );
		}

		$size = (int) filesize( $real );
		if ( $size < 1 ) {
			wp_send_json_error( array( 'message' => __( 'El archivo está vacío.', 'ariadne-backup-restore' ) ) );
		}
		$fingerprint = $this->file_fingerprint( $real );

		$operation = StateStore::instance()->new_operation_id();
		$data      = array(
			'kind'           => 'restore',
			'token'          => bin2hex( random_bytes( 16 ) ),
			'token_expires'  => time() + DAY_IN_SECONDS,
			'phase'          => 'preflight',
			'package'        => $real,
			// El paquete detectado es compartido: «Limpiar» no debe borrarlo.
			'package_owned'  => 0,
			'prefix_current' => WpConfig::instance()->current_prefix(),
			'filename'       => basename( $real ),
			'sha256'         => '',
			'fingerprint'    => $fingerprint,
			'size'           => $size,
			'progress'       => array(
				'percent' => 100,
				'message' => __( 'Archivo detectado en el servidor.', 'ariadne-backup-restore' ),
			),
		);
		if ( ! StateStore::instance()->create( $operation, $data ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo crear la operación de restauración.', 'ariadne-backup-restore' ) ) );
		}

		wp_send_json_success(
			array(
				'operation'  => $operation,
				'token'      => $data['token'],
				'file'       => $data['filename'],
				'size'       => $size,
				'fingerprint'=> $fingerprint,
				'sha256'     => '',
				'percent'    => 100,
				'message'    => __( 'Paquete detectado en el servidor; no hace falta volver a subirlo.', 'ariadne-backup-restore' ),
			)
		);
	}

	/**
	 * Borra un .wpbk que ya está en el servidor, con confirmación en el navegador.
	 *
	 * @return void
	 */
	public function ariadne_delete_package() {
		$this->guard();

		$real = $this->resolve_private_package( wp_unslash( $_POST['path'] ?? '' ) );
		if ( is_wp_error( $real ) ) {
			wp_send_json_error( array( 'message' => $real->get_error_message() ) );
		}

		// Un paquete en mitad de una restauración no se puede borrar. Se
		// comprueban todas las fases (incluidas init, done y cleanup), salvo
		// estados abandonados hace más de 6 horas.
		foreach ( (array) glob( ariadne_plugin()->private_dir() . '/state/*.json' ) as $state_file ) {
			$state = json_decode( (string) file_get_contents( $state_file ), true );
			if ( ! is_array( $state ) || 'restore' !== (string) ( $state['kind'] ?? '' ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $state['phase'] ?? '' ), StateStore::PHASES, true ) ) {
				continue;
			}
			$updated = strtotime( (string) ( $state['updated_at'] ?? '' ) );
			if ( false !== $updated && $updated < time() - 6 * HOUR_IN_SECONDS ) {
				continue;
			}
			$used = ! empty( $state['package'] ) ? realpath( (string) $state['package'] ) : false;
			if ( $used === $real ) {
				wp_send_json_error( array( 'message' => __( 'Ese paquete está en uso por una restauración en curso.', 'ariadne-backup-restore' ) ) );
			}
		}

		$size  = (int) filesize( $real );
		$mtime = (int) filemtime( $real );
		if ( ! @unlink( $real ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo borrar el archivo. Revisa los permisos de wp-content/ariadne-private/.', 'ariadne-backup-restore' ) ) );
		}

		$base = md5( $real . '|' . $size . '|' . $mtime );
		delete_transient( 'ariadne_pkg_hash_' . $base );
		delete_transient( 'ariadne_pkg_check_' . $base );

		wp_send_json_success(
			array(
				'file'    => basename( $real ),
				'message' => sprintf( __( 'Borrado %s.', 'ariadne-backup-restore' ), basename( $real ) ),
			)
		);
	}

	/**
	 * Valida que la ruta señale a un .wpbk dentro del directorio privado.
	 *
	 * @param mixed $path
	 * @return string|\WP_Error
	 */
	private function resolve_private_package( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return new \WP_Error( 'ariadne_no_package_path', __( 'No se indicó ningún paquete.', 'ariadne-backup-restore' ) );
		}
		$private = realpath( ariadne_plugin()->private_dir() );
		$real    = realpath( $path );
		if ( false === $private || false === $real || 0 !== strpos( $real, trailingslashit( $private ) ) || ! is_file( $real ) || 'wpbk' !== strtolower( (string) pathinfo( $real, PATHINFO_EXTENSION ) ) ) {
			return new \WP_Error( 'ariadne_bad_package_path', __( 'El archivo debe ser un .wpbk dentro del directorio privado de Ariadne.', 'ariadne-backup-restore' ) );
		}
		return $real;
	}

	/**
	 * Resultado de la verificación interna del paquete.
	 *
	 * Desde 0.1.5 NO se calcula al listar paquetes: en hosting compartido
	 * recorrer un .wpbk de 200 MB bloquea la pantalla. Solo se muestra un
	 * resultado si el operador lo pidió antes y quedó cacheado.
	 *
	 * @param string $file
	 * @param int    $size
	 * @param int    $mtime
	 * @return array{ok: bool, state: string, message: string}
	 */
	private function cached_checksum_status( $file, $size, $mtime ) {
		$key    = 'ariadne_pkg_check_' . md5( $file . '|' . $size . '|' . $mtime );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['ok'], $cached['state'], $cached['message'] ) ) {
			return $cached;
		}

		return array(
			'ok'      => false,
			'state'   => 'unchecked',
			'message' => __( 'Verificación SHA-256 no realizada (opcional).', 'ariadne-backup-restore' ),
		);
	}

	/**
	 * Huella barata del archivo: tamaño y fecha, sin leerlo completo.
	 *
	 * @param string $file
	 * @return string
	 */
	private function file_fingerprint( $file ) {
		$size  = is_file( $file ) ? (int) @filesize( $file ) : 0;
		$mtime = is_file( $file ) ? (int) @filemtime( $file ) : 0;
		return md5( $file . '|' . $size . '|' . $mtime );
	}

	/**
	 * Hash en caché. Nunca se calcula de forma automática; solo se muestra si
	 * ya existe por una verificación explícita.
	 *
	 * @param string $file
	 * @param int    $size
	 * @param int    $mtime
	 * @return string
	 */
	private function cached_hash( $file, $size, $mtime ) {
		$key  = 'ariadne_pkg_hash_' . md5( $file . '|' . $size . '|' . $mtime );
		$hash = get_transient( $key );
		return is_string( $hash ) && preg_match( '/^[a-f0-9]{64}$/', $hash ) ? $hash : '';
	}

	/**
	 * @param int $error
	 * @return string
	 */
	private function upload_error_message( $error ) {
		switch ( $error ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return sprintf(
					__( 'El archivo supera el límite del servidor (upload_max_filesize %s, post_max_size %s). Sube ambos valores en cPanel.', 'ariadne-backup-restore' ),
					esc_html( (string) ini_get( 'upload_max_filesize' ) ),
					esc_html( (string) ini_get( 'post_max_size' ) )
				);
			case UPLOAD_ERR_PARTIAL:
				return __( 'La subida se cortó antes de terminar.', 'ariadne-backup-restore' );
			case UPLOAD_ERR_NO_FILE:
				return __( 'No se seleccionó ningún archivo.', 'ariadne-backup-restore' );
			case UPLOAD_ERR_NO_TMP_DIR:
				return __( 'Falta el directorio temporal de PHP.', 'ariadne-backup-restore' );
			case UPLOAD_ERR_CANT_WRITE:
				return __( 'PHP no pudo escribir el archivo subido.', 'ariadne-backup-restore' );
			case UPLOAD_ERR_EXTENSION:
				return __( 'Una extensión de PHP bloqueó la subida.', 'ariadne-backup-restore' );
			default:
				return sprintf( __( 'Error de subida desconocido (código %d).', 'ariadne-backup-restore' ), $error );
		}
	}

	public function ariadne_preflight() {
		$this->guard();

		$operation        = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$prefix           = sanitize_key( wp_unslash( $_POST['prefix_target'] ?? '' ) );
		$sync_config      = ! empty( $_POST['sync_config'] );
		$verify_integrity = ! empty( $_POST['verify_integrity'] );
		$config_prefix    = WpConfig::instance()->current_prefix();
		$state            = $this->restore_state( $operation );
		if ( empty( $state['package'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Primero sube el archivo .wpbk.', 'ariadne-backup-restore' ) ) );
		}

		$package      = (string) $state['package'];
		$current_size = (int) @filesize( $package );
		$expected_size = (int) ( $state['size'] ?? 0 );
		$fingerprint  = $this->file_fingerprint( $package );
		$length_ok    = $expected_size > 0 && $current_size === $expected_size;
		$same_file    = empty( $state['fingerprint'] ) || hash_equals( (string) $state['fingerprint'], $fingerprint );

		// Avisos NO restrictivos: se informa, pero «Iniciar» sigue disponible.
		$warnings = array();
		if ( ! $length_ok || ! $same_file ) {
			$warnings[] = sprintf(
				/* translators: 1: expected size, 2: current size */
				__( 'Aviso de longitud: el archivo era de %1$s cuando se seleccionó y ahora mide %2$s. Puede estar truncado o reemplazado; la restauración continúa igualmente.', 'ariadne-backup-restore' ),
				SystemInfo::instance()->format_bytes( $expected_size ),
				SystemInfo::instance()->format_bytes( $current_size )
			);
		}
		$space_check = SystemInfo::instance()->restore_space_check( $current_size );
		$warnings[]  = $space_check['message'];

		if ( $current_size < 1 ) {
			wp_send_json_error( array( 'message' => __( 'El archivo está vacío.', 'ariadne-backup-restore' ) ) );
		}
		if ( ! class_exists( '\\ZipArchive' ) ) {
			wp_send_json_error( array( 'message' => __( 'Falta la extensión ZIP de PHP en este servidor.', 'ariadne-backup-restore' ) ) );
		}
		if ( '' !== $prefix && $prefix !== $config_prefix && ! $sync_config ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: 1: chosen prefix, 2: prefix in wp-config.php */
						__( 'El prefijo elegido (%1$s) no coincide con wp-config.php (%2$s). Activa «Actualizar wp-config.php automáticamente» o deja el prefijo que tiene WordPress; si no, la instalación dejará de cargar.', 'ariadne-backup-restore' ),
						$prefix,
						$config_prefix
					),
					'config_prefix'   => $config_prefix,
					'config_mismatch' => true,
				)
			);
		}

		$extract_dir = ariadne_plugin()->private_dir() . '/packages/' . $operation;
		if ( is_dir( $extract_dir ) ) {
			Tools::remove_tree( $extract_dir );
		}
		if ( ! wp_mkdir_p( $extract_dir ) ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo crear el directorio de trabajo del paquete.', 'ariadne-backup-restore' ) ) );
		}
		// Se guarda antes de verificar: si la extracción falla, «Iniciar
		// restauración» sabrá dónde reconstruir el paquete.
		StateStore::instance()->update( $operation, array( 'extract_dir' => $extract_dir ) );

		try {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $package ) ) {
				throw new \RuntimeException( __( 'No se pudo abrir el .wpbk.', 'ariadne-backup-restore' ) );
			}
			$extract = SafeZip::extract( $zip, $extract_dir );
			$zip->close();
			if ( is_wp_error( $extract ) ) {
				throw new \RuntimeException( $extract->get_error_message() );
			}

			$check = RestoreEngine::instance()->preflight( $extract_dir, $prefix, $verify_integrity );
			if ( is_wp_error( $check ) ) {
				// El SHA-256 es opcional. Si falla, se avisa y se continúa;
				// solo bloquean los errores estructurales del paquete.
				if ( in_array( $check->get_error_code(), array( 'ariadne_no_checksums', 'ariadne_bad_checksum', 'ariadne_missing_member' ), true ) ) {
					$warnings[] = sprintf(
						/* translators: %s: checksum error */
						__( 'Aviso: la verificación SHA-256 opcional no se superó (%s). Se continúa igualmente.', 'ariadne-backup-restore' ),
						$check->get_error_message()
					);
				} else {
					throw new \RuntimeException( $check->get_error_message() );
				}
			} elseif ( $verify_integrity ) {
				$warnings[] = __( 'Verificación SHA-256 opcional: correcta.', 'ariadne-backup-restore' );
			} else {
				$warnings[] = __( 'Verificación SHA-256 no realizada (opcional). La comprobación de longitud y espacio sí se hizo.', 'ariadne-backup-restore' );
			}

			// El destino se decide AQUÍ, no al exportar. El manifiesto declara
			// la URL de origen (home y siteurl); el motor genera los pares con
			// el mismo criterio que usa la fase «urls».
			$manifest = json_decode( (string) file_get_contents( $extract_dir . '/manifest.json' ), true );
			$manifest = is_array( $manifest ) ? $manifest : array();
			$source   = (string) ( $manifest['source_site_url'] ?? '' );
			$destination = home_url();
			$pairs    = RestoreEngine::instance()->destination_url_pairs( $manifest );

			$options = array_merge(
				(array) ( $state['options'] ?? array() ),
				array(
					'prefix_target'           => $prefix,
					'source_site_url'         => $source,
					'source_admin_url'        => (string) ( $manifest['source_admin_url'] ?? '' ),
					'destination_url'         => $destination,
					'destination_admin_url'   => site_url(),
					'url_pairs'               => $pairs,
					'prefix_current'          => $config_prefix,
					'created_at'              => (string) ( $manifest['created_at'] ?? '' ),
					'verify_integrity'        => $verify_integrity ? 1 : 0,
				)
			);

			StateStore::instance()->update(
				$operation,
				array(
					'phase'          => 'preflight',
					'extract_dir'    => $extract_dir,
					'prefix_current' => $config_prefix,
					'options'        => $options,
					'preflight_ok'   => 1,
				)
			);

			$created_at = (string) ( $options['created_at'] );

			wp_send_json_success(
				array(
					'message'               => __( 'Preflight correcto: manifiesto, motor compatible, longitud y espacio comprobados.', 'ariadne-backup-restore' ),
					'phase'                 => 'preflight',
					'source_site_url'       => $source,
					'source_admin_url'      => $options['source_admin_url'],
					'destination_url'       => $destination,
					'destination_admin_url' => $options['destination_admin_url'],
					'url_pairs'             => $pairs,
					'package_filename'      => (string) ( $state['filename'] ?? '' ),
					'created_at'            => $created_at,
					'created_at_display'    => Tools::instance()->format_datetime( $created_at ),
					'config_prefix'         => $config_prefix,
					'config_mismatch'       => $prefix !== $config_prefix,
					'warnings'              => $warnings,
					'length_check'          => array(
						'ok'       => $length_ok && $same_file,
						'expected' => (int) $expected_size,
						'current'  => (int) $current_size,
					),
					'space_check'           => $space_check,
				)
			);
		} catch ( \Throwable $e ) {
			if ( is_dir( $extract_dir ) ) {
				Tools::remove_tree( $extract_dir );
			}
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public function ariadne_step() {
		$this->guard_operation();

		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$phase     = sanitize_key( wp_unslash( $_POST['phase'] ?? 'init' ) );

		$previous = $this->restore_state( $operation );
		$stored_options = (array) ( $previous['options'] ?? array() );

		// Con la sesión administrativa sustituida por la importación de
		// usuarios, el bucle sigue con el token de la operación. En esa ruta
		// no se aceptan opciones nuevas del POST: se usan exactamente las
		// guardadas durante el preflight/los primeros lotes.
		if ( current_user_can( 'bk_manage_backups' ) ) {
			$options = array(
				'prefix_target'  => sanitize_key( wp_unslash( $_POST['prefix_target'] ?? '' ) ),
				'sync_config'    => ! empty( $_POST['sync_config'] ),
				'user_strategy'  => sanitize_key( wp_unslash( $_POST['user_strategy'] ?? 'replace' ) ),
				'default_author' => absint( $_POST['default_author'] ?? 0 ),
				'preserve'       => ! empty( $_POST['preserve'] ),
				'rewrite'        => ! empty( $_POST['rewrite'] ),
				'dry_run'        => ! empty( $_POST['dry_run'] ),
			);
			$rewrite = ! empty( $_POST['rewrite'] );
			if ( ! $rewrite ) {
				$options['url_pairs'] = array();
			} else {
				$raw_pairs = sanitize_textarea_field( wp_unslash( $_POST['url_pairs'] ?? '' ) );
				if ( '' !== trim( $raw_pairs ) ) {
					$options['url_pairs'] = UrlRewriter::instance()->normalize( (array) preg_split( '/\r?\n/', $raw_pairs ) );
				} else {
					$options['url_pairs'] = (array) ( $stored_options['url_pairs'] ?? array() );
				}
			}
			$options = array_merge( $stored_options, $options );
			StateStore::instance()->update( $operation, array( 'options' => $options ) );
		} else {
			$options = $stored_options;
		}

		try {
			$result = RestoreEngine::instance()->execute_phase( $operation, $phase, $options );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage(), 'phase' => $phase ) );
		}
		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'], 'phase' => $phase ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Devuelve la fase REAL guardada para que «Reanudar» no fuerce «sql»
	 * saltándose «preserve» ni la sincronización de wp-config.php.
	 */
	public function ariadne_resume() {
		$this->guard_operation();

		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$state     = $this->restore_state( $operation );
		$phase     = (string) ( $state['phase'] ?? 'init' );
		if ( ! in_array( $phase, StateStore::PHASES, true ) || in_array( $phase, array( 'done', 'cleanup' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Esta operación no tiene una fase pendiente; vuelve a analizar un paquete.', 'ariadne-backup-restore' ) ) );
		}
		if ( empty( $state['preflight_ok'] ) && 'init' !== $phase ) {
			wp_send_json_error( array( 'message' => __( 'La operación no superó el preflight. Analiza el archivo antes de reanudar.', 'ariadne-backup-restore' ) ) );
		}

		wp_send_json_success(
			array(
				'phase'   => $phase,
				'message' => sprintf( __( 'Reanudando en la fase guardada: %s', 'ariadne-backup-restore' ), $phase ),
			)
		);
	}

	public function ariadne_rollback() {
		$this->guard();

		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$this->restore_state( $operation );
		$result = RestoreEngine::instance()->rollback( $operation );
		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}
		wp_send_json_success( $result );
	}

	public function ariadne_cleanup() {
		$this->guard();

		if ( 'LIMPIAR' !== sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Debes escribir LIMPIAR para confirmar.', 'ariadne-backup-restore' ) ) );
		}

		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$this->restore_state( $operation );
		$result = RestoreEngine::instance()->cleanup( $operation );
		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Limpieza de restos de exportaciones: stages, ZIPs temporales, estados
	 * huérfanos y retenciones .bak antiguas. Nunca toca el paquete vigente.
	 */
	public function ariadne_cleanup_exports() {
		$this->guard();

		if ( 'LIMPIAR' !== sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Debes escribir LIMPIAR para confirmar.', 'ariadne-backup-restore' ) ) );
		}

		$counts = PackageBuilder::instance()->cleanup( true );
		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: stages, 2: temporary packages, 3: orphan states, 4: old backups, 5: freed space */
					__( 'Limpieza completada: %1$d stages, %2$d temporales, %3$d estados huérfanos y %4$d retenciones antiguas. Espacio liberado: %5$s.', 'ariadne-backup-restore' ),
					$counts['stages'],
					$counts['temp_packages'],
					$counts['orphan_states'],
					$counts['old_bak'],
					SystemInfo::instance()->format_bytes( $counts['freed_bytes'] )
				),
				'counts'  => $counts,
			)
		);
	}

	/**
	 * Aplica .user.ini en la raíz de WordPress, con copia de seguridad.
	 */
	public function ariadne_apply_ini() {
		$this->guard();

		if ( 'APLICAR' !== sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Debes confirmar escribiendo APLICAR.', 'ariadne-backup-restore' ) ) );
		}

		$profile = sanitize_key( wp_unslash( $_POST['profile'] ?? 'sitio_pequeno' ) );
		if ( ! array_key_exists( $profile, SystemInfo::instance()->profiles() ) ) {
			wp_send_json_error( array( 'message' => __( 'Perfil de configuración no válido.', 'ariadne-backup-restore' ) ) );
		}
		if ( ! SystemInfo::instance()->supports_user_ini() ) {
			wp_send_json_error( array( 'message' => __( 'Este servidor no usa PHP-FPM ni CGI. Descarga el archivo y configúralo desde cPanel.', 'ariadne-backup-restore' ) ) );
		}

		$target = ABSPATH . '.user.ini';
		if ( is_dir( $target ) ) {
			wp_send_json_error( array( 'message' => __( 'Existe un directorio en la ruta de .user.ini.', 'ariadne-backup-restore' ) ) );
		}

		if ( is_file( $target ) ) {
			$backup_dir = ariadne_plugin()->private_dir() . '/config-backups';
			wp_mkdir_p( $backup_dir );
			$backup = $backup_dir . '/.user.ini.' . gmdate( 'Ymd-His' ) . '.bak';
			if ( ! copy( $target, $backup ) ) {
				wp_send_json_error( array( 'message' => __( 'No se pudo hacer copia del .user.ini anterior.', 'ariadne-backup-restore' ) ) );
			}
		}

		$content = SystemInfo::instance()->user_ini( $profile );
		$written = file_put_contents( $target, $content, LOCK_EX );
		if ( false === $written ) {
			wp_send_json_error( array( 'message' => __( 'No se pudo escribir .user.ini. Revisa permisos o usa cPanel.', 'ariadne-backup-restore' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => __( '.user.ini aplicado. Puede tardar hasta 5 minutos en tomar efecto.', 'ariadne-backup-restore' ),
				'file'    => $target,
			)
		);
	}

	/**
	 * Descarga del .user.ini generado para subirlo por cPanel.
	 */
	public function ariadne_download_user_ini() {
		if ( ! current_user_can( 'bk_manage_backups' ) ) {
			wp_die( esc_html__( 'Permisos insuficientes.', 'ariadne-backup-restore' ) );
		}
		if ( ! wp_verify_nonce( (string) ( $_REQUEST['nonce'] ?? '' ), 'ariadne_config' ) ) {
			wp_die( esc_html__( 'Nonce inválido.', 'ariadne-backup-restore' ) );
		}

		$profile = sanitize_key( (string) ( $_REQUEST['profile'] ?? 'sitio_pequeno' ) );
		if ( ! array_key_exists( $profile, SystemInfo::instance()->profiles() ) ) {
			wp_die( esc_html__( 'Perfil de configuración no válido.', 'ariadne-backup-restore' ), '', array( 'response' => 400 ) );
		}
		$content = SystemInfo::instance()->user_ini( $profile );

		$this->stream_text( $content, 'user.ini.txt', 'text/plain; charset=utf-8' );
	}

	public function ariadne_prefix_preview() {
		$this->guard();

		$old = sanitize_key( wp_unslash( $_POST['old_prefix'] ?? '' ) );
		$new = sanitize_key( wp_unslash( $_POST['new_prefix'] ?? '' ) );

		wp_send_json_success( PrefixMapper::instance()->preview( $old, $new ) );
	}

}
