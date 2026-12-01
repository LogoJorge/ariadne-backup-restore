<?php

namespace Ariadne\BackupRestore;

/**
 * Variables del sistema que el operador debe poder ver y ajustar en cPanel.
 */
final class SystemInfo {

	use Singleton;

	/** Opción donde el operador declara la cuota real de su cuenta. */
	const ACCOUNT_FREE_OPTION = 'ariadne_account_free_gb';

	/**
	 * @return array
	 */
	public function values() {
		$space = $this->disk_space();

		return array(
			'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
			'post_max_size'       => ini_get( 'post_max_size' ),
			'max_execution_time'  => ini_get( 'max_execution_time' ),
			'max_input_time'      => ini_get( 'max_input_time' ),
			'memory_limit'        => ini_get( 'memory_limit' ),
			'php_version'         => PHP_VERSION,
			'zip_extension'       => class_exists( '\\ZipArchive' ) ? __( 'Activa', 'ariadne-backup-restore' ) : __( 'FALTA', 'ariadne-backup-restore' ),
			'private_dir'         => ariadne_plugin()->private_dir(),
			'private_writable'    => is_writable( ariadne_plugin()->private_dir() ) ? __( 'Sí', 'ariadne-backup-restore' ) : __( 'NO', 'ariadne-backup-restore' ),
			'disk_space'          => sprintf( '%1$s de %2$s (%3$s%%)', $space['free_display'], $space['total_display'], $space['percent'] ),
			'disk_status'         => $space['status_label'],
			'account_free'        => $this->account_free_display(),
		);
	}

	/**
	 * Recomendación para subir un único archivo según el tamaño del sitio.
	 *
	 * @return array
	 */
	public function recommended() {
		return array(
			'sitio_pequeno' => array(
				'upload_max_filesize' => '128M',
				'post_max_size'       => '160M',
				'memory_limit'        => '256M',
				'max_execution_time'  => '300',
				'max_input_time'      => '300',
			),
			'sitio_mediano' => array(
				'upload_max_filesize' => '512M',
				'post_max_size'       => '640M',
				'memory_limit'        => '768M',
				'max_execution_time'  => '600',
				'max_input_time'      => '600',
			),
		);
	}

	/**
	 * Compara los valores actuales con el mínimo recomendado para sitio pequeño.
	 *
	 * @return array
	 */
	public function assess() {
		$recommended = $this->recommended();
		$minimum = $recommended['sitio_pequeno'];
		$values = $this->values();

		$labels = array(
			'upload_max_filesize' => __( 'Tamaño máximo de subida', 'ariadne-backup-restore' ),
			'post_max_size'       => __( 'Tamaño máximo de POST', 'ariadne-backup-restore' ),
			'memory_limit'        => __( 'Memoria de PHP', 'ariadne-backup-restore' ),
			'max_execution_time'  => __( 'Tiempo máximo de ejecución', 'ariadne-backup-restore' ),
			'max_input_time'      => __( 'Tiempo máximo de lectura', 'ariadne-backup-restore' ),
		);

		$out = array();
		foreach ( $labels as $key => $label ) {
			$actual = trim( (string) ( $values[ $key ] ?? '' ) );
			$unlimited = in_array( $actual, array( '-1', '0', '' ), true );
			$actual_bytes = $this->to_bytes( $actual );
			$min_bytes = $this->to_bytes( (string) $minimum[ $key ] );

			$out[ $key ] = array(
				'label'        => $label,
				'actual'       => $actual,
				'min'          => (string) $minimum[ $key ],
				'ok'           => $unlimited || $actual_bytes >= $min_bytes,
				'actual_bytes' => $actual_bytes,
				'min_bytes'    => $min_bytes,
			);
		}

		return $out;
	}

