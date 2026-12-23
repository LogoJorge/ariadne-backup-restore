# Contrato interno de Ariadne Backup & Restore

**Este archivo es documentación de desarrollo, no se muestra en el sitio.** Se incluye en el ZIP para que cualquier revisión futura respete las mismas reglas. Si un cambio contradice este documento, corrige el documento y el código en la misma revisión.

## 1. Regla de oro: el plugin nunca decide un dominio

- **Prohibido** escribir `localhost`, `127.0.0.1`, `example.invalid` o cualquier dominio concreto en código, textos de botón, enlaces o mensajes de error. Las únicas apariciones permitidas son explicativas («producción → localhost») en textos de ayuda.
- El sitio donde se ejecuta el plugin **siempre** es el destino de una restauración y el origen de una exportación:
  - Origen/destino de la interfaz: `home_url()`.
  - Enlaces del admin: `admin_url( 'admin.php?page=...' )` y `admin_url( 'admin-post.php' )`.
  - Entradas AJAX: `admin_url( 'admin-ajax.php' )`, expuesto al navegador como `ARIADNE.ajaxurl`.
  - Assets: `ARIADNE_URL` (= `plugin_dir_url()`), nunca una ruta absoluta del servidor.
  - Rutas de trabajo: `WP_CONTENT_DIR . '/ariadne-private'`, nunca una URL.
- **No se guarda `home_url()` en el estado como destino fijo.** El destino se calcula en el momento de restaurar. El manifiesto aporta solo la URL de origen y se propone un par `origen|destino`.
- Cualquier enlace nuevo debe construirse con las funciones anteriores y pasarse por `esc_url()` al imprimirlo. Si aparece un enlace que lleva a otro sitio, la causa es la página donde se cargó el panel o un valor guardado en el manifiesto, **nunca** una constante del plugin.

## 2. Contexto de la pantalla

- Todas las pantallas son de WP-Admin y exigen la capacidad `bk_manage_backups`. No hay `restore.php` ni endpoint público, salvo `wp_ajax_nopriv_ariadne_step`, autorizado solo con el token secreto de la operación.
- La cabecera muestra `home_url()` y, si difiere, `site_url()`; un aviso avisa cuando `home` y `siteurl` no coinciden, porque en ese caso los enlaces del admin (`admin_url`, basado en `siteurl`) y el front (`home_url`) apuntan a sitios distintos. Si el navegador está en `localhost`, los enlaces son de `localhost`: es el sitio cargado, no un fallo del plugin.
- El manifiesto declara `source_site_url` y `source_admin_url`. En destino se generan pares para `home` y `siteurl`, **con y sin barra final**, y se ordenan por longitud para que una ruta en subcarpeta se reescriba antes que su prefijo. La verificación final compara ambas opciones con `home_url()`/`site_url()` y el loopback usa `site_url()`, no `home_url()`.
- **Crear backup** y **Restaurar backup** son pantallas separadas; sus estados no se mezclan. Un `operation_id` de exportación nunca se usa en restauración y viceversa.

## 3. Ciclo de una operación

