# Ariadne Backup & Restore

Plugin independiente de WordPress para crear y restaurar copias de seguridad
mediante un único archivo `.wpbk`. Versión actual: **0.2.1**.

**Distribución:** [código fuente](https://github.com/LogoJorge/ariadne-backup-restore)
· [versiones y ZIP instalables](https://github.com/LogoJorge/ariadne-backup-restore/releases)
· **Licencia:** GNU GPL-2.0-or-later.

**Aviso:** no se ofrece soporte ni ayuda oficial para este plugin. Se distribuye
sin garantía; instalarlo y usarlo queda bajo responsabilidad de quien lo
instala. Antes de restaurar, conserva una copia independiente y prueba el
paquete en un sitio no crítico.

Los archivos `.wpbk` pueden contener la base de datos y archivos privados del
sitio. Restaura únicamente paquetes confiables. Ariadne crea una regla `.htaccess`
para proteger su almacenamiento; Nginx no aplica ese archivo, por lo que su
administrador debe bloquear `/wp-content/ariadne-private/` en la configuración
del servidor antes de usar el plugin. Si no puede hacerlo, no almacenes paquetes
allí.

**Documentación para colaborar:** [catálogo de funcionalidades](docs/FUNCIONALIDADES.md) · [proponer una función](docs/PROPUESTA-FUNCION.md) · [informar de un error](docs/PROPUESTA-ERROR.md) · [cómo colaborar y flujo con el agente](CONTRIBUTING.md) · [registro de cambios](CHANGELOG.md).

**Proyecto independiente:** el plugin no está ligado a un sitio concreto y puede utilizarse en sitios WordPress compatibles. Slug: `ariadne-backup-restore`.

## 1. Principios

1. Todo se ejecuta desde el backend de WordPress. No existe un `restore.php` invocable por URL.
2. El resultado es **un solo archivo** `.wpbk` con base de datos, archivos y plan de restauración declarativo.
3. Sin FTP en la primera versión. La subida es de **un solo archivo**, sin fragmentos; el panel muestra los límites de PHP y la recomendación de cPanel.
4. Sin cifrado con contraseña. Sí a verificación de integridad por SHA-256.
5. El prefijo se trata con un marcador neutro `__BKPREFIX__` en el SQL y se resuelve al prefijo del destino al importar.
6. El estado y los logs viven fuera de la BD, porque la BD se sustituye durante un restore.
7. Rollback mediante tablas `prefijo_old_*`. La limpieza solo se ejecuta con confirmación explícita.
8. Compatibilidad SVG **solo de visualización**: los `.svg`/`.svgz` que ya existen en `uploads` se muestran en biblioteca y entradas con sus dimensiones reales. Ariadne no habilita su subida, no altera los tipos MIME permitidos y no incorpora un sanitizador.

## 2. Formato `.wpbk`

```text
sitio-YYYY-MM-DD.wpbk
├── manifest.json
├── restore-plan.json
├── database.sql.gz
├── files-index.json
├── checksums.sha256
└── files/
    ├── themes/
    ├── plugins/           ← solo los seleccionados al exportar
    ├── mu-plugins/
    └── uploads/
```

- `manifest.json`: versión de formato, fecha, `source_site_url` (`home`), `source_admin_url` (`siteurl`), prefijo de origen, pares URL declarados al exportar, versión de WP/PHP, tablas, incluidos, versión del motor esperada. El destino **nunca** se guarda en el paquete.
- `restore-plan.json`: fases, prefijo objetivo, estrategia de usuarios y opciones elegidas.
- `files-index.json`: ruta, tamaño y SHA-256 de cada archivo incluido.
- `checksums.sha256`: hashes de los archivos de control y del SQL.
- El código ejecutable **no** viaja en el paquete. Viaja el plan; el motor está en el plugin instalado.

### Ranura diaria y retención

En el servidor de origen se guarda un único paquete vigente en `wp-content/ariadne-private/backups/<slug>-YYYY-MM-DD.wpbk`. Al generar otro paquete el mismo día se sobrescribe el vigente; el anterior pasa a `<nombre-anterior>.wpbk.bak`. Solo se conserva una retención `.bak`: las demás se podan al iniciar una exportación o desde **Limpiar exportaciones**. El panel muestra la fecha y hora legibles del paquete vigente y de la retención, y el preflight muestra la fecha del paquete subido.

## 3. Integridad

Capas, en este orden:

1. `checksums.sha256` contra `manifest.json`, `restore-plan.json`, `database.sql.gz`, `files-index.json`.
2. `files-index.json` contra cada archivo real antes de extraer.
3. Lectura completa de `database.sql.gz` hasta `gzeof()`.
4. Reescritura de URLs **en el destino**: el manifiesto aporta `home` y `siteurl` de origen y se generan pares hacia `home_url()` y `site_url()`, con y sin barra final y ordenados por longitud. Los datos serializados se reescriben sin hidrar objetos. Los pares se calculan también en la fase `preflight`, aunque se inicie sin analizar.
5. Verificación posterior: tablas, `home` y `siteurl` comparados con este sitio, roles, usuarios, huérfanos, loopback HTTP sobre `site_url()` con burst de caché y descarga del log de la operación.

Cualquier fallo aborta antes de tocar la BD. La restauración activa `.maintenance` solo durante cada lote y lo retira antes de responder la petición AJAX: WordPress devuelve 503 a `admin-ajax.php` mientras el archivo existe, lo que frenaba el avance por fases. Si el proceso muere, WordPress ignora el marcador antiguo a los 10 minutos.

## 4. Prefijo

- Exportación: SQL con `__BKPREFIX__`.
- Restauración: campo **Prefijo destino**, rellenado con el que usa WordPress en ese momento.
- Se renombran tablas y se reescriben `option_name` y `meta_key`, incluidos `user_roles` y capacidades.
- **Sincronización de `wp-config.php` (0.1.1, reordenada en 0.1.4):** casilla «Actualizar wp-config.php automáticamente si el prefijo cambia», marcada por defecto. Si el prefijo elegido no coincide con `$table_prefix`, el cambio se aplica **justo antes de importar el SQL**, no en el preflight: así un fallo al preservar tablas no deja el prefijo nuevo sin tablas. Se guarda una copia del archivo original en `wp-content/ariadne-private/` y **Revertir** devuelve tanto las tablas como la configuración. Si no coincide y la casilla está sin marcar, el preflight se detiene con el motivo; no se intenta una restauración que dejaría el sitio en pantalla de instalación.
- Las tablas anteriores se preservan desde el prefijo real que había antes del cambio (`prefix_current`), no desde el prefijo destino: así no quedan tablas `*_old_*` inalcanzables cuando `wp-config.php` cambia.
- Herramienta independiente **Refactorizar prefijo**: por ahora solo vista previa; la ejecución sigue en backlog.

## 5. Usuarios

Dos modos en v1:

| Modo | Comportamiento |
|---|---|
| **Reemplazar usuarios del backup** (por defecto) | Restaura BD completa. Los usuarios del destino quedan en `*_old_*` para rollback. Los autores siempre son coherentes. |
| **Mantener usuarios actuales** (avanzado) | Recupera `*_old_users`, `*_old_usermeta` y `*_old_user_roles`. Descarta los usuarios del backup. Reasigna autores por `user_login`; si no coincide, usa un autor por defecto configurable. |

**Fuera de v1:** mezclar usuarios. Queda en backlog y solo se retomará si aparece un caso de uso real con política de conflictos definida.

### Aclaración sobre prefijo y usuarios

- Cambiar el prefijo en un restore **no obliga a transformar los usuarios conservados**: sus claves ya usan el prefijo destino.
- Sí obliga a transformar las claves que vienen del backup (`__BKPREFIX__capabilities` → `wpm0_capabilities`).
- La herramienta “Refactorizar prefijo” sí transforma las claves de los usuarios actuales, porque cambia el prefijo del sitio existente.

## 6. Pantallas

- **Resumen, Crear backup, Restaurar backup, Herramientas y Ajustes**: el panel de `php.ini` va **primero**, con tabla comparativa, alerta roja si cualquier valor está por debajo del mínimo, y acciones para copiar, descargar o aplicar `.user.ini` (con copia de seguridad y confirmación). Solo después aparece el resto de cada pantalla.
- **Resumen**: dos tarjetas separadas, «Crear backup» y «Restaurar backup», con sus propios botones. No se mezclan las dos operaciones.
- **Crear backup**: aviso de espacio, tabla de paquetes guardados con fecha/hora y botón **Limpiar exportaciones**; solo selección de plugins, y en avanzadas BD, temas, mu-plugins, uploads, prefijo y tablas excluidas. **Exclusión automática desde 0.1.7:** solo se omite un archivo si tiene **100 MB o más** **y** es un paquete comprimido (`.wpress`, `.zip`, `.rar`, `.tar.gz`, `.7z`, `.wpbk`, `.gz`, `.bz2`, `.xz`…). Un vídeo grande viaja; un ZIP pequeño viaja. El informe del paquete indica cuántos se omitieron y cuánto ocupaban, y el manifiesto lo deja constancia dentro del `.wpbk`. **No se pregunta el destino**. Generación por fases con porcentaje, descarga, fecha/hora del paquete y enlace al log. Antes de empezar se calcula el espacio libre frente al tamaño estimado (BD + uploads); si no hay espacio suficiente, el AJAX explica cuánto hay y cuánto se necesita. El espacio del volumen del servidor (`disk_free_space`) es **solo informativo**: en hosting compartido ve el disco completo, no la cuota de cPanel.
- **Restaurar backup**: subida de un solo archivo con progreso; tarjeta de «Origen y destino» con la URL detectada en el manifiesto, la URL de este sitio y la fecha/hora del paquete; prefijo (con su casilla de sincronización y aviso de desajuste) y usuarios en su propia tarjeta; el resto en avanzadas. Ejecución por fases con porcentaje, informe, log descargable, revertir y limpiar. La subida también se frena en el navegador si el archivo supera la cuota real declarada. **Detección de paquetes ya presentes (0.1.3):** al cargar la pantalla se listan los `.wpbk` de `ariadne-private/uploads/`, `backups/` y `packages/` con tamaño, fecha, origen y SHA-256. **Usar este archivo** crea una operación nueva apuntando a ese archivo, sin transferirlo otra vez; después se pulsa **Analizar archivo** como siempre. `realpath()` garantiza que solo se pueden elegir archivos dentro de `ariadne-private/` y con extensión `.wpbk`. **Novedad 0.1.4:** cada paquete muestra además **Borrar este backup** y un icono que indica si su `checksums.sha256` es correcto (verificado dentro del ZIP, sin extraerlo). Al elegir un paquete se limpian la URL, la fecha y los pares del paquete anterior, y **Iniciar** exige haber analizado el archivo.
- **Herramientas**: refactorizar prefijo, verificar `.wpbk`, diagnóstico.
- **Ajustes**: variables del sistema visibles por defecto y recomendación de cPanel para un archivo único. Incluye una fila que aclara el alcance SVG: solo visualización de archivos existentes, sin subida ni saneamiento.

La dirección se decide al restaurar. El mismo `.wpbk` sirve para producción → localhost, localhost → producción, dominio → otro dominio y localhost → otra carpeta: solo cambia la URL de destino. Al crear el backup se indica «este sitio → archivo .wpbk» y al restaurar «archivo → este sitio».

## 7. Ejecución

```text
WP-Admin → admin-ajax / admin-post → nonce + capacidad + operation_id
init → preflight → preserve → sql → prefix → users → urls → files → verify → done → cleanup
```

El navegador hace polling. Si se corta, el mismo panel ofrece **Reanudar**: el servidor devuelve la fase real guardada y el motor solo acepta esa fase o la siguiente (`RestoreEngine::phase_allowed()`), por lo que no se pueden saltar `preserve` ni la sincronización de `wp-config.php`. Las operaciones llevan `kind` (`export`/`restore`) y el id lo genera siempre el servidor. El token de operación caduca a las 24 horas.

## 8. Backlog (no implementar aún)

- Adapters FTP/SFTP.
- Mezcla de usuarios.
- Programación avanzada.
- Paquete con `engine/` versionado dentro del `.wpbk`.
- Restauración parcial.

## 9. Estructura de código

```text
ariadne-backup-restore/                 ← raíz única del proyecto
├── ariadne-backup-restore.php
├── README.md
├── CHANGELOG.md
├── CONTRIBUTING.md
├── LEEME-DEPLOY.md
├── LICENSE
├── assets/
│   ├── css/admin.css
│   └── js/admin.js
├── docs/
│   ├── FUNCIONALIDADES.md
│   ├── PROPUESTA-FUNCION.md
│   ├── PROPUESTA-ERROR.md
│   └── CONTRATO-INTERNO.md
├── .github/
│   └── ISSUE_TEMPLATE/
│       ├── nueva-funcionalidad.yml
│       └── error.yml
└── includes/
    ├── Plugin.php
    ├── Admin.php
    ├── Ajax.php
    ├── StateStore.php
    ├── Checksums.php
    ├── Manifest.php
    ├── PrefixMapper.php
    ├── SafeZip.php
    ├── UrlRewriter.php
    ├── BackupEngine.php
    ├── RestoreEngine.php
    ├── WpConfig.php
    ├── SvgDisplay.php
    └── Tools.php
```

## 10. Estado de implementación

- **Hecho:** logo, menú separado para crear y restaurar, almacenamiento privado, exportador SQL con prefijo neutro **por bloques** (clave primaria o `LIMIT/OFFSET`, omite vistas y conserva `%` literal), copia de archivos, empaquetado `.wpbk`, checksums, exportación por fases con progreso real, descarga con `Range`/206, reanudación y URL temporal firmada de 24 h, subida de un solo archivo con progreso y reintento, preflight, importador por bloques, prefijo destino, dos estrategias de usuarios, reescritura de URLs en el destino con datos serializados y sin objetos, modo mantenimiento, loopback con burst de caché, log descargable, limpieza de parciales, rollback, limpieza, verificación HTTP, panel de `php.ini` al inicio con alertas por valor bajo, copia/descarga/aplicación de `.user.ini` con copia de seguridad. Los fallos AJAX muestran estado HTTP y respuesta real. Mejoras aplicadas: **ranura diaria `.wpbk` con retención `.bak`, fecha/hora visible, limpieza de exportaciones con confirmación `LIMPIAR`, cuota real de espacio declarada en Ajustes (el volumen del servidor es informativo), sincronización de `wp-config.php` con copia y reversión, y preservación de tablas desde el prefijo real anterior**. Los assets se versionan por `filemtime`. `SvgDisplay` conserva el tamaño de los SVG existentes sin modificarlos.
- **Pendiente:** refactorización de prefijo ejecutable en Herramientas (por ahora solo vista previa), programación, FTP y restauración parcial.

### Notas de la primera restauración real

- El `CREATE TABLE` del SQL neutralizado sustituye solo el prefijo por `__BKPREFIX__`; las versiones anteriores pegaban el nombre completo y generaban tablas duplicadas. Los `.wpbk` creados antes de este arreglo deben regenerarse.
- `preserve` deja copias de `options`, `users` y `usermeta` con el prefijo destino para que WordPress siga cargando el plugin entre lotes. La importación SQL las sustituye después.
- El bucle de fases se autoriza con un token secreto de la operación cuando la importación de usuarios cierra la sesión administrativa; por eso `ariadne_step` también responde como `wp_ajax_nopriv_`, siempre con ese token.
- **Corrección 0.1.2:** `Iniciar restauración` ya no depende de que «Analizar archivo» haya corrido en la misma carga de página. Si el estado no trae `extract_dir` (o el directorio ya no existe), la fase `preflight` vuelve a extraer el `.wpbk` desde `wp-content/ariadne-private/uploads/`. Antes buscaba `checksums.sha256` con una ruta vacía y culpaba falsamente al paquete. El mensaje de error incluye ahora la ruta revisada y el navegador impide iniciar sin archivo subido.
- **Novedad 0.1.3:** la pantalla **Restaurar backup** detecta los `.wpbk` ya alojados en `ariadne-private/` (uploads, backups y packages). **Usar este archivo** reutiliza el paquete sin volver a enviar 203 MB: crea una operación nueva con su token, guarda el SHA-256 calculado en el servidor y deja el panel listo para **Analizar archivo**. El listado cachea el hash por tamaño y fecha de modificación para no recalcularlo en cada visita.
- **Correcciones 0.1.4 (auditoría del flujo):** el manifiesto guarda `source_admin_url`, se generan pares para `home` y `siteurl` con/sin barra final y ordenados por longitud; los pares también se calculan en `preflight`; «Reanudar» lee la fase guardada; las operaciones distinguen `export` de `restore` y el id lo genera el servidor; la sincronización de `wp-config.php` pasa a justo antes del SQL; `rollback` comprueba primero las tablas `old_`; `cleanup` no borra paquetes compartidos; la cabecera muestra `home` y `siteurl` y avisa si difieren; los enlaces de descarga tienen fallback PHP y Ajustes usa Post-Redirect-Get. Los paquetes detectados muestran icono de checksum y **Borrar este backup**.
- **Novedad 0.1.5 (comprobación no restrictiva):** la verificación SHA-256 ya no se calcula al subir, al listar paquetes ni en el `preflight` normal; solo se ejecuta si se marca «Verificación SHA-256 completa (opcional)», y aunque falle se convierte en aviso, nunca en bloqueo. En su lugar, **Analizar archivo** comprueba siempre la longitud del `.wpbk` frente al tamaño registrado y calcula el espacio libre (cuota real declarada en Ajustes o, si no hay, `disk_free_space()`), estimando `3 × tamaño del paquete + 128 MB` para extracción, copia de archivos y margen. Ambos resultados se muestran como avisos y **Iniciar restauración sigue habilitado**. El icono de los paquetes detectados muestra ahora tres estados: correcto, incorrecto o «SHA-256 no verificado».
- **Novedad 0.1.6:** el log de progreso baja automáticamente al final cada vez que se añade una línea (fases de restauración, limpieza, avisos y errores). Con 260 px de altura fija, antes las líneas nuevas quedaban fuera del área visible y parecía que el script se había detenido.
- **Novedad 0.2.1 (restauración fiable y endurecimiento):**
  - `RestoreEngine::import_sql_chunk()` descomprime `database.sql.gz` una vez a un `.sql` plano temporal y usa `fseek()` O(1) por lote (elimina el `gzseek()` O(n²) en restores grandes); el `.sql` se borra al terminar.
  - El separador de sentencias respeta comentarios `--`/`#`/`/* */`, comillas dobles `''`/`""`/backticks escapados y `\`; si una sentencia supera los 2 MB se siguen leyendo bloques hasta completarla (límite explícito de 64 MB con error, nunca truncado silencioso); `done` se decide por EOF real.
  - `SafeZip` valida todas las entradas antes de `extractTo()`: rechaza `../`, rutas absolutas Unix/Windows, NUL y symlinks. Se usa en el preflight y en `ensure_package_dir()`.
  - Endurecimiento: el token sin sesión exige `token_expires` futuro y no puede sobrescribir opciones por POST (usa las guardadas); descargas con `Cache-Control: private, no-store, no-cache, must-revalidate` y nombre tomado del estado; perfil de `.user.ini` validado; `.htaccess` con Apache 2.2/2.4; `uninstall.php` limpia capacidad y opción.
  - Integridad: fase `prefix` consulta `{$target}options`; `rollback()` restaura `wp-config.php` antes de tocar tablas y verifica el número de tablas renombradas; `keep` reasigna autores por lotes; `UrlRewriter` cubre URLs con barras escapadas (`https:\/\/...`); `INFORMATION_SCHEMA` usa `prepare()`.
  - Higiene: `Tools::remove_tree()` centralizado, cabecera `GPL-2.0-or-later`, `LICENSE` con texto GPL estándar, `languages/ariadne-backup-restore.pot`, CI de GitHub Actions y ZIP instalable sin `.github/`, `docs/` ni plantillas de repositorio.
- **Novedad 0.2.0 (bases grandes y descargas reanudables):**
  - `DatabaseExporter` lee cada tabla por bloques de 500 filas: usa la clave primaria cuando hay una sola columna (`WHERE pk > ? ORDER BY pk LIMIT N`) y `LIMIT/OFFSET` como respaldo. Las vistas del prefijo se omiten y se cuentan en `stats.views_skipped`. En una base con ~76.000 filas de `postmeta` (~156 MB) el pico medido fue ~148 MB y el SQL se reimportó con los mismos conteos en una BD temporal.
  - Se corrige el escape de valores con `%` (por ejemplo `post_name` con percent-encoding o URLs codificadas): se restaura el `%` que `wpdb::prepare()` sustituye por un hash temporal, porque el SQL se escribe directo al archivo y no pasa por el filtro `query` de WordPress.
  - `Ajax::stream_file()` soporta `HEAD`, `Accept-Ranges: bytes`, `Content-Length` cuando el servidor lo permite, `Range` de un tramo con `206 Partial Content`, `Content-Range`, sufijo (`bytes=-N`) y `416 Range Not Satisfiable`. `stream_file()` sigue siendo el mismo para paquetes y logs.
  - El enlace de descarga del paquete es una URL temporal firmada con HMAC-SHA256 (`expires` + `signature` sobre `id|filename|expires` con `wp_salt('auth')`), válida 24 h y solo para paquetes dentro de `ariadne-private/`. Se registra `admin_post_nopriv_ariadne_download_package` para que FDM/aria2c puedan abrir varias conexiones sin cookie de WordPress; el flujo con sesión + nonce sigue funcionando.
  - Pruebas: `HEAD`/GET/Range 0-99/sufijo -100/416/403 sin firma o alterada y reconstrucción con 4 rangos paralelos verificada por SHA-256; sintaxis PHP y JS OK.
- **Novedad 0.1.7 (exclusión automática con dos condiciones):** `FileCollector` omite un archivo solo si **①** mide 100 MB o más (`100 × 1024 × 1024` bytes) **y ②** su nombre termina en una extensión de paquete comprimido (`.wpress`, `.wpbk`, `.zip`, `.rar`, `.7z`, `.tar.gz`, `.tar.bz2`, `.tar.xz`, `.tgz`, `.gz`, `.bz2`, `.xz`). Antes se excluían todos los `.zip`/`.wpress` sin importar el tamaño y cualquier archivo de más de 100 MB sin importar el tipo; ahora se cumple la intersección de ambas condiciones. La lista de omitidos se guarda en `manifest.json` como `excluded_large_archives` (conteo, bytes y hasta 100 rutas) y se muestra al terminar la exportación. Cachés, logs, directorios `backups` y volcados `.sql` sueltos siguen excluyéndose por categoría.
- **No editar `$table_prefix` a mano antes de restaurar.** Si `wp-config.php` apunta a un prefijo sin tablas, WordPress entra en el instalador y el plugin ni siquiera puede cargarse: `admin-ajax.php` devuelve HTML y el navegador informa `parsererror` aunque el HTTP sea 200. Ariadne 0.1.1 evita eso sincronizando el archivo desde el preflight, mientras el backend sigue funcionando. Si ya se rompió, vuelve a poner en `wp-config.php` el prefijo que tenían las tablas para recuperar el acceso, y deja que el plugin haga el cambio.
- La fase de archivos no sobrescribe el propio plugin mientras se está restaurando.
- Los archivos excluidos por el recolector incluyen cualquier directorio llamado `cache`. Algunos plugins (por ejemplo WP-Optimize) guardan archivos required dentro de `cache`; si quedan activos tras la restauración pueden provocar un error crítico. Revisa los plugins de caché del sitio de origen antes de exportar. Desde 0.1.7, los paquetes comprimidos solo se omiten si además superan 100 MB; revisa `excluded_large_archives` en el manifiesto si echas algo en falta.

### Contraseñas, sesiones y «Recordarme» tras una restauración

- WordPress **no guarda contraseñas en texto plano**: en `wp_users.user_pass` guarda un hash. Ariadne copia esa columna dentro del SQL del `.wpbk`, pero nunca lee ni muestra contraseñas. El gestor de contraseñas del navegador es ajeno al plugin: solo rellena el formulario de acceso.
- **«Reemplazar usuarios»** restaura los hashes del sitio de origen. Por eso, al importar `wp_users`, las cookies de sesión dejan de ser válidas y el usuario se desconecta a mitad del proceso. Es esperado: el bucle de fases sigue funcionando con el token secreto de la operación (`wp_ajax_nopriv_ariadne_step`), no con la sesión administrativa. Después de entrar de nuevo hay que usar la contraseña que tuviera el sitio de origen en el momento del backup; si se olvidó, queda la recuperación por correo (requiere que el correo del sitio funcione).
- **«Mantener usuarios actuales»** reasigna autores por `user_login` y conserva los hashes del destino: es la opción recomendada para no perder el acceso ni desconectar a quien ya estaba dentro.
- Las cookies de WordPress se validan con las sales de `wp-config.php` (`AUTH_KEY`, `SECURE_AUTH_KEY`, `LOGGED_IN_KEY`, `NONCE_KEY` y sus variantes) **junto con el hash de la contraseña**. Si alguien regenera esas sales —por ejemplo al reconstruir `wp-config.php` desde `wp-config-sample.php`—, se cierran todas las sesiones y se invalidan los nonces de las páginas abiertas. Ariadne **no toca las sales**: su sincronización solo reescribe `$table_prefix` y deja copia del archivo original.
- La casilla **«Recordarme»** del formulario de acceso solo cambia la duración de la cookie (unos 14 días en lugar de cookie de sesión). No almacena la contraseña en WordPress ni la incluye en el backup. Si el hash cambió, una cookie antigua o un autocompletado con la contraseña vieja dejarán de funcionar; hay que iniciar sesión de nuevo con la contraseña vigente.

## 11. Banco de pruebas

El pulido se hará con sitios pequeños de otros dominios, sin importancia crítica:

1. Sitio pequeño A → exportar `.wpbk` → importar en `localhost`.
2. `localhost` → exportar `.wpbk` → importar en sitio pequeño B.
3. Probar ambos prefijos (distinto e igual), con URL con/sin `www`, en raíz y en subdirectorio.
4. Probar los dos modos de usuarios y la herramienta de refactorización de prefijo.
5. Solo después de esa validación, llevar el plugin a sitios grandes.

Cada prueba debe registrar: tamaño del sitio, prefijos origen/destino, número de tablas, usuarios antes/después, resultados de integridad y salida de la verificación HTTP.

## 12. Documentación y continuidad

- El código fuente y la documentación viven en este repositorio. Los ZIP instalables y sus `.sha256` se publican como archivos adjuntos de las [versiones de GitHub](https://github.com/LogoJorge/ariadne-backup-restore/releases), no como parte del historial del código.
- `docs/FUNCIONALIDADES.md` es el inventario de funciones con ID `F-NN`, estado y versión. Es el esquema que deben copiar las propuestas.
- `docs/PROPUESTA-FUNCION.md` y `.github/ISSUE_TEMPLATE/nueva-funcionalidad.yml` permiten proponer funciones con los mismos campos. Los errores van aparte (`docs/PROPUESTA-ERROR.md`).
- `CONTRIBUTING.md` fija el flujo de propuestas, pruebas, versiones y publicación de ZIP/SHA-256.
- `CHANGELOG.md` enlaza cada versión con las fichas afectadas y guarda el SHA-256 del ZIP publicado.
