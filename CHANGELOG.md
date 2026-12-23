# Registro de cambios

Formato: versión → fecha → qué cambió y qué fichas del catálogo afecta.
El SHA-256 se distribuye en el archivo `.sha256` junto al ZIP; no se copia en este registro porque el changelog también forma parte del paquete.
Los ID `F-NN` remiten a `docs/FUNCIONALIDADES.md`.

## 0.2.0 — 2026-12-22

**Exportación SQL por bloques y descarga reanudable/multihilo (F-05, F-22).**

- `DatabaseExporter` lee las tablas por bloques de 500 filas con clave primaria de una columna (`WHERE pk > ? ORDER BY pk LIMIT N`) o `LIMIT/OFFSET` cuando no hay PK única. Evita cargar `postmeta`/`posts` completos en memoria; prueba real con ~76.000 filas de `postmeta` y pico de ~148 MB, reimportada con conteos idénticos en una BD temporal.
- Se omiten las vistas del prefijo (`SHOW FULL TABLES`) y se informa `views_skipped` en las estadísticas; antes se intentaba exportarlas como tablas con DDL vacío.
- Se corrige el escape de valores con `%`: `wpdb::prepare()` los protege con un hash temporal que el filtro `query` restaura al ejecutar; como el volcado se escribe directo, ahora se llama a `remove_placeholder_escape()` para no corromper `post_name`, URLs o serializados.
- `Ajax::stream_file()` añade `Accept-Ranges`, `Content-Length`, `HEAD`, `Range`/`206`, sufijo `bytes=-N` y `416`; el panel muestra una URL temporal firmada de 24 h para FDM/aria2c (multi-hilo y reanudación) y conserva el flujo con sesión + nonce.
- Se registra `admin_post_nopriv_ariadne_download_package`; la firma HMAC-SHA256 cubre `id|filename|expires` con `wp_salt('auth')` y solo sirve paquetes dentro de `ariadne-private/`.
- Verificado: exportación + importación temporal, `HEAD`/GET/Range/sufijo/416/403 y reconstrucción con 4 rangos paralelos por SHA-256; `php -l` y `node --check` OK.

## 0.1.7 — 2026-11-26

**Exclusión automática de paquetes comprimidos grandes (F-04).**

- Se omite un archivo solo si ① mide **100 MB o más** (`104857600` bytes, `filesize()` real) **y** ② termina en sufijo comprimido (`.wpress`, `.wpbk`, `.zip`, `.rar`, `.7z`, `.tar.gz`, `.tar.bz2`, `.tar.xz`, `.tgz`, `.gz`, `.bz2`, `.xz`). Es AND, no OR.
- Un archivo grande sin extensión comprimida se copia; un paquete comprimido pequeño se copia.
- Las exclusiones por categoría (F-03) quedan intactas e independientes del umbral.
- `manifest.json` incluye `excluded_large_archives` (conteo, bytes y hasta 100 rutas); el panel lo muestra al terminar (F-01, F-14).
- Verificado: sintaxis PHP/JS, 10 casos con archivos sparse, captura del panel sin errores de consola.
- 2026-11-30: preparación de publicación pública; se incorpora GPL-2.0-or-later, se añade el aviso de uso/soporte y se eliminan de la documentación los datos del entorno de prueba. Sin cambios en el comportamiento del plugin.

## 0.1.6 — 2026-11-26

**Log con desplazamiento automático (F-14) y explicación de contraseñas (F-07).**

- `appendLog()` / `writeLog()` hacen `scrollTop = scrollHeight` en cada línea nueva; antes las líneas quedaban fuera de los 260 px del contenedor.
- El panel de usuarios explica hashes en `wp_users.user_pass`, sales de `wp-config.php`, «Recordarme», gestor del navegador y diferencia entre `replace` y `keep`. Ariadne no toca las sales (F-06).
- SHA-256: `ef6f04a052d5794ca1c0e062fbbf6bdee5fb1998997a280f53bfc32bb527417a`

## 0.1.5 — 2026-11-26

**Comprobación no restrictiva (F-09).**

- La verificación SHA-256 completa pasa a ser opcional; si falla, se convierte en aviso.
- `Analizar archivo` comprueba siempre longitud del `.wpbk` y espacio libre estimado (`3 × tamaño + 128 MB`), ambos como avisos. `Iniciar restauración` sigue habilitado.
- Icono de paquetes con tres estados: correcto, incorrecto, no verificado (F-10).
- SHA-256: `eef7334c0d8aa8d08d43702101d6cfa2e66b19226de86f4c51cfe3990fa9095a`

## 0.1.4 — 2026-11-25

**Auditoría completa del flujo (F-05, F-06, F-08, F-10, F-11).**

- `manifest.json` guarda `source_admin_url`; pares de URL para `home` y `siteurl`, con y sin barra final y ordenados por longitud; los pares también se calculan en `preflight`.
- **Reanudar** lee la fase real guardada; `kind` distingue export de restore y el id lo genera el servidor.
- La sincronización de `wp-config.php` se mueve a justo antes del SQL.
- `rollback` comprueba primero las tablas `old_`; `cleanup` no borra paquetes compartidos; `package_owned` gobierna el borrado.
- **Borrar este backup** e icono de checksum en los paquetes detectados.
- SHA-256: `4b8f1d8656917f5e596dbbb9d6d5e8ae643c9f19cbdbd96a9425eb69369afbc1`

## 0.1.3 — 2026-11-24

**Reutilización de paquetes detectados (F-10).** Listado de `.wpbk` en `ariadne-private/` con tamaño, fecha, origen y SHA-256; **Usar este archivo** evita volver a subir el paquete. Huella cacheada por `ruta|tamaño|mtime`.

## 0.1.2 — 2026-11-24

**Corrección de reanudación (F-11).** Si el estado no trae `extract_dir` o ya no existe, `preflight` vuelve a extraer desde `ariadne-private/uploads/`. El error incluye la ruta revisada y el navegador impide iniciar sin archivo.

## 0.1.1 — 2026-11-24

**Sincronización de `wp-config.php` (F-06) y cuota real (F-12).** Casilla marcada por defecto, copia del archivo original y reversión. `disk_free_space()` pasa a informativo y la cuota se declara en Ajustes.

## 0.1.0 — 2026-11-24

**Primera revisión funcional.** `.wpbk` con manifiesto y plan, exportación por fases, subida única, preflight, importación por bloques, prefijo neutro, dos estrategias de usuarios (F-07), reescritura de URLs (F-08), verificación HTTP, rollback y limpieza, panel de `php.ini` y compatibilidad SVG de solo visualización (F-15).