	/**
	 * @return bool
	 */
	public function has_alerts() {
		foreach ( $this->assess() as $row ) {
			if ( empty( $row['ok'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Contenido de .user.ini para un perfil dado.
	 *
	 * @param string $profile
	 * @return string
	 */
	public function user_ini( $profile = 'sitio_pequeno' ) {
		$recommended = $this->recommended();
		if ( ! isset( $recommended[ $profile ] ) ) {
			$profile = 'sitio_pequeno';
		}
		$row = $recommended[ $profile ];

		$lines = array(
			'; Generado por Ariadne Backup & Restore ' . ARIADNE_VERSION,
			'; Perfil: ' . $profile,
			'; Solo tiene efecto con PHP-FPM o CGI/FastCGI. Si no, ajusta cPanel.',
			'',
			'upload_max_filesize = ' . $row['upload_max_filesize'],
			'post_max_size = ' . $row['post_max_size'],
			'memory_limit = ' . $row['memory_limit'],
			'max_execution_time = ' . $row['max_execution_time'],
			'max_input_time = ' . $row['max_input_time'],
			'',
		);

		return implode( "\n", $lines );
	}

	/**
	 * @return string
	 */
	public function sapi() {
		return php_sapi_name();
	}

	/**
	 * @return bool
	 */
	public function supports_user_ini() {
		$sapi = strtolower( $this->sapi() );
		return false !== strpos( $sapi, 'fpm' ) || false !== strpos( $sapi, 'cgi' );
	}

	/**
	 * @return array
	 */
	public function profiles() {
		return array(
			'sitio_pequeno' => __( 'Sitio pequeño (hasta ~50 MB)', 'ariadne-backup-restore' ),
			'sitio_mediano' => __( 'Sitio mediano (hasta ~250 MB)', 'ariadne-backup-restore' ),
		);
	}

	/**
	 * @return string
	 */
	public function warning() {
		$upload = $this->to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post   = $this->to_bytes( (string) ini_get( 'post_max_size' ) );

		if ( $upload < 64 * 1024 * 1024 || $post < 64 * 1024 * 1024 ) {
			return __( 'Límite bajo: sube upload_max_filesize y post_max_size en cPanel antes de importar un .wpbk grande.', 'ariadne-backup-restore' );
		}
		return __( 'Límites de subida suficientes para la mayoría de sitios pequeños.', 'ariadne-backup-restore' );
	}

	/**
	 * Espacio libre del volumen donde se guardan los paquetes.
	 *
	 * @param string|null $path
	 * @return array
	 */
	public function disk_space( $path = null ) {
		$path = $path ? (string) $path : ariadne_plugin()->private_dir();
		if ( ! is_dir( $path ) ) {
			$path = ABSPATH;
		}

		$free  = @disk_free_space( $path );
		$total = @disk_total_space( $path );
		if ( false === $free || false === $total || $total <= 0 ) {
			return array(
				'free'          => 0,
				'total'         => 0,
				'percent'       => 0,
				'free_display'  => __( 'No disponible', 'ariadne-backup-restore' ),
				'total_display' => __( 'No disponible', 'ariadne-backup-restore' ),
				'status'        => 'unknown',
				'status_label'  => __( 'DESCONOCIDO', 'ariadne-backup-restore' ),
			);
		}

		$free     = (int) $free;
		$total    = (int) $total;
		$percent  = (int) round( ( $free / $total ) * 100 );
		$critical = $percent < 10 || $free < 512 * 1024 * 1024;
		$low      = $percent < 20 || $free < 1024 * 1024 * 1024;

		if ( $critical ) {
			$status = 'critical';
			$label  = __( 'CRÍTICO', 'ariadne-backup-restore' );
		} elseif ( $low ) {
			$status = 'low';
			$label  = __( 'BAJO', 'ariadne-backup-restore' );
		} else {
			$status = 'ok';
			$label  = __( 'Correcto', 'ariadne-backup-restore' );
		}

		return array(
			'free'          => $free,
			'total'         => $total,
			'percent'       => $percent,
			'free_display'  => $this->format_bytes( $free ),
			'total_display' => $this->format_bytes( $total ),
			'status'        => $status,
			'status_label'  => $label,
		);
	}

	/**
	 * Espacio libre real de la cuenta, declarado por el operador. En hosting
	 * compartido PHP solo ve el volumen completo, no la cuota de cPanel.
	 *
	 * @return int|null Bytes libres, o null si no se ha configurado.
	 */
	public function account_free_bytes() {
		$raw = get_option( self::ACCOUNT_FREE_OPTION, '' );
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			return null;
		}
		$gb = (float) str_replace( ',', '.', (string) $raw );
		if ( $gb < 0 ) {
			$gb = 0;
		}
		return (int) round( $gb * 1024 * 1024 * 1024 );
	}

	/**
	 * @return string
	 */
	public function account_free_display() {
		$bytes = $this->account_free_bytes();
		return null === $bytes ? __( 'Sin configurar', 'ariadne-backup-restore' ) : $this->format_bytes( $bytes );
	}

	/**
	 * Fila informativa del volumen: nunca dispara alertas.
	 *
	 * @return array
	 */
	public function space_assessment() {
		$space = $this->disk_space();
		return array(
			'label'         => __( 'Espacio del volumen del servidor', 'ariadne-backup-restore' ),
			'actual'        => sprintf( '%1$s de %2$s (%3$s%%)', $space['free_display'], $space['total_display'], $space['percent'] ),
			'min'           => __( 'Informativo (no es la cuota de la cuenta)', 'ariadne-backup-restore' ),
			'ok'            => true,
			'informational' => true,
		);
	}

	/**
	 * Fila de la cuota real declarada en Ajustes.
	 *
	 * @return array
	 */
	public function account_space_assessment() {
		$bytes = $this->account_free_bytes();
		return array(
			'label'      => __( 'Espacio libre real de la cuenta', 'ariadne-backup-restore' ),
			'actual'     => null === $bytes ? __( 'Sin configurar', 'ariadne-backup-restore' ) : $this->format_bytes( $bytes ),
			'min'        => __( '1 GB (al exportar se exige 3× el tamaño estimado)', 'ariadne-backup-restore' ),
			'ok'         => null !== $bytes && $bytes >= 1024 * 1024 * 1024,
			'configured' => null !== $bytes,
		);
	}

	/**
	 * Tamaño aproximado de lo que viajará en el paquete: base de datos más
	 * uploads. Solo se calcula cuando el operador va a generar un backup.
	 *
	 * @return int
	 */
	public function estimate_export_size() {
		global $wpdb;

		$database = 0;
		foreach ( (array) $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A ) as $row ) {
			$database += (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 );
		}

		$uploads = wp_upload_dir();
		$files   = 0;
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && is_dir( $uploads['basedir'] ) ) {
			$files = $this->dir_size( (string) $uploads['basedir'] );
		}

		return (int) ( $database + $files );
	}

	/**
	 * Comprobación previa a la exportación: staging + ZIP + retención pueden
	 * necesitar hasta tres veces el tamaño estimado del sitio. Si el operador
	 * declaró su cuota real, se usa esa y no el volumen del servidor.
	 *
	 * @return array
	 */
	public function export_space_check() {
		$space    = $this->disk_space();
		$estimate = $this->estimate_export_size();
		$required = (int) max( 512 * 1024 * 1024, ( $estimate * 3 ) + ( 128 * 1024 * 1024 ) );
		$account  = $this->account_free_bytes();

		if ( null === $account && 'unknown' === $space['status'] ) {
			return array(
				'ok'       => false,
				'free'     => 0,
				'required' => $required,
				'estimate' => $estimate,
				'source'   => __( 'volumen del servidor', 'ariadne-backup-restore' ),
				'message'  => __( 'No se pudo consultar el espacio libre. Declara el espacio libre real de tu cuenta en Ajustes antes de generar el paquete.', 'ariadne-backup-restore' ),
			);
		}

		$free = null === $account ? (int) $space['free'] : $account;
		$source = null === $account
			? __( 'volumen del servidor (declara tu cuota en Ajustes)', 'ariadne-backup-restore' )
			: __( 'cuota real de la cuenta', 'ariadne-backup-restore' );

		$ok = $free >= $required;
		if ( $ok ) {
			$message = sprintf(
				/* translators: 1: source, 2: free space, 3: required space, 4: estimated package size */
				__( 'Espacio suficiente en la %1$s: %2$s libres y se necesitan %3$s (paquete estimado: %4$s). Se reserva espacio para staging, ZIP y retención.', 'ariadne-backup-restore' ),
				$source,
				$this->format_bytes( $free ),
				$this->format_bytes( $required ),
				$this->format_bytes( $estimate )
			);
		} else {
			$message = sprintf(
				/* translators: 1: source, 2: free space, 3: required space, 4: estimated package size */
				__( 'Espacio insuficiente en la %1$s: solo hay %2$s libres y se necesitan al menos %3$s (paquete estimado: %4$s). Libera espacio o reduce el alcance antes de generar el paquete.', 'ariadne-backup-restore' ),
				$source,
				$this->format_bytes( $free ),
				$this->format_bytes( $required ),
				$this->format_bytes( $estimate )
			);
		}

		return array(
			'ok'       => $ok,
			'free'     => $free,
			'required' => $required,
			'estimate' => $estimate,
			'source'   => $source,
			'message'  => $message,
		);
	}

	/**
	 * Comprobación previa a la restauración: extracción, copia de archivos y
	 * margen de seguridad. Es informativa: nunca impide pulsar «Iniciar».
	 *
	 * @param int $package_size Tamaño del .wpbk en bytes.
	 * @return array
	 */
	public function restore_space_check( $package_size ) {
		$package_size = max( 0, (int) $package_size );
		$space        = $this->disk_space();
		$account      = $this->account_free_bytes();
		$required     = (int) max( 256 * 1024 * 1024, ( $package_size * 3 ) + ( 128 * 1024 * 1024 ) );

		if ( null === $account && 'unknown' === $space['status'] ) {
			return array(
				'ok'        => true,
				'free'      => 0,
				'required'  => $required,
				'source'    => __( 'espacio no consultable', 'ariadne-backup-restore' ),
				'message'   => __( 'No se pudo consultar el espacio libre. Declara la cuota real en Ajustes para que el aviso sea fiable.', 'ariadne-backup-restore' ),
				'severity'  => 'info',
			);
		}

		$free   = null === $account ? (int) $space['free'] : $account;
		$source = null === $account
			? __( 'volumen del servidor (declara tu cuota en Ajustes)', 'ariadne-backup-restore' )
			: __( 'cuota real de la cuenta', 'ariadne-backup-restore' );
		$ok     = $free >= $required;

		if ( $ok ) {
			$message = sprintf(
				/* translators: 1: source, 2: free space, 3: required space, 4: package size */
				__( 'Espacio suficiente en la %1$s: %2$s libres; la restauración necesita unos %3$s (paquete de %4$s).', 'ariadne-backup-restore' ),
				$source,
				$this->format_bytes( $free ),
				$this->format_bytes( $required ),
				$this->format_bytes( $package_size )
			);
			$severity = 'ok';
		} else {
			$message = sprintf(
				/* translators: 1: source, 2: free space, 3: required space, 4: package size */
				__( 'Aviso de espacio en la %1$s: solo hay %2$s libres y la restauración puede necesitar %3$s (paquete de %4$s). Puedes continuar, pero libera espacio si es posible.', 'ariadne-backup-restore' ),
				$source,
				$this->format_bytes( $free ),
				$this->format_bytes( $required ),
				$this->format_bytes( $package_size )
			);
			$severity = 'warning';
		}

		return array(
			'ok'       => $ok,
			'free'     => $free,
			'required' => $required,
			'source'   => $source,
			'message'  => $message,
			'severity' => $severity,
		);
	}

	/**
	 * @param int $bytes
	 * @return string
	 */
	public function format_bytes( $bytes ) {
		$bytes = (float) $bytes;
		if ( $bytes >= 1024 * 1024 * 1024 ) {
			return sprintf( '%1$.1f GB', $bytes / ( 1024 * 1024 * 1024 ) );
		}
		if ( $bytes >= 1024 * 1024 ) {
			return sprintf( '%1$.0f MB', $bytes / ( 1024 * 1024 ) );
		}
		if ( $bytes >= 1024 ) {
			return sprintf( '%1$.0f KB', $bytes / 1024 );
		}
		return sprintf( '%1$d B', (int) $bytes );
	}

	/**
	 * @param string $dir
	 * @return int
	 */
	private function dir_size( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$size = 0;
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
	 * @param string $value
	 * @return int
	 */
	public function to_bytes( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		$unit = strtolower( substr( $value, -1 ) );
		$number = (float) $value;
		switch ( $unit ) {
			case 'g':
				return (int) ( $number * 1024 * 1024 * 1024 );
			case 'm':
				return (int) ( $number * 1024 * 1024 );
			case 'k':
				return (int) ( $number * 1024 );
			default:
				return (int) $number;
		}
	}
}