1. El id lo genera **siempre** `StateStore::new_operation_id()` en el servidor; el navegador nunca envía un `operation` propio (podría reutilizar el token de otra operación). `StateStore::create()` guarda `kind` (`export` o `restore`), `token`, `token_expires` (24 h), `phase = init`, `options`, `progress`.
2. Los endpoints de restauración exigen `kind = restore` (`Ajax::restore_state()`). Un id de exportación nunca entra en el motor de restauración.
3. El `token` se entrega solo a la página que inició la operación. `Ajax::guard_operation()` lo compara con `hash_equals()` y comprueba su caducidad cuando la sesión administrativa ya no sirve (tras sustituir `wp_users`).
4. Fases en orden: `init → preflight → preserve → sql → prefix → users → urls → files → verify → done → cleanup`. `StateStore::PHASES` es la única fuente de verdad. `RestoreEngine::phase_allowed()` solo admite la fase guardada o la siguiente: **Reanudar** pregunta al servidor (`ariadne_resume`) cuál es; nunca fuerza `sql` ni salta `preserve`. `done` solo se alcanza después de `verify`; `cleanup` solo desde su botón con confirmación.
5. `preflight` calcula los pares de URL aunque no se haya pulsado «Analizar archivo»; el botón **Iniciar** sí exige análisis previo para mostrar antes el diagnóstico.
6. `.maintenance` se activa solo durante el lote y se retira antes de responder; si no, `admin-ajax.php` devuelve 503 y el bucle se frena.
7. `rollback` comprueba primero que existen las tablas `old_` y solo entonces borra las `target`; devuelve también el `wp-config.php` original si se cambió. Después de revertir, **Limpiar** queda desactivado: las `old_` son la única copia.
8. `cleanup` borra el `.wpbk` solo si `package_owned = 1` (subida nueva). Los paquetes detectados (`package_owned = 0`) son compartidos: nunca se borran al limpiar.
9. Las descargas por `admin-post.php` solo sirven para paquetes creados por el plugin dentro de `ariadne-private/`; se valida con `realpath()`. `stream_file()` soporta `Range`/`206` y `416`, responde con `Cache-Control: private, no-store, no-cache, must-revalidate` y toma el nombre de archivo del estado, no de `$_REQUEST`. Las URLs temporales firmadas (HMAC-SHA256 de `id|filename|expires` con `wp_salt('auth')`, caducidad 24 h) se validan en `ariadne_download_package`; `admin_post_nopriv_ariadne_download_package` existe solo para ese caso.
10. Todo `.wpbk` se extrae con `SafeZip::extract()`: rechaza entradas con `..`, rutas absolutas, NUL o enlaces simbólicos antes de `ZipArchive::extractTo()`.
11. Después del preflight, el bucle de restauración sigue con el token de operación (sin sesión) y no acepta opciones del POST: usa exactamente `state['options']` guardadas. El token sin sesión exige `token_expires` futuro.
12. `import_sql_chunk()` descomprime una vez a `.sql` plano temporal, lee por `fseek()` y borra el plano al llegar a EOF; `split_statements()` soporta comentarios, comillas dobles escapadas y sentencias >2 MB (error explícito a partir de 64 MB). Nunca se marca `done` si quedan bytes sin ejecutar.

## 4. Paquetes `.wpbk`

- Formato: `manifest.json`, `restore-plan.json`, `database.sql.gz`, `files-index.json`, `checksums.sha256` y `files/`.
- El prefijo viaja como `__BKPREFIX__` y se resuelve al destino al importar. El código ejecutable no viaja.
- `checksums.sha256` es la lista de control de los cuatro archivos de control; `files-index.json` controla los archivos reales. `Checksums::verify_archive()` comprueba la lista directamente desde el ZIP, sin extraer; `verify_directory()` la comprueba tras extraer.
- El directorio privado tiene cinco subdirectorios: `uploads`, `state`, `logs`, `packages`, `backups`. Los `.wpbk` detectables están en `uploads`, `backups` y `packages`.
- Un archivo detectado solo se puede usar o borrar si `realpath()` cae dentro de `ariadne-private/` y la extensión es `.wpbk`. No se puede borrar si alguna operación reciente lo referencia en cualquier fase.
- Cada fila muestra **Usar este archivo**, **Borrar este backup** y un icono de checksum. El icono se obtiene con `Checksums::verify_archive()`, que lee `checksums.sha256` directamente del ZIP sin extraerlo; el resultado se cachea por `ruta|tamaño|mtime` y se invalida al borrar. Usar un paquete con checksum incorrecto pide confirmación.
- El hash de lista y el resultado de verificación se cachean con `get_transient()` por `ruta|tamaño|mtime` y se invalidan al borrar el archivo.

## 5. Prefijo y usuarios

- Exportación: SQL con `__BKPREFIX__`. Restauración: `prefix_target` elegido en el panel. `DatabaseExporter` lee por bloques (PK única o `LIMIT/OFFSET`), omite vistas y restaura el `%` literal que `wpdb::prepare()` protege con un hash temporal.
- La casilla «Actualizar wp-config.php automáticamente» viene marcada. Si el prefijo elegido no coincide con `$table_prefix`, la sincronización se hace **justo antes de la primera fase `sql`**, nunca en `preflight`: si `preserve` falla, el prefijo sigue siendo el original y las tablas `*_old_*` siguen intactas. Se guarda copia en `ariadne-private/` y `Revertir` la devuelve.
- Si no coincide y la casilla está sin marcar, tanto el análisis como el motor **se detienen** con el motivo. Nunca se inicia una restauración que dejaría WordPress en el instalador.
- Las tablas anteriores se preservan desde `prefix_current` (el prefijo real anterior), no desde `prefix_target`.
- Usuarios: `replace` por defecto, `keep` con reasignación por `user_login`. `merge` queda fuera de alcance.

## 6. Reglas de la interfaz

