<?php

namespace Ariadne\BackupRestore;

/**
 * Arranque, activación y hooks globales.
 */
final class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * @var string
	 */
	private $private_dir = '';

	public function init() {
		register_activation_hook( ARIADNE_FILE, array( $this, 'activate' ) );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		Ajax::instance()->register();
		Tools::instance()->register();
		SvgDisplay::instance()->register();

		add_action( 'admin_post_ariadne_download_package', array( Ajax::instance(), 'ariadne_download_package' ) );
		// La URL firmada temporal permite descargar sin cookie de sesión para
		// gestores multi-hilo (FDM, aria2c); la firma y caducidad se validan
		// dentro del propio manejador.
		add_action( 'admin_post_nopriv_ariadne_download_package', array( Ajax::instance(), 'ariadne_download_package' ) );
		add_action( 'admin_post_ariadne_download_user_ini', array( Ajax::instance(), 'ariadne_download_user_ini' ) );
		add_action( 'admin_post_ariadne_download_log', array( Ajax::instance(), 'ariadne_download_log' ) );
	}

	/**
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function activate() {
		$this->ensure_private_dir();

		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( 'bk_manage_backups' ) ) {
			$role->add_cap( 'bk_manage_backups' );
		}
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'ariadne-backup-restore', false, dirname( plugin_basename( ARIADNE_FILE ) ) . '/languages' );
	}

	/**
	 * Directorio privado: nunca dentro de la raíz pública ni accesible por URL.
	 *
	 * @return string
	 */
	public function private_dir() {
		if ( '' === $this->private_dir ) {
			$this->ensure_private_dir();
		}
		return $this->private_dir;
	}

	private function ensure_private_dir() {
		$dir = trailingslashit( WP_CONTENT_DIR ) . 'ariadne-private';

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$htaccess = $dir . '/.htaccess';
		$rules    = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
		if ( ! file_exists( $htaccess ) || false === strpos( (string) @file_get_contents( $htaccess ), 'Require all denied' ) ) {
			file_put_contents( $htaccess, $rules );
		}

		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" );
		}

		foreach ( array( 'uploads', 'state', 'logs', 'packages', 'backups' ) as $subdir ) {
			if ( ! is_dir( $dir . '/' . $subdir ) ) {
				wp_mkdir_p( $dir . '/' . $subdir );
			}
		}

		$this->private_dir = $dir;
	}

	/**
	 * Icono del menú a partir del logo del plugin.
	 *
	 * @return string
	 */
	private function menu_icon() {
		$svg = ARIADNE_DIR . 'assets/ariadne-logo.svg';
		if ( is_readable( $svg ) ) {
			return 'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $svg ) );
		}
		return 'dashicons-database';
	}

	public function register_menu() {
		add_menu_page(
			__( 'Backup y Restaurar', 'ariadne-backup-restore' ),
			__( 'Backup y Restaurar', 'ariadne-backup-restore' ),
			'bk_manage_backups',
			'ariadne-dashboard',
			array( Admin::instance(), 'render_dashboard' ),
			$this->menu_icon(),
			80
		);

		add_submenu_page(
			'ariadne-dashboard',
			__( 'Crear backup', 'ariadne-backup-restore' ),
			__( 'Crear backup', 'ariadne-backup-restore' ),
			'bk_manage_backups',
			'ariadne-export',
			array( Admin::instance(), 'render_export' )
		);

		add_submenu_page(
			'ariadne-dashboard',
			__( 'Restaurar backup', 'ariadne-backup-restore' ),
			__( 'Restaurar backup', 'ariadne-backup-restore' ),
			'bk_manage_backups',
			'ariadne-restore',
			array( Admin::instance(), 'render_restore' )
		);

		add_submenu_page(
			'ariadne-dashboard',
			__( 'Herramientas', 'ariadne-backup-restore' ),
			__( 'Herramientas', 'ariadne-backup-restore' ),
			'bk_manage_backups',
			'ariadne-tools',
			array( Admin::instance(), 'render_tools' )
		);

		add_submenu_page(
			'ariadne-dashboard',
			__( 'Ajustes', 'ariadne-backup-restore' ),
			__( 'Ajustes', 'ariadne-backup-restore' ),
			'bk_manage_backups',
			'ariadne-settings',
			array( Admin::instance(), 'render_settings' )
		);
	}

	/**
	 * La versión del asset cambia cuando cambia el archivo, para que una
	 * actualización del plugin no sirva JS o CSS en caché al operador.
	 *
	 * @param string $relative
	 * @return string
	 */
	private function asset_version( $relative ) {
		$file = ARIADNE_DIR . $relative;
		return ARIADNE_VERSION . '.' . ( is_file( $file ) ? (string) filemtime( $file ) : '0' );
	}

	/**
	 * @param string $hook_suffix
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, 'ariadne' ) ) {
			return;
		}

		wp_enqueue_style( 'ariadne-admin', ARIADNE_URL . 'assets/css/admin.css', array(), $this->asset_version( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'ariadne-admin', ARIADNE_URL . 'assets/js/admin.js', array( 'jquery' ), $this->asset_version( 'assets/js/admin.js' ), true );

		wp_localize_script(
			'ariadne-admin',
			'ARIADNE',
			array(
				'ajaxurl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'ariadne_admin' ),
				'download_nonce' => wp_create_nonce( 'ariadne_download' ),
				'config_nonce'   => wp_create_nonce( 'ariadne_config' ),
				'admin_post'     => admin_url( 'admin-post.php' ),
				'ini_profiles'   => array(
					'sitio_pequeno' => SystemInfo::instance()->user_ini( 'sitio_pequeno' ),
					'sitio_mediano' => SystemInfo::instance()->user_ini( 'sitio_mediano' ),
				),
				'ini_supported'  => SystemInfo::instance()->supports_user_ini(),
				'home_url'       => home_url(),
				'max_upload'     => SystemInfo::instance()->to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				'account_free'   => SystemInfo::instance()->account_free_bytes(),
				'phases'         => StateStore::PHASES,
				'export_phases'  => PackageBuilder::PHASES,
				'i18n'           => array(
					'preparing'  => __( 'Preparando…', 'ariadne-backup-restore' ),
					'exporting'  => __( 'Generando paquete…', 'ariadne-backup-restore' ),
					'uploading'  => __( 'Subiendo archivo único…', 'ariadne-backup-restore' ),
					'verifying'  => __( 'Analizando paquete y comprobando longitud y espacio…', 'ariadne-backup-restore' ),
					'done'       => __( 'Hecho.', 'ariadne-backup-restore' ),
					'error'      => __( 'Error:', 'ariadne-backup-restore' ),
					'http_error' => __( 'Falló la comunicación AJAX', 'ariadne-backup-restore' ),
					'too_big'    => __( 'El archivo supera upload_max_filesize. Ajusta cPanel antes de subirlo.', 'ariadne-backup-restore' ),
					'account_space_short' => __( 'El archivo supera el espacio libre real de la cuenta indicado en Ajustes. Libera espacio antes de subirlo.', 'ariadne-backup-restore' ),
					'download_log' => __( 'Descargar log', 'ariadne-backup-restore' ),
					'download_note' => __( 'Enlace temporal válido 24 h. Admite reanudación y descarga por rangos (varios hilos con FDM, aria2c u otro gestor).', 'ariadne-backup-restore' ),
					'retrying'   => __( 'Reintentando la subida…', 'ariadne-backup-restore' ),
					'source_unknown' => __( 'Se detectará al analizar el archivo', 'ariadne-backup-restore' ),
					'copied'     => __( 'Valores copiados al portapapeles.', 'ariadne-backup-restore' ),
					'apply_confirm' => __( 'Se creará o sobrescribirá .user.ini en la raíz de WordPress. Se guardará una copia del anterior. ¿Continuar?', 'ariadne-backup-restore' ),
					'applied'    => __( '.user.ini aplicado. Puede tardar hasta 5 minutos en tomar efecto.', 'ariadne-backup-restore' ),
					'package_date' => __( 'Fecha del paquete:', 'ariadne-backup-restore' ),
					'package_date_unknown' => __( 'Se mostrará al analizar el archivo', 'ariadne-backup-restore' ),
					'package_saved' => __( 'Guardado en el servidor:', 'ariadne-backup-restore' ),
					'excluded_archives' => __( 'Paquetes comprimidos omitidos por superar 100 MB:', 'ariadne-backup-restore' ),
					'cleanup_exports_confirm' => __( 'Escribe LIMPIAR para borrar stages, temporales, estados huérfanos y retenciones .bak antiguas. El paquete vigente no se borra.', 'ariadne-backup-restore' ),
					'cleanup_exports_error' => __( 'No se pudo limpiar las exportaciones.', 'ariadne-backup-restore' ),
					'prefix_mismatch_sync' => __( 'El prefijo elegido (%1$s) no coincide con wp-config.php (%2$s). Se actualizará automáticamente al iniciar la restauración.', 'ariadne-backup-restore' ),
					'prefix_mismatch_nosync' => __( 'El prefijo elegido (%1$s) no coincide con wp-config.php (%2$s). Activa «Actualizar wp-config.php automáticamente» o cambia el archivo a mano.', 'ariadne-backup-restore' ),
					'upload_first' => __( 'Primero sube el archivo .wpbk y espera a que termine la subida.', 'ariadne-backup-restore' ),
					'no_packages'  => __( 'No hay paquetes .wpbk en el servidor. Sube uno cuando quieras.', 'ariadne-backup-restore' ),
					'use_package'  => __( 'Usar este archivo', 'ariadne-backup-restore' ),
					'detecting'    => __( 'Detectando paquetes en el servidor…', 'ariadne-backup-restore' ),
					'from_uploads' => __( 'subido', 'ariadne-backup-restore' ),
					'from_backups' => __( 'backup diario', 'ariadne-backup-restore' ),
					'from_packages' => __( 'generado', 'ariadne-backup-restore' ),
					'analyze_hint' => __( 'Ahora pulsa «Analizar archivo». La longitud y el espacio se comprueban siempre; el SHA-256 solo si lo activas.', 'ariadne-backup-restore' ),
					'analyze_first' => __( 'Analiza el archivo antes de iniciar la restauración; así se comprueban longitud, espacio, manifiesto y URLs.', 'ariadne-backup-restore' ),
					'source_declared' => __( 'Declarada en el paquete:', 'ariadne-backup-restore' ),
					'checksum_ok'  => __( 'Checksum correcto', 'ariadne-backup-restore' ),
					'checksum_bad' => __( 'Checksum incorrecto', 'ariadne-backup-restore' ),
					'checksum_unchecked' => __( 'SHA-256 no verificado', 'ariadne-backup-restore' ),
					'length_label' => __( 'Longitud del archivo:', 'ariadne-backup-restore' ),
					'fingerprint_label' => __( 'Huella del archivo:', 'ariadne-backup-restore' ),
					'sha_not_calculated' => __( 'SHA-256 no calculado (opcional)', 'ariadne-backup-restore' ),
					'use_bad_confirm' => __( 'El checksum de este paquete no es correcto. Ariadne avisará pero no bloqueará la restauración. ¿Quieres usarlo?', 'ariadne-backup-restore' ),
					'delete_package' => __( 'Borrar este backup', 'ariadne-backup-restore' ),
					'delete_confirm' => __( 'Se borrará permanentemente %s del servidor. ¿Continuar?', 'ariadne-backup-restore' ),
				),
			)
		);
	}
}
