# Catálogo de funcionalidades de Ariadne Backup & Restore

**Versión de referencia:** 0.2.1 · **Actualizado:** 2026-12-22.

Este es el inventario de lo que el plugin **ya hace**. Es la fuente de verdad para
proponer cambios: cualquier persona puede copiar una ficha, cambiar el `F-NN` y
rellenarla con `docs/PROPUESTA-FUNCION.md`. No hace falta inventar un formato nuevo.

## Convenciones

- Los ID `F-NN` **nunca se reutilizan**. El próximo libre es `F-24` (F-17 a F-21 están reservados al backlog).
- **Estado:** `vigente` (implementada), `propuesta` (pendiente de aceptar), `descartada` (con motivo).
- **Desde:** primera versión que la incluyó. Si cambia el comportamiento, se añade «→ 0.1.x».
- **Código:** archivo principal. No sustituye a `docs/CONTRATO-INTERNO.md`, que manda en caso de duda.
- **Prueba de aceptación:** cómo se demuestra que la función sigue bien. Todo cambio debe mantenerla o actualizarla.

## Índice

| ID | Funcionalidad | Estado | Desde |
|---|---|---|---|
| F-01 | Paquete `.wpbk` único y formato interno | vigente | 0.1.0 |
| F-02 | Exportación por fases, ranura diaria y retención | vigente | 0.1.0 |
| F-03 | Recopilación de archivos y exclusiones por categoría | vigente | 0.1.0 |
| F-04 | Exclusión automática de paquetes comprimidos grandes | vigente | 0.1.7 |
| F-05 | Exportación SQL con prefijo neutro e importación por bloques | vigente | 0.1.0 |
| F-06 | Sincronización de `wp-config.php` con copia y reversión | vigente | 0.1.1 |
| F-07 | Estrategias de usuarios `replace` y `keep` | vigente | 0.1.0 |
| F-08 | Reescritura de URLs en el destino | vigente | 0.1.0 |
| F-09 | Integridad SHA-256 opcional y avisos no restrictivos | vigente | 0.1.5 |
| F-10 | Subida única y detección de paquetes ya presentes | vigente | 0.1.3 |
| F-11 | Restauración por fases, reanudar, rollback y limpieza | vigente | 0.1.0 |
| F-12 | Panel de `php.ini`, cuota real y ajustes | vigente | 0.1.0 |
| F-13 | Menús separados, capacidad y protección de operaciones | vigente | 0.1.0 |
| F-14 | Log de progreso con desplazamiento automático | vigente | 0.1.6 |
| F-15 | Compatibilidad SVG de solo visualización | vigente | 0.1.0 |
| F-16 | Herramientas: verificar, diagnosticar y refactorizar prefijo | vigente | 0.1.0 |
| F-22 | Descarga reanudable/multihilo con Range y URL temporal firmada | vigente | 0.2.0 |
| F-23 | Importación SQL en streaming y extracción segura de paquetes | vigente | 0.2.1 |
| F-17 | Mezcla de usuarios (`merge`) | propuesta | — |
| F-18 | Adapters FTP/SFTP | propuesta | — |
| F-19 | Programación de backups | propuesta | — |
| F-20 | Restauración parcial | propuesta | — |
| F-21 | Motor `engine/` versionado dentro del `.wpbk` | propuesta | — |

---

