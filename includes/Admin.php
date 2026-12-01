<?php

namespace Ariadne\BackupRestore;

/**
 * Pantallas del backend. Ninguna acción se invoca por URL pública.
 */
final class Admin {

	use Singleton;

	public function header( $title, $description = '' ) {
		echo '<div class="wrap ariadne-wrap">';
		echo '<div class="ariadne-brand">';
		echo '<img src="' . esc_url( ARIADNE_URL . 'assets/ariadne-logo.svg' ) . '" alt="' . esc_attr__( 'Ariadne Backup & Restore', 'ariadne-backup-restore' ) . '" width="240" height="54">';
		echo '</div>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		if ( '' !== $description ) {
			echo '<p class="ariadne-lead">' . esc_html( $description ) . '</p>';
		}
		echo '<p class="description ariadne-current-site">';
		echo esc_html__( 'Sitio donde estás trabajando:', 'ariadne-backup-restore' ) . ' <code>' . esc_html( home_url() ) . '</code>';
		if ( untrailingslashit( home_url() ) !== untrailingslashit( site_url() ) ) {
			echo ' · siteurl: <code>' . esc_html( site_url() ) . '</code> ';
			echo '<span class="ariadne-check-bad">' . esc_html__( 'home y siteurl difieren; revisa los pares de reescritura.', 'ariadne-backup-restore' ) . '</span>';
		}
		echo '</p>';
		echo '<hr class="wp-header-end">';
	}

	public function footer() {
		echo '</div>';
	}

	/**
	 * Deja claro en qué dirección se está trabajando. El plugin no asume
	 * ningún dominio: el sitio cargado es origen al exportar y destino al
	 * restaurar.
	 *
	 * @param string $from
	 * @param string $to
	 * @param string $action
	 * @return void
	 */
	private function direction( $from, $to, $action ) {
		echo '<div class="ariadne-card ariadne-direction">';
		echo '<strong>' . esc_html__( 'Dirección de esta operación:', 'ariadne-backup-restore' ) . '</strong> ';
		echo '<code>' . esc_html( $from ) . '</code> <span aria-hidden="true">→</span> <code>' . esc_html( $to ) . '</code>';
		echo '<p class="description">';
		if ( 'export' === $action ) {
			echo esc_html__( 'Este sitio se guarda en un único .wpbk. No elijas destino aquí: al restaurar se detectará la URL de origen y se propondrá la del sitio de destino.', 'ariadne-backup-restore' );
		} else {
			echo esc_html__( 'Restauras en este sitio. El .wpbk puede venir de producción o de localhost; solo cambia la URL de destino.', 'ariadne-backup-restore' );
		}
		echo '</p></div>';
	}

	/**
	 * Variables del sistema visibles por defecto, con la recomendación de
	 * cPanel para subir un único archivo.
	 *
	 * @return void
	 */
	private function system_info() {
		$info = SystemInfo::instance();
		$assessment = $info->assess();
		$rows = array_merge(
			$assessment,
			array(
				'volume_space'  => $info->space_assessment(),
				'account_space' => $info->account_space_assessment(),
			)
		);
		$alerts = array();
		foreach ( $rows as $key => $row ) {
			if ( ! empty( $row['informational'] ) || ! empty( $row['ok'] ) ) {
				continue;
			}
			$alerts[] = sprintf( '%s: %s (mínimo %s)', $row['label'], $row['actual'], $row['min'] );
		}

		echo '<div class="ariadne-card ariadne-config">';
		echo '<h2>' . esc_html__( 'Configuración de PHP (php.ini)', 'ariadne-backup-restore' ) . '</h2>';

		if ( ! empty( $alerts ) ) {
			echo '<div class="ariadne-alert ariadne-alert-error"><strong>' . esc_html__( 'Valores por debajo de lo recomendado:', 'ariadne-backup-restore' ) . '</strong>';
			echo '<ul>';
			foreach ( $alerts as $alert ) {
				echo '<li>' . esc_html( $alert ) . '</li>';
			}
			echo '</ul>';
			echo '<p>' . esc_html__( 'Sin estos valores, la subida de un único .wpbk puede fallar. Ajusta cPanel o aplica el archivo .user.ini más abajo.', 'ariadne-backup-restore' ) . '</p>';
			echo '</div>';
		} else {
			echo '<div class="ariadne-alert ariadne-alert-ok">' . esc_html__( 'Los valores de PHP cumplen el mínimo recomendado para importar un .wpbk.', 'ariadne-backup-restore' ) . '</div>';
		}

		echo '<table class="widefat striped ariadne-info-table">';
		echo '<thead><tr><th>' . esc_html__( 'Variable', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Valor actual', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Mínimo recomendado', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Estado', 'ariadne-backup-restore' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<th>' . esc_html( $row['label'] ) . '</th>';
			echo '<td><code>' . esc_html( $row['actual'] ) . '</code></td>';
			echo '<td><code>' . esc_html( $row['min'] ) . '</code></td>';
			if ( ! empty( $row['informational'] ) ) {
				echo '<td><span class="ariadne-neutral">' . esc_html__( 'Informativo', 'ariadne-backup-restore' ) . '</span></td>';
			} else {
				echo '<td>' . ( ! empty( $row['ok'] ) ? '<span class="ariadne-ok">' . esc_html__( 'Correcto', 'ariadne-backup-restore' ) . '</span>' : '<span class="ariadne-bad">' . esc_html__( 'BAJO', 'ariadne-backup-restore' ) . '</span>' ) . '</td>';
			}
			echo '</tr>';
		}
		$values = $info->values();
		foreach ( array( 'php_version' => __( 'Versión de PHP', 'ariadne-backup-restore' ), 'zip_extension' => __( 'Extensión ZIP', 'ariadne-backup-restore' ), 'private_dir' => __( 'Directorio privado', 'ariadne-backup-restore' ), 'private_writable' => __( 'Directorio escribible', 'ariadne-backup-restore' ) ) as $key => $label ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td colspan="3"><code>' . esc_html( (string) $values[ $key ] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';

		echo '<p class="description">' . esc_html( sprintf( __( 'SAPI de PHP: %s', 'ariadne-backup-restore' ), $info->sapi() ) ) . '</p>';

		echo '<details class="ariadne-advanced"><summary>' . esc_html__( 'Ver valores recomendados y aplicar la configuración', 'ariadne-backup-restore' ) . '</summary>';

		echo '<table class="widefat striped ariadne-info-table">';
		echo '<thead><tr><th>' . esc_html__( 'Perfil', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'upload_max_filesize', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'post_max_size', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'memory_limit', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'max_execution_time', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'max_input_time', 'ariadne-backup-restore' ) . '</th></tr></thead><tbody>';
		foreach ( $info->recommended() as $profile => $row ) {
			echo '<tr><th>' . esc_html( $info->profiles()[ $profile ] ?? $profile ) . '</th>';
			echo '<td><code>' . esc_html( $row['upload_max_filesize'] ) . '</code></td>';
			echo '<td><code>' . esc_html( $row['post_max_size'] ) . '</code></td>';
			echo '<td><code>' . esc_html( $row['memory_limit'] ) . '</code></td>';
			echo '<td><code>' . esc_html( $row['max_execution_time'] ) . '</code></td>';
			echo '<td><code>' . esc_html( $row['max_input_time'] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';

		echo '<label for="ariadne-ini-profile">' . esc_html__( 'Perfil a aplicar', 'ariadne-backup-restore' ) . '</label>';
		echo '<select id="ariadne-ini-profile">';
		foreach ( $info->profiles() as $profile => $label ) {
			echo '<option value="' . esc_attr( $profile ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label for="ariadne-ini-preview">' . esc_html__( 'Contenido de .user.ini', 'ariadne-backup-restore' ) . '</label>';
		echo '<textarea id="ariadne-ini-preview" rows="9" readonly></textarea>';

		echo '<p class="submit">';
		echo '<button type="button" id="ariadne-btn-copy-ini" class="button">' . esc_html__( 'Copiar valores', 'ariadne-backup-restore' ) . '</button> ';
		// Fallback PHP: si el JS no carga, el enlace sigue descargando desde
		// admin-post.php en vez de recargar esta misma página.
		$ini_url = add_query_arg(
			array(
				'action'  => 'ariadne_download_user_ini',
				'profile' => 'sitio_pequeno',
				'nonce'   => wp_create_nonce( 'ariadne_config' ),
			),
			admin_url( 'admin-post.php' )
		);
		echo '<a id="ariadne-link-ini" class="button" href="' . esc_url( $ini_url ) . '">' . esc_html__( 'Descargar .user.ini', 'ariadne-backup-restore' ) . '</a> ';
		if ( $info->supports_user_ini() ) {
			echo '<button type="button" id="ariadne-btn-apply-ini" class="button button-primary">' . esc_html__( 'Aplicar .user.ini en la raíz', 'ariadne-backup-restore' ) . '</button>';
		}
		echo '</p>';
		if ( ! $info->supports_user_ini() ) {
			echo '<p class="ariadne-warning">' . esc_html__( 'Este servidor no usa PHP-FPM ni CGI: .user.ini no tiene efecto. Usa el botón Descargar y sube el archivo desde cPanel, o edita las opciones de PHP directamente.', 'ariadne-backup-restore' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Al aplicar se guarda una copia del .user.ini anterior en el directorio privado. Los cambios pueden tardar hasta 5 minutos en reflejarse.', 'ariadne-backup-restore' ) . '</p>';
		}
		echo '<p id="ariadne-config-message" class="ariadne-config-message" aria-live="polite"></p>';
		echo '</details>';
		echo '</div>';
	}

	private function progress( $id ) {
		echo '<div id="' . esc_attr( $id ) . '" class="ariadne-progress"><div></div></div>';
		echo '<p id="' . esc_attr( $id ) . '-text" class="ariadne-progress-text" aria-live="polite"></p>';
	}

	public function render_dashboard() {
		$this->header( __( 'Backup y Restaurar', 'ariadne-backup-restore' ), __( 'Paquete único, prefijo refactorizable y rollback.', 'ariadne-backup-restore' ) );
		$this->system_info();

		echo '<div class="ariadne-grid">';
		echo '<div class="ariadne-card"><h2>' . esc_html__( '1. Crear backup', 'ariadne-backup-restore' ) . '</h2>';
		echo '<p>' . esc_html__( 'Genera un .wpbk con la base de datos y los archivos que elijas. No necesitas indicar el destino.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="submit"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=ariadne-export' ) ) . '">' . esc_html__( 'Crear backup', 'ariadne-backup-restore' ) . '</a></p>';
		echo '</div>';

		echo '<div class="ariadne-card"><h2>' . esc_html__( '2. Restaurar backup', 'ariadne-backup-restore' ) . '</h2>';
		echo '<p>' . esc_html__( 'Sube un .wpbk aquí. Ariadne detecta su origen, propone la URL de este sitio y permite revertir.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="submit"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=ariadne-restore' ) ) . '">' . esc_html__( 'Restaurar backup', 'ariadne-backup-restore' ) . '</a></p>';
		echo '</div>';

		echo '<div class="ariadne-card"><h2>' . esc_html__( 'Estado del plugin', 'ariadne-backup-restore' ) . '</h2>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'Versión:', 'ariadne-backup-restore' ) . ' ' . esc_html( ARIADNE_VERSION ) . '</li>';
		echo '<li>' . esc_html__( 'Formato de paquete:', 'ariadne-backup-restore' ) . ' ' . esc_html( ARIADNE_FORMAT_VERSION ) . '</li>';
		echo '<li>' . esc_html__( 'Almacenamiento privado:', 'ariadne-backup-restore' ) . ' <code>' . esc_html( ariadne_plugin()->private_dir() ) . '</code></li>';
		echo '<li>' . esc_html__( 'Este sitio:', 'ariadne-backup-restore' ) . ' <code>' . esc_html( home_url() ) . '</code></li>';
		echo '</ul></div>';

		echo '<div class="ariadne-card"><h2>' . esc_html__( 'Qué cubre', 'ariadne-backup-restore' ) . '</h2>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'Producción → localhost y localhost → producción.', 'ariadne-backup-restore' ) . '</li>';
		echo '<li>' . esc_html__( 'Dominio → otro dominio y localhost → otra carpeta.', 'ariadne-backup-restore' ) . '</li>';
		echo '<li>' . esc_html__( 'Un solo archivo, sin fragmentos y con SHA-256.', 'ariadne-backup-restore' ) . '</li>';
		echo '</ul></div>';
		echo '</div>';

		$this->footer();
	}

	public function render_export() {
		$this->header( __( 'Exportar', 'ariadne-backup-restore' ), __( 'Genera un archivo .wpbk con la base de datos y los archivos seleccionados.', 'ariadne-backup-restore' ) );
		$this->system_info();
		$this->direction( home_url(), '<' . __( 'archivo .wpbk', 'ariadne-backup-restore' ) . '>', 'export' );

		$check = SystemInfo::instance()->export_space_check();
		$space_class = ! empty( $check['ok'] ) ? 'ariadne-alert-ok' : 'ariadne-alert-error';
		echo '<div class="ariadne-alert ' . esc_attr( $space_class ) . '"><strong>' . esc_html__( 'Comprobación de espacio:', 'ariadne-backup-restore' ) . '</strong> ';
		echo esc_html( $check['message'] );
		echo '<p class="description">' . esc_html__( 'El espacio del volumen del servidor es solo informativo. Ariadne usa la cuota real que indiques en Ajustes → Espacio libre real de la cuenta.', 'ariadne-backup-restore' ) . '</p></div>';

		$packages = PackageBuilder::instance()->packages();
		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( 'Paquetes guardados en el servidor', 'ariadne-backup-restore' ) . '</h2>';
		if ( empty( $packages ) ) {
			echo '<p class="description">' . esc_html__( 'Todavía no hay paquetes. El primero se guardará como archivo diario; el anterior pasará a .bak.', 'ariadne-backup-restore' ) . '</p>';
		} else {
			echo '<table class="widefat striped ariadne-package-table">';
			echo '<thead><tr><th>' . esc_html__( 'Archivo', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Fecha y hora', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Tamaño', 'ariadne-backup-restore' ) . '</th><th>' . esc_html__( 'Ranura', 'ariadne-backup-restore' ) . '</th></tr></thead><tbody>';
			foreach ( $packages as $package ) {
				$label = 'current' === $package['slot'] ? __( 'Vigente', 'ariadne-backup-restore' ) : __( 'Retención .bak', 'ariadne-backup-restore' );
				echo '<tr>';
				echo '<td><code>' . esc_html( $package['filename'] ) . '</code></td>';
				echo '<td>' . esc_html( $package['created_at_display'] ) . '</td>';
				echo '<td>' . esc_html( SystemInfo::instance()->format_bytes( $package['size'] ) ) . '</td>';
				echo '<td><span class="ariadne-slot ariadne-slot-' . esc_attr( $package['slot'] ) . '">' . esc_html( $label ) . '</span></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="submit"><button type="button" id="ariadne-btn-cleanup-exports" class="button button-link-delete">' . esc_html__( 'Limpiar exportaciones', 'ariadne-backup-restore' ) . '</button></p>';
		echo '<p id="ariadne-cleanup-exports-message" class="ariadne-cleanup-message" aria-live="polite"></p>';
		echo '</div>';

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();

		echo '<form id="ariadne-export-form" class="ariadne-card">';
		echo '<h2>' . esc_html__( 'Plugins incluidos', 'ariadne-backup-restore' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Elige qué plugins viajan en el paquete. La importación incluye todo lo que haya aquí dentro.', 'ariadne-backup-restore' ) . '</p>';
		echo '<div class="ariadne-plugin-list">';
		foreach ( $plugins as $file => $data ) {
			$slug = dirname( $file );
			if ( '.' === $slug ) {
				$slug = basename( $file, '.php' );
			}
			$active = is_plugin_active( $file ) ? ' — ' . __( 'activo', 'ariadne-backup-restore' ) : '';
			echo '<label><input type="checkbox" name="plugins[]" value="' . esc_attr( $slug ) . '" checked> '
				. esc_html( $data['Name'] ) . esc_html( $active ) . '</label>';
		}
		echo '</div>';

		echo '<details class="ariadne-advanced"><summary>' . esc_html__( 'Opciones avanzadas (prefijo, tablas, temas y uploads)', 'ariadne-backup-restore' ) . '</summary>';

		echo '<h2>' . esc_html__( 'Alcance', 'ariadne-backup-restore' ) . '</h2>';
		echo '<label><input type="checkbox" name="include_db" value="1" checked> ' . esc_html__( 'Base de datos', 'ariadne-backup-restore' ) . '</label> ';
		echo '<label><input type="checkbox" name="include_themes" value="1" checked> ' . esc_html__( 'Temas', 'ariadne-backup-restore' ) . '</label> ';
		echo '<label><input type="checkbox" name="include_mu_plugins" value="1" checked> ' . esc_html__( 'MU plugins', 'ariadne-backup-restore' ) . '</label> ';
		echo '<label><input type="checkbox" name="include_uploads" value="1" checked> ' . esc_html__( 'Uploads', 'ariadne-backup-restore' ) . '</label>';

		echo '<p class="description">' . esc_html__( 'Las URLs se reescriben al restaurar, no aquí. Así el mismo paquete sirve para producción, localhost u otro dominio.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Exclusión automática (0.1.7): solo se omite un archivo si tiene 100 MB o más Y es un paquete comprimido (.wpress, .zip, .rar, .tar.gz, .7z, .wpbk…). Un archivo grande que no sea comprimido viaja; un ZIP pequeño también. Cachés, logs, backups y volcados .sql sueltos se excluyen por categoría.', 'ariadne-backup-restore' ) . '</p>';

		echo '<label for="ariadne-prefix-mode">' . esc_html__( 'Prefijo en el archivo', 'ariadne-backup-restore' ) . '</label>';
		echo '<select id="ariadne-prefix-mode" name="prefix_mode">';
		echo '<option value="auto">' . esc_html__( 'Neutro __BKPREFIX__ (recomendado)', 'ariadne-backup-restore' ) . '</option>';
		echo '<option value="keep">' . esc_html__( 'Conservar el prefijo de origen', 'ariadne-backup-restore' ) . '</option>';
		echo '</select>';

		echo '<label for="ariadne-excluded-tables">' . esc_html__( 'Tablas a excluir, una por línea', 'ariadne-backup-restore' ) . '</label>';
		echo '<textarea id="ariadne-excluded-tables" name="excluded_tables" rows="3" placeholder="wp_logs&#10;wp_sessions"></textarea>';
		echo '</details>';

		echo '<p class="description">' . esc_html__( 'Se guarda un paquete por día en el directorio privado. Si ya existe el de hoy, se conserva el anterior como .bak y se sobrescribe el vigente.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="submit"><button type="submit" id="ariadne-btn-export" class="button button-primary">' . esc_html__( 'Generar paquete .wpbk', 'ariadne-backup-restore' ) . '</button></p>';
		$this->progress( 'ariadne-export-progress' );
		echo '</form>';

		echo '<div id="ariadne-export-result" class="ariadne-card" hidden></div>';
		echo '<pre id="ariadne-log" class="ariadne-log"></pre>';

		$this->footer();
	}

	public function render_restore() {
		global $wpdb;

		$this->header( __( 'Restaurar', 'ariadne-backup-restore' ), __( 'Todo se ejecuta desde aquí; no hay scripts públicos.', 'ariadne-backup-restore' ) );
		$this->system_info();
		$this->direction( '<' . __( 'archivo .wpbk', 'ariadne-backup-restore' ) . '>', home_url(), 'restore' );

		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( '1. Archivo .wpbk', 'ariadne-backup-restore' ) . '</h2>';
		echo '<input type="file" id="ariadne-file" accept=".wpbk">';
		echo '<input type="hidden" id="ariadne-operation" value="">';
		echo '<input type="hidden" id="ariadne-operation-token" value="">';
		// «Iniciar» exige que «Analizar archivo» haya validado y calculado pares.
		echo '<input type="hidden" id="ariadne-preflight-ok" value="">';
		$this->progress( 'ariadne-upload-progress' );
		echo '<details class="ariadne-advanced" id="ariadne-existing-wrap" open>';
		echo '<summary>' . esc_html__( 'Paquetes ya presentes en el servidor', 'ariadne-backup-restore' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Si el .wpbk ya fue subido o generado aquí, selecciónalo en vez de volver a transferirlo. El icono muestra el resultado de la verificación SHA-256 solo si se hizo antes; por defecto no se calcula.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="description" id="ariadne-packages-message"></p>';
		echo '<div id="ariadne-existing-packages"><p class="description">' . esc_html__( 'Buscando paquetes…', 'ariadne-backup-restore' ) . '</p></div>';
		echo '</details>';
		echo '</div>';

		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( '2. Origen y destino', 'ariadne-backup-restore' ) . '</h2>';
		echo '<p class="ariadne-direction-summary"><strong>' . esc_html__( 'URL declarada en el paquete:', 'ariadne-backup-restore' ) . '</strong> <code id="ariadne-source-url">' . esc_html__( 'Se detectará al analizar el archivo', 'ariadne-backup-restore' ) . '</code><br>';
		$destination = esc_html( home_url() );
		if ( untrailingslashit( home_url() ) !== untrailingslashit( site_url() ) ) {
			$destination .= ' · siteurl: ' . esc_html( site_url() );
		}
		echo '<strong>' . esc_html__( 'Destino (este sitio):', 'ariadne-backup-restore' ) . '</strong> <code id="ariadne-destination-url">' . $destination . '</code></p>';
		echo '<p id="ariadne-package-date"><strong>' . esc_html__( 'Fecha del paquete:', 'ariadne-backup-restore' ) . '</strong> ' . esc_html__( 'Se mostrará al analizar el archivo', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Igual para producción → localhost, localhost → producción, dominio → dominio o localhost → otra carpeta.', 'ariadne-backup-restore' ) . '</p>';
		echo '<label><input type="checkbox" id="ariadne-rewrite" checked> ' . esc_html__( 'Reescribir URLs automáticamente al restaurar', 'ariadne-backup-restore' ) . '</label>';
		echo '<details class="ariadne-advanced"><summary>' . esc_html__( 'Ajustar pares de URLs manualmente', 'ariadne-backup-restore' ) . '</summary>';
		echo '<label for="ariadne-url-pairs">' . esc_html__( 'origen|destino, uno por línea', 'ariadne-backup-restore' ) . '</label>';
		echo '<textarea id="ariadne-url-pairs" rows="3"></textarea>';
		echo '</details>';
		$log_url = add_query_arg(
			array(
				'action' => 'ariadne_download_log',
				'id'     => '',
				'nonce'  => wp_create_nonce( 'ariadne_download' ),
			),
			admin_url( 'admin-post.php' )
		);
		echo '<p class="ariadne-log-link"><a id="ariadne-link-log" class="button disabled" href="' . esc_url( $log_url ) . '">' . esc_html__( 'Descargar log', 'ariadne-backup-restore' ) . '</a></p>';
		echo '</div>';

		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( '3. Opciones de restauración', 'ariadne-backup-restore' ) . '</h2>';

		echo '<label for="ariadne-prefix-target">' . esc_html__( 'Prefijo destino', 'ariadne-backup-restore' ) . '</label>';
		echo '<input type="text" id="ariadne-prefix-target" value="' . esc_attr( $wpdb->prefix ) . '">';
		echo '<p class="description">' . esc_html( sprintf( __( 'wp-config.php usa ahora: %s', 'ariadne-backup-restore' ), $wpdb->prefix ) ) . '</p>';
		echo '<label><input type="checkbox" id="ariadne-sync-config" checked> ' . esc_html__( 'Actualizar wp-config.php automáticamente si el prefijo cambia', 'ariadne-backup-restore' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Si el prefijo elegido no coincide con el de wp-config.php, Ariadne reescribe $table_prefix y guarda una copia del archivo original en el directorio privado. «Revertir» devuelve tanto las tablas como wp-config.php.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p id="ariadne-prefix-warning" class="ariadne-warning" hidden></p>';

		echo '<label for="ariadne-user-strategy">' . esc_html__( 'Usuarios', 'ariadne-backup-restore' ) . '</label>';
		echo '<select id="ariadne-user-strategy">';
		echo '<option value="replace">' . esc_html__( 'Reemplazar usuarios del backup (por defecto)', 'ariadne-backup-restore' ) . '</option>';
		echo '<option value="keep">' . esc_html__( 'Mantener usuarios actuales y reasignar autores', 'ariadne-backup-restore' ) . '</option>';
		echo '</select>';
		echo '<p class="description">' . esc_html__( '«Reemplazar» trae los hashes de contraseña del backup: las sesiones abiertas se cierran y la contraseña anterior puede dejar de servir. «Mantener» conserva las contraseñas actuales de los usuarios con el mismo login. Ariadne nunca guarda contraseñas en texto plano. Si cambiaron las claves de autenticación de wp-config.php, hay que volver a iniciar sesión; «Recordarme» solo alarga la cookie, no guarda la contraseña.', 'ariadne-backup-restore' ) . '</p>';

		echo '<details class="ariadne-advanced"><summary>' . esc_html__( 'Opciones avanzadas', 'ariadne-backup-restore' ) . '</summary>';
		echo '<label for="ariadne-default-author">' . esc_html__( 'Autor por defecto si no hay coincidencia', 'ariadne-backup-restore' ) . '</label>';
		echo '<select id="ariadne-default-author">';
		$users = get_users(
			array(
				'role'   => 'administrator',
				'number' => 20,
				'fields' => array( 'ID', 'display_name' ),
			)
		);
		foreach ( $users as $user ) {
			echo '<option value="' . esc_attr( $user->ID ) . '">' . esc_html( $user->display_name ) . '</option>';
		}
		echo '</select>';
		echo '<label><input type="checkbox" id="ariadne-preserve" checked> ' . esc_html__( 'Conservar tablas anteriores como *_old_*', 'ariadne-backup-restore' ) . '</label>';
		echo '<label><input type="checkbox" id="ariadne-dry-run"> ' . esc_html__( 'Modo simulación (no escribe)', 'ariadne-backup-restore' ) . '</label>';
		echo '</details>';

		echo '<label><input type="checkbox" id="ariadne-verify-integrity"> ' . esc_html__( 'Verificación SHA-256 completa (opcional)', 'ariadne-backup-restore' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Desactivada por defecto: en hosting compartido recorrer todo el paquete consume muchos recursos. Si se activa y falla, Ariadne avisa pero no bloquea la restauración. La longitud del archivo y el espacio libre se comprueban siempre, también sin bloquear.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p id="ariadne-preflight-warnings" class="ariadne-warning" hidden></p>';

		echo '<p class="submit">';
		echo '<button type="button" id="ariadne-btn-preflight" class="button">' . esc_html__( 'Analizar archivo', 'ariadne-backup-restore' ) . '</button> ';
		echo '<button type="button" id="ariadne-btn-start" class="button button-primary">' . esc_html__( 'Iniciar restauración', 'ariadne-backup-restore' ) . '</button> ';
		echo '<button type="button" id="ariadne-btn-resume" class="button">' . esc_html__( 'Reanudar', 'ariadne-backup-restore' ) . '</button> ';
		echo '<button type="button" id="ariadne-btn-rollback" class="button">' . esc_html__( 'Revertir', 'ariadne-backup-restore' ) . '</button> ';
		echo '<button type="button" id="ariadne-btn-cleanup" class="button button-link-delete">' . esc_html__( 'Limpiar', 'ariadne-backup-restore' ) . '</button>';
		echo '</p>';
		echo '</div>';

		echo '<div class="ariadne-card"><h2>' . esc_html__( 'Progreso', 'ariadne-backup-restore' ) . '</h2>';
		$this->progress( 'ariadne-restore-status' );
		echo '<pre id="ariadne-restore-log" class="ariadne-log"></pre></div>';

		$this->footer();
	}

	public function render_tools() {
		global $wpdb;

		$this->header( __( 'Herramientas', 'ariadne-backup-restore' ), __( 'Refactorización de prefijo y verificación de paquetes.', 'ariadne-backup-restore' ) );
		$this->system_info();

		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( 'Refactorizar prefijo', 'ariadne-backup-restore' ) . '</h2>';
		echo '<label for="ariadne-old-prefix">' . esc_html__( 'Prefijo actual', 'ariadne-backup-restore' ) . '</label>';
		echo '<input type="text" id="ariadne-old-prefix" value="' . esc_attr( $wpdb->prefix ) . '">';
		echo '<label for="ariadne-new-prefix">' . esc_html__( 'Prefijo nuevo', 'ariadne-backup-restore' ) . '</label>';
		echo '<input type="text" id="ariadne-new-prefix" value="">';
		echo '<p class="submit">';
		echo '<button type="button" id="ariadne-btn-prefix-preview" class="button">' . esc_html__( 'Vista previa', 'ariadne-backup-restore' ) . '</button> ';
		echo '<button type="button" id="ariadne-btn-prefix-run" class="button button-primary">' . esc_html__( 'Ejecutar con auto-backup', 'ariadne-backup-restore' ) . '</button>';
		echo '</p>';
		echo '<pre id="ariadne-prefix-result" class="ariadne-log"></pre>';
		echo '</div>';

		$this->footer();
	}

	public function render_settings() {
		if ( 'POST' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) && isset( $_POST['ariadne_account_free_gb'] ) ) {
			check_admin_referer( 'ariadne_account_space' );
			if ( ! current_user_can( 'bk_manage_backups' ) ) {
				wp_die( esc_html__( 'Permisos insuficientes.', 'ariadne-backup-restore' ) );
			}

			$raw = trim( sanitize_text_field( wp_unslash( $_POST['ariadne_account_free_gb'] ) ) );
			$raw = str_replace( ',', '.', $raw );
			if ( '' === $raw ) {
				delete_option( SystemInfo::ACCOUNT_FREE_OPTION );
				$result = 'removed';
			} elseif ( is_numeric( $raw ) && (float) $raw >= 0 ) {
				update_option( SystemInfo::ACCOUNT_FREE_OPTION, (string) (float) $raw );
				$result = 'saved';
			} else {
				$result = 'error';
			}

			// Post-Redirect-Get: recargar la página no vuelve a enviar el form.
			wp_safe_redirect(
				add_query_arg(
					'ariadne_notice',
					$result,
					admin_url( 'admin.php?page=ariadne-settings' )
				)
			);
			exit;
		}

		$result       = sanitize_key( (string) ( $_GET['ariadne_notice'] ?? '' ) );
		$messages     = array(
			'removed' => __( 'Se quitó el valor de la cuota; Ariadne volverá a usar el volumen del servidor como referencia informativa.', 'ariadne-backup-restore' ),
			'saved'   => __( 'Espacio real de la cuenta guardado.', 'ariadne-backup-restore' ),
			'error'   => __( 'Escribe un número de GB válido, por ejemplo 5 o 2,5. Déjalo vacío para quitar el valor.', 'ariadne-backup-restore' ),
		);
		$notice       = $messages[ $result ] ?? '';
		$notice_error = 'error' === $result;

		$this->header( __( 'Ajustes', 'ariadne-backup-restore' ), __( 'Parámetros operativos y límites del servidor.', 'ariadne-backup-restore' ) );

		if ( '' !== $notice ) {
			echo '<div class="ariadne-alert ' . ( $notice_error ? 'ariadne-alert-error' : 'ariadne-alert-ok' ) . '">' . esc_html( $notice ) . '</div>';
		}

		$this->system_info();
		$space = SystemInfo::instance()->disk_space();

		echo '<div class="ariadne-card">';
		echo '<h2>' . esc_html__( 'Espacio real de la cuenta', 'ariadne-backup-restore' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'ariadne_account_space' );
		echo '<label for="ariadne-account-free-gb">' . esc_html__( 'Espacio libre real de la cuenta (GB)', 'ariadne-backup-restore' ) . '</label>';
		echo '<input type="number" id="ariadne-account-free-gb" name="ariadne_account_free_gb" min="0" step="0.1" value="' . esc_attr( (string) get_option( SystemInfo::ACCOUNT_FREE_OPTION, '' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Copia el valor de cPanel → Uso de disco. En hosting compartido PHP ve el volumen completo, no tu cuota; Ariadne usa este campo para avisar y para comprobar antes de exportar o subir un .wpbk.', 'ariadne-backup-restore' ) . '</p>';
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Guardar espacio de la cuenta', 'ariadne-backup-restore' ) . '</button></p>';
		echo '</form></div>';

		echo '<div class="ariadne-card">';
		echo '<table class="widefat striped">';
		echo '<tbody>';
		$rows = array(
			__( 'Tamaño de bloque SQL', 'ariadne-backup-restore' ) => '2 MB',
			__( 'Tamaño de INSERT', 'ariadne-backup-restore' ) => '20 filas',
			__( 'Subida de archivos', 'ariadne-backup-restore' ) => __( 'Un solo archivo, sin fragmentos', 'ariadne-backup-restore' ),
			__( 'Almacenamiento', 'ariadne-backup-restore' ) => ariadne_plugin()->private_dir(),
			__( 'Paquete diario', 'ariadne-backup-restore' ) => __( 'backups/<slug>-YYYY-MM-DD.wpbk (se sobrescribe el de hoy)', 'ariadne-backup-restore' ),
			__( 'Retención', 'ariadne-backup-restore' ) => __( 'Un paquete anterior como .wpbk.bak', 'ariadne-backup-restore' ),
			__( 'Espacio libre real de la cuenta', 'ariadne-backup-restore' ) => SystemInfo::instance()->account_free_display(),
			__( 'Espacio del volumen (informativo)', 'ariadne-backup-restore' ) => sprintf( '%1$s de %2$s (%3$s%%)', SystemInfo::instance()->format_bytes( $space['free'] ), SystemInfo::instance()->format_bytes( $space['total'] ), $space['percent'] ),
			__( 'Cifrado', 'ariadne-backup-restore' ) => __( 'Desactivado (solo integridad SHA-256)', 'ariadne-backup-restore' ),
			__( 'FTP', 'ariadne-backup-restore' ) => __( 'No activo en v1', 'ariadne-backup-restore' ),
			__( 'Mezcla de usuarios', 'ariadne-backup-restore' ) => __( 'Fuera de alcance en v1', 'ariadne-backup-restore' ),
			__( 'SVG existentes', 'ariadne-backup-restore' ) => __( 'Solo visualización; sin subida ni saneamiento', 'ariadne-backup-restore' ),
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><code>' . esc_html( $value ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
		echo '</div>';

		$this->footer();
	}
}