- El panel de `php.ini` va primero en todas las pantallas.
- Los errores AJAX muestran HTTP, estado y el mensaje real; nunca un «error genérico».
- Los botones de paquetes detectados son **Usar este archivo** y **Borrar este backup**; el icono de checksum es informativo y precede a cualquier acción destructiva. Desde 0.1.5 el icono tiene tres estados (`ok`, `bad`, `unchecked`) y **no se calcula automáticamente**: listar paquetes no puede recorrer un `.wpbk` de 200 MB en hosting compartido.
- La integridad SHA-256 es **opcional** (casilla «Verificación SHA-256 completa», desactivada por defecto). Si falla, se convierte en aviso en `ariadne_preflight`; solo bloquean el manifiesto inválido, el prefijo, la versión del motor o la imposibilidad de abrir/extraer el ZIP.
- Las comprobaciones obligatorias pero **no restrictivas** son longitud del archivo (tamaño guardado al subir/use_package frente a `filesize()` actual) y espacio libre (`SystemInfo::restore_space_check()`). Se informan en `warnings` y la fase `preflight` se marca como correcta igualmente. Nunca se debe obligar al operador a esperar un escaneo sin final previsible.
- La subida y `use_package` guardan una huella barata (`md5(ruta|tamaño|fecha)`), no un SHA-256 completo. Ese ahorro es deliberado: en hosting compartido el hash completo del paquete era lo que dejaba la pantalla colgada.
- Después de elegir un paquete detectado (o de subir uno nuevo) se limpian el selector de archivo, la URL declarada, la fecha, los pares y la marca de análisis; nunca se reutiliza un `operation_id` de otra carga de página. El botón **Iniciar** no funciona sin análisis previo.
- Los enlaces de descarga se imprimen en PHP con `admin_url( 'admin-post.php' )` como fallback: si el JS no carga, pulsarlos no recarga la página actual. El formulario de Ajustes usa Post-Redirect-Get.
- No se añaden MIME nuevos ni sanitizadores SVG: `SvgDisplay` solo muestra los SVG existentes con sus dimensiones.
- Desde 0.1.6, **toda** escritura en un `.ariadne-log` pasa por `appendLog()` / `writeLog()` de `assets/js/admin.js`, que hacen `scrollTop = scrollHeight`. Ninguna fase, limpieza, aviso ni error puede dejar la última línea fuera del área visible (260 px). El panel de usuarios explica que `replace` cambia los hashes y cierra sesiones, y que `keep` conserva las contraseñas del destino; Ariadne no toca las sales de `wp-config.php`.
- Regla de exclusión 0.1.7 (`FileCollector::is_large_archive()`): **AND**, no OR. Condición 1: `filesize() >= LARGE_ARCHIVE_BYTES` (100 MiB). Condición 2: sufijo comprimido (`.wpress`, `.wpbk`, `.zip`, `.rar`, `.7z`, `.tar.*`, `.tgz`, `.gz`, `.bz2`, `.xz`). Un archivo grande sin extensión comprimida **se copia**; un archivo comprimido pequeño **se copia**. Las exclusiones por categoría (directorios `cache`/`logs`/`upgrade`/`backups`/`node_modules` y archivos `.sql`/`.log`) son independientes y no usan el umbral.
- `collect()` reinicia y expone `excluded()`; la fase `files` de `PackageBuilder` guarda el resumen en el estado, lo escribe en `manifest.json` como `excluded_large_archives` y lo devuelve al navegador para mostrarlo al terminar. El resumen incluye como máximo 100 rutas para no inflar el manifiesto.

## 7. Checklist antes de publicar una revisión

1. `php -l` en todo `includes/` y `node --check` en `assets/js/admin.js` (también corre en `.github/workflows/ci.yml`).
2. Subir la versión en `ariadne-backup-restore.php` (cabecera **y** `ARIADNE_VERSION`).
3. Actualizar `README.md`, `LEEME-DEPLOY.md`, `CHANGELOG.md` y `docs/FUNCIONALIDADES.md`.
4. Regenerar el ZIP desde una carpeta temporal limpia con solo el plugin (`ariadne-backup-restore.php`, `uninstall.php`, `includes/`, `assets/`, `languages/`, `README.md`, `CHANGELOG.md`, `LEEME-DEPLOY.md`, `LICENSE`), excluyendo `.git/`, `.github/`, `docs/`, `CONTRIBUTING.md`, `.gitignore`, `estado/` y los propios `*.zip`/`*.sha256`; generar su `.sha256`.
5. Probar los endpoints nuevos contra el sitio local con WP-CLI o el navegador; **no modificar producción** desde el agente.
6. Cerrar las pestañas del navegador que apunten a `localhost` antes de entregar, para que el operador no abra la restauración en el sitio equivocado.