### F-01 · Paquete `.wpbk` único y formato interno

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/PackageBuilder.php`, `includes/Manifest.php`
- **Problema:** exportar un sitio grande sin depender de varios fragmentos ni de un servicio externo.
- **Comportamiento:** se genera un solo archivo `<slug>-YYYY-MM-DD.wpbk` descargable, con BD, archivos y un plan declarativo.
- **Entradas:** opciones elegidas en **Crear backup** y el estado del sitio de origen.
- **Reglas:** contiene `manifest.json`, `restore-plan.json`, `database.sql.gz`, `files-index.json`, `checksums.sha256` y `files/`. El código ejecutable no viaja. El destino nunca se guarda en el paquete.
- **Salidas:** archivo `.wpbk` en `wp-content/ariadne-private/backups/` y enlace de descarga.
- **Relacionadas:** F-02, F-03, F-05, F-09.
- **Prueba de aceptación:** descargar el paquete y comprobar los seis elementos anteriores; `unzip -t` sin errores.

### F-02 · Exportación por fases, ranura diaria y retención

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/PackageBuilder.php`
- **Problema:** una exportación larga no puede resolverse en una sola petición AJAX.
- **Comportamiento:** fases `init → manifest → sql → files → checksums → zip → done` con porcentaje real; el panel ofrece descarga, fecha/hora y log.
- **Entradas:** selección de plugins y opciones avanzadas (BD, temas, mu-plugins, uploads, prefijo, tablas excluidas).
- **Reglas:** un único paquete vigente por día; al regenerarlo se sobrescribe y el anterior pasa a `.wpbk.bak`. Solo se conserva una retención `.bak`. **No se pregunta el destino.**
- **Salidas:** paquete vigente, retención y fila con fecha legible en el panel.
- **Relacionadas:** F-01, F-03, F-04, F-14.
- **Prueba de aceptación:** generar dos veces el mismo día; queda un vigente y un `.bak`, sin más retenciones.

### F-03 · Recopilación de archivos y exclusiones por categoría

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/FileCollector.php`
- **Problema:** no arrastrar cachés, logs ni volcados al empaquetar.
- **Comportamiento:** copia temas, plugins seleccionados, mu-plugins y uploads al directorio de empaquetado.
- **Entradas:** opciones de alcance del formulario.
- **Reglas:** se omiten por categoría los directorios `cache`, `logs`, `upgrade`, `backups`, `node_modules` y los archivos `.sql`/`.log` sueltos. Estas exclusiones **no usan umbral de tamaño**.
- **Salidas:** lista de rutas relativas copiadas.
- **Relacionadas:** F-01, F-04.
- **Prueba de aceptación:** un `cache/` y un `notes.sql` de prueba no aparecen en `files-index.json`; un JPG cualquiera sí.

### F-04 · Exclusión automática de paquetes comprimidos grandes

- **Estado:** vigente · **Desde:** 0.1.7 · **Código:** `includes/FileCollector.php`, `includes/PackageBuilder.php`
- **Problema:** paquetes de otros plugins dentro del backup y archivos grandes innecesarios en hosting compartido.
- **Comportamiento:** al crear el paquete se omite un archivo **solo si se cumplen las dos condiciones**.
- **Entradas:** `filesize()` real del archivo y sufijo de su nombre.
- **Reglas:** ① tamaño ≥ `104857600` bytes (100 MiB) **y** ② sufijo comprimido (`.wpress`, `.wpbk`, `.zip`, `.rar`, `.7z`, `.tar.gz`, `.tar.bz2`, `.tar.xz`, `.tgz`, `.gz`, `.bz2`, `.xz`). Es **AND, no OR**. Un vídeo grande viaja; un ZIP pequeño viaja.
- **Salidas:** `manifest.json → excluded_large_archives` con conteo, bytes y hasta 100 rutas; línea en el log y aviso al terminar la exportación.
- **Relacionadas:** F-01, F-02, F-03, F-14.
- **Prueba de aceptación:** 10 casos con archivos sparse (6 comprimidos grandes excluidos, 2 no comprimidos grandes incluidos, 2 comprimidos pequeños incluidos) y captura del panel sin errores de consola.

### F-05 · Exportación SQL con prefijo neutro e importación por bloques

- **Estado:** vigente · **Desde:** 0.1.0 → 0.2.0 → 0.2.1 · **Código:** `includes/DatabaseExporter.php`, `includes/RestoreEngine.php`
- **Problema:** el prefijo de origen no puede imponerse al destino; un volcado entero no cabe en una petición y cargar una tabla completa en memoria agota el `memory_limit` en sitios con `postmeta`/`posts` grandes.
- **Comportamiento:** el SQL se guarda comprimido con `__BKPREFIX__` y se importa en lotes. Desde 0.2.0 la exportación lee cada tabla por bloques de 500 filas (clave primaria de una columna o `LIMIT/OFFSET`); las vistas se omiten y se cuentan en `stats.views_skipped`. Desde 0.2.1 el `.sql.gz` se descomprime una vez a un `.sql` plano temporal (se borra al terminar) para usar `fseek()` O(1) por lote; el separador respeta comentarios `--`/`#`/`/* */`, ``, `""`, backticks dobles y `\\`; si una sentencia supera 2 MB se sigue leyendo hasta completarla (error explícito a partir de 64 MB, nunca truncado silencioso) y `done` se decide por EOF.
- **Entradas:** tablas excluidas y prefijo declarado al exportar.
- **Reglas:** el `CREATE TABLE` sustituye solo el prefijo, nunca el nombre completo; la lectura de `database.sql.gz` llega hasta `gzeof()`. Los valores con `%` se escapan con `%s` y se restaura el `%` literal con `remove_placeholder_escape()` (el SQL no pasa por el filtro `query` de WordPress).
- **Salidas:** `database.sql.gz` y estadísticas de tablas/filas/bytes/vistas omitidas.
- **Relacionadas:** F-01, F-06, F-11.
- **Prueba de aceptación:** exportar una base con `postmeta` de ~156 MB con pico de memoria bajo (~148 MB medidos), reimportar en una BD temporal con el mismo número de tablas y filas, verificar que no quedan marcadores `{hash}` de `wpdb::prepare()`, e importar una sentencia de 2,5 MB con comentarios `;` y comillas `''` sin truncar.

### F-06 · Sincronización de `wp-config.php` con copia y reversión

- **Estado:** vigente · **Desde:** 0.1.1 (reordenada en 0.1.4) · **Código:** `includes/WpConfig.php`
- **Problema:** si el prefijo elegido no coincide con `$table_prefix`, WordPress entra en el instalador.
- **Comportamiento:** casilla marcada por defecto «Actualizar wp-config.php automáticamente si el prefijo cambia». Si hay desajuste, Ariadne reescribe solo `$table_prefix`.
- **Entradas:** prefijo destino y estado de la casilla.
- **Reglas:** el cambio se aplica **justo antes de la primera fase `sql`**, nunca en `preflight`. Se guarda copia en `ariadne-private/`. Ariadne **no toca las sales** (`AUTH_KEY`, `SECURE_AUTH_KEY`, `LOGGED_IN_KEY`, `NONCE_KEY`). Sin casilla y con desajuste, el análisis se detiene con el motivo.
- **Salidas:** `wp-config.php` sincronizado, copia de seguridad y reversión desde **Revertir**.
- **Relacionadas:** F-05, F-07, F-11.
- **Prueba de aceptación:** cambiar el prefijo, restaurar y comprobar que **Revertir** devuelve tablas y configuración originales.

### F-07 · Estrategias de usuarios `replace` y `keep`

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/RestoreEngine.php`
- **Problema:** necesitamos autores coherentes sin obligar a perder el acceso en todos los escenarios.
- **Comportamiento:** `replace` (por defecto) restaura los hashes del backup; `keep` conserva los usuarios actuales y reasigna autores por `user_login`.
- **Entradas:** selector **Usuarios** en **Restaurar backup**.
- **Reglas:** con `replace`, los usuarios del destino pasan a `*_old_*`. Con `keep`, se recuperan `*_old_users`, `*_old_usermeta` y `*_old_user_roles`; si no coincide el `user_login`, se usa un autor por defecto configurable. `merge` está fuera de alcance (F-17).
- **Salidas:** usuarios y autores coherentes; el panel explica el efecto en sesiones y contraseñas.
- **Relacionadas:** F-06, F-11, F-17.
- **Prueba de aceptación:** restaurar con cada modo y verificar autores de entradas y acceso posterior.

### F-08 · Reescritura de URLs en el destino

- **Estado:** vigente · **Desde:** 0.1.0 (pares completos en 0.1.4) · **Código:** `includes/UrlRewriter.php`
- **Problema:** el mismo paquete debe servir para dominio → dominio, producción → localhost, localhost → producción y localhost → otra carpeta.
- **Comportamiento:** la dirección se decide al restaurar; se generan pares `origen|destino` para `home` y `siteurl`.
- **Entradas:** `source_site_url` y `source_admin_url` del manifiesto + `home_url()`/`site_url()` del destino.
- **Reglas:** pares con y sin barra final, ordenados por longitud para que una subcarpeta se reescriba antes que su prefijo. Los datos serializados se reescriben sin hidrar objetos. Los pares se calculan también en `preflight`.
- **Salidas:** BD reescrita y verificación final de `home`, `siteurl`, roles y loopback HTTP.
- **Relacionadas:** F-01, F-05, F-11.
- **Prueba de aceptación:** restaurar el mismo `.wpbk` en raíz y en subcarpeta; no queda la URL de origen en opciones ni en contenido.

### F-09 · Integridad SHA-256 opcional y avisos no restrictivos

- **Estado:** vigente · **Desde:** 0.1.5 · **Código:** `includes/Checksums.php`, `includes/SystemInfo.php`
- **Problema:** calcular hashes de un `.wpbk` de 200 MB en hosting compartido colgaba la pantalla.
- **Comportamiento:** la verificación completa solo se ejecuta si se marca la casilla opcional; si falla, pasa a aviso. Siempre se informa de longitud del archivo y espacio libre.
- **Entradas:** casilla «Verificación SHA-256 completa» y cuota real declarada en Ajustes.
- **Reglas:** la huella barata de subida/`use_package` es `md5(ruta|tamaño|fecha)`. El espacio se estima como `3 × tamaño del paquete + 128 MB`. `disk_free_space()` es solo informativo. **Nada de esto bloquea `Iniciar restauración`**; solo bloquean manifiesto inválido, prefijo, versión del motor o ZIP ilegible.
- **Salidas:** `warnings` en `preflight` y tres estados de icono: correcto, incorrecto, no verificado.
- **Relacionadas:** F-10, F-11, F-12.
- **Prueba de aceptación:** `preflight_ok = 1` con y sin verificación; la fase no cambia.

### F-10 · Subida única y detección de paquetes ya presentes

- **Estado:** vigente · **Desde:** 0.1.3 · **Código:** `includes/Ajax.php`, `includes/Admin.php`
- **Problema:** resubir un paquete de 203 MB innecesariamente y perder el archivo al recargar.
- **Comportamiento:** **Restaurar backup** lista los `.wpbk` de `ariadne-private/uploads/`, `backups/` y `packages/` con tamaño, fecha, origen y SHA-256; ofrece **Usar este archivo** y **Borrar este backup**.
- **Entradas:** archivo subido o fila del listado.
- **Reglas:** un solo archivo, sin fragmentos; `realpath()` exige que esté dentro de `ariadne-private/` y con extensión `.wpbk`. Al elegir un paquete se limpian URL, fecha, pares y marca de análisis. No se borra si alguna operación reciente lo referencia.
- **Salidas:** operación nueva apuntando al archivo, lista para **Analizar archivo**.
- **Relacionadas:** F-09, F-11.
- **Prueba de aceptación:** usar un paquete detectado sin transferirlo y analizarlo con éxito.

### F-11 · Restauración por fases, reanudar, rollback y limpieza

- **Estado:** vigente · **Desde:** 0.1.0 (reanudar y rollback reforzados en 0.1.4) · **Código:** `includes/RestoreEngine.php`
- **Problema:** una restauración puede cortarse a mitad y debe poder continuarse sin saltar pasos.
- **Comportamiento:** fases `init → preflight → preserve → sql → prefix → users → urls → files → verify → done → cleanup`, con porcentaje, informe, log descargable, **Revertir** y **Limpiar**.
- **Entradas:** `operation_id`, token de operación y fase guardada en `StateStore`.
- **Reglas:** `phase_allowed()` solo admite la fase guardada o la siguiente; **Reanudar** pregunta al servidor. `.maintenance` solo durante cada lote. `rollback` comprueba primero las tablas `old_`. `cleanup` borra el paquete solo si `package_owned = 1`. Token con caducidad de 24 h.
- **Salidas:** sitio restaurado, tablas `*_old_*` para rollback y operación limpia tras confirmación.
- **Relacionadas:** F-05, F-06, F-07, F-08, F-09.
- **Prueba de aceptación:** cortar el polling, pulsar **Reanudar**, terminar y verificar `verify` antes de `done`. Desde 0.2.1: `rollback()` restaura `wp-config.php` antes de tocar tablas, verifica el conteo de tablas renombradas, la fase `prefix` consulta `{$target}options` y el bucle sin sesión usa solo las opciones guardadas (token con caducidad futura obligatoria).

### F-12 · Panel de `php.ini`, cuota real y ajustes

- **Estado:** vigente · **Desde:** 0.1.0 (cuota real en 0.1.1) · **Código:** `includes/SystemInfo.php`, `includes/Admin.php`
- **Problema:** en hosting compartido los límites de subida y el espacio visible engañan.
- **Comportamiento:** tabla comparativa de `php.ini` **primero en todas las pantallas**, con alerta roja por valor bajo, botones para copiar, descargar o aplicar `.user.ini` (con copia y confirmación).
- **Entradas:** valores del sistema y campo «Espacio libre real de la cuenta (GB)» en Ajustes.
- **Reglas:** las alertas y la comprobación previa usan la cuota declarada. `disk_free_space()` ve el disco compartido y solo se muestra como informativo. La subida se frena en el navegador si supera `upload_max_filesize` o esa cuota.
- **Salidas:** avisos claros con el motivo real, nunca un error genérico.
- **Relacionadas:** F-09, F-10.
- **Prueba de aceptación:** declarar 5 GB y comprobar que el aviso usa 5 GB, no el tamaño del volumen.

### F-13 · Menús separados, capacidad y protección de operaciones

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/Plugin.php`, `includes/Ajax.php`
- **Problema:** crear y restaurar son operaciones distintas y no deben mezclarse.
- **Comportamiento:** menús **Crear backup** y **Restaurar backup** independientes, con su propio estado.
- **Entradas:** peticiones AJAX desde WP-Admin.
- **Reglas:** capacidad `bk_manage_backups`, nonce/token, `kind` (`export`/`restore`), id generado siempre en servidor y `hash_equals()` para el token. No hay `restore.php` público; la única excepción es `wp_ajax_nopriv_ariadne_step`, autorizada por el token de la operación cuando la importación de usuarios cierra la sesión.
- **Salidas:** errores AJAX con HTTP, estado y mensaje real.
- **Relacionadas:** F-11.
- **Prueba de aceptación:** un id de exportación nunca entra en el motor de restauración.

### F-14 · Log de progreso con desplazamiento automático

- **Estado:** vigente · **Desde:** 0.1.6 · **Código:** `assets/js/admin.js`, `assets/css/admin.css`
- **Problema:** con 260 px de altura, las líneas nuevas quedaban fuera del área visible y parecía que el script se había detenido.
- **Comportamiento:** cada línea nueva baja el scroll al final; hay enlace para descargar el log.
- **Entradas:** mensajes de fases, limpieza, avisos y errores.
- **Reglas:** **toda** escritura en `.ariadne-log` pasa por `appendLog()` / `writeLog()`; ambas hacen `scrollTop = scrollHeight`.
- **Salidas:** última línea siempre visible; archivo de log descargable.
- **Relacionadas:** F-02, F-04, F-11.
- **Prueba de aceptación:** con un log de 789 px en contenedor de 284 px, `scrollTop + clientHeight = scrollHeight`.

### F-15 · Compatibilidad SVG de solo visualización

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/SvgDisplay.php`
- **Problema:** los `.svg`/`.svgz` ya existentes en `uploads` deben mostrarse con sus dimensiones reales.
- **Comportamiento:** la biblioteca y las entradas muestran esos SVG sin modificarlos.
- **Entradas:** archivos SVG presentes en `uploads`.
- **Reglas:** Ariadne **no habilita su subida**, no añade tipos MIME ni incorpora un sanitizador.
- **Salidas:** vista previa y dimensiones reales.
- **Relacionadas:** F-03.
- **Prueba de aceptación:** un SVG existente se ve en biblioteca; el panel de Ajustes aclara este alcance.

### F-16 · Herramientas: verificar, diagnosticar y refactorizar prefijo

- **Estado:** vigente · **Desde:** 0.1.0 · **Código:** `includes/Tools.php`
- **Problema:** revisar un paquete y un prefijo antes de tocar nada.
- **Comportamiento:** pantalla **Herramientas** con **Verificar `.wpbk`**, diagnóstico y **Refactorizar prefijo**.
- **Entradas:** archivo `.wpbk` o prefijo actual.
- **Reglas:** la refactorización de prefijo es **solo vista previa**; su ejecución sigue en backlog. Verificar lee `checksums.sha256` desde el ZIP sin extraerlo.
- **Salidas:** informe de verificación, diagnóstico y vista previa.
- **Relacionadas:** F-01, F-09.
- **Prueba de aceptación:** verificar un paquete válido e inválido; la herramienta de prefijo no modifica nada.

### F-22 · Descarga reanudable/multihilo con Range y URL temporal firmada

- **Estado:** vigente · **Desde:** 0.2.0 → 0.2.1 · **Código:** `includes/Ajax.php`, `includes/Plugin.php`, `assets/js/admin.js`
- **Problema:** en hostings con límite de velocidad por conexión, una descarga de una sola conexión tarda horas; FDM/aria2c necesitan `Range` y una URL que puedan usar sin la cookie del navegador.
- **Comportamiento:** `Ajax::stream_file()` responde `HEAD`, `Accept-Ranges: bytes`, `Content-Length` cuando el SAPI lo permite, `Range` de un tramo con `206 Partial Content`, `Content-Range`, sufijo `bytes=-N` y `416 Range Not Satisfiable`. El enlace de cada paquete es una URL temporal firmada (24 h) con HMAC-SHA256 sobre `id|filename|expires` usando `wp_salt('auth')`; se registra `admin_post_nopriv_ariadne_download_package`. El panel muestra el enlace y una nota; el flujo con sesión y nonce sigue vigente.
- **Entradas:** `operation_id`, nombre de archivo, `expires` y `signature` (o sesión + nonce).
- **Reglas:** solo se sirven archivos `.wpbk` dentro de `ariadne-private/` validados con `realpath()`; la firma caduca a las 24 h y no autoriza otros paquetes. El nombre de la cabecera sale del estado (se ignora `filename` de la URL) y la respuesta usa `Cache-Control: private, no-store, no-cache, must-revalidate`. No se añaden rutas públicas ni se expone el directorio privado.
- **Salidas:** descarga completa o parcial con respuesta 206/416/403; el paquete descargado conserva el SHA-256.
- **Relacionadas:** F-01, F-02, F-09, F-10.
- **Prueba de aceptación:** `HEAD` 200, GET completo con SHA-256 igual, `Range: bytes=0-99` → 206 con 100 bytes correctos, `Range: bytes=-100` correcto, rango fuera de tamaño → 416, sin firma o firma alterada → 403, y reconstrucción con 4 rangos paralelos idéntica al archivo original.

### F-23 · Importación SQL en streaming y extracción segura de paquetes

- **Estado:** vigente · **Desde:** 0.2.1 · **Código:** `includes/RestoreEngine.php`, `includes/SafeZip.php`, `includes/Ajax.php`, `includes/UrlRewriter.php`
- **Problema:** sentencias SQL >2 MB se truncaban en silencio; `gzseek()` era O(n²) en restauraciones grandes; un `.wpbk` manipulado podía escribir fuera del directorio privado (Zip Slip); el bucle sin sesión aceptaba opciones del POST; descargas privadas con `Cache-Control: public`.
- **Comportamiento:** descompresión única a `.sql` plano con `fseek()`; parser con comentarios y comillas escapadas; lectura ampliada hasta completar sentencia (máximo 64 MB); `SafeZip` valida `../`, rutas absolutas, NUL y symlinks antes de `extractTo()`; opciones guardadas en la ruta token; `prefix`/`rollback` coherentes; `keep` por lotes; descargas privadas sin caché.
- **Reglas:** cualquier extracción de `.wpbk` pasa por `SafeZip::extract()`; las operaciones sin sesión usan únicamente `state['options']`; las respuestas de paquetes/logs nunca son cacheables públicamente.
- **Prueba de aceptación:** sentencia de 2,5 MB + comentarios/`''` importada completa, `.sql` plano eliminado; ZIP con `../`, absoluto o symlink rechazado; ZIP legítimo extraído; URL firmada con `Range` 206 y cabeceras privadas; `php -l` y `node --check` OK.

