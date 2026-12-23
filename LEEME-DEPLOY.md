# Deploy de Ariadne Backup & Restore 0.2.1

**Ubicación:** el código fuente y la documentación viven en el repositorio. Los ZIP instalables y sus `.sha256` se distribuyen como archivos de cada [versión de GitHub](https://github.com/LogoJorge/ariadne-backup-restore/releases).

Paquete instalable para probar **producción → localhost** y **localhost → producción**; **usa la revisión 0.2.1**.

Descarga el ZIP de la versión elegida en GitHub Releases. El ZIP contiene la carpeta `ariadne-backup-restore/`, lista para subir desde **Plugins → Añadir nuevo → Subir plugin** (o **Reemplazar la versión actual**).

La versión adjunta es 0.1.7. Verifica el archivo `.sha256` incluido en los
assets de la Release antes de instalarlo.

Licencia: GNU GPL-2.0-or-later. El README del plugin indica el alcance de
soporte y garantía.

## Protección de paquetes

Los `.wpbk` pueden contener la base de datos y archivos privados del sitio.
Conserva esos archivos en un almacenamiento no público y restaura solo paquetes
confiables. Ariadne crea un `.htaccess` en `wp-content/ariadne-private/`, pero
Nginx no lo interpreta: en Nginx, configura una denegación de acceso a esa ruta
en el servidor antes de usar el plugin. Si no tienes acceso a esa configuración,
no guardes paquetes sensibles en ese directorio.

## Novedades de 0.2.1

- Importador SQL con `.sql` plano temporal (sin gzseek O(n²)), parser con comentarios/comillas dobles y sentencias >2 MB sin truncado silencioso.
- Extracción Zip Slip validada, opciones congeladas en el bucle sin sesión, descargas privadas sin caché, prefijo/rollback reforzados y `keep` por lotes.
- `LICENSE` estándar GPL, `.htaccess` Apache 2.2/2.4, `uninstall.php`, CI y ZIP limpio.

## Novedades de 0.2.0

- Exportación SQL por bloques (clave primaria o `LIMIT/OFFSET`), omisión de vistas y conservación de `%` literal; probado con la base grande de `contextonatural` local.
- Descarga con `Range`/206, reanudación, `HEAD` y URL temporal firmada de 24 h para FDM/aria2c.

## Novedades de 0.1.7 frente a 0.1.6

1. **Exclusión automática con dos condiciones (AND):** al crear un backup se omite un archivo solo si **①** mide **100 MB o más** (`100 × 1024 × 1024` bytes) **②** y es un **paquete comprimido**: `.wpress`, `.wpbk` (extensión de Ariadne), `.zip`, `.rar`, `.7z`, `.tar.gz`, `.tar.bz2`, `.tar.xz`, `.tgz`, `.gz`, `.bz2`, `.xz`. Un JPG de 500 MB **se incluye**; un ZIP de 2 MB **se incluye**. Se usa `filesize()` real, no el nombre.
2. **Antes era OR y ahora es AND:** la revisión anterior excluía cualquier `.zip`/`.wpress` sin importar tamaño y cualquier archivo >100 MB sin importar tipo. Se corrige para no perder adjuntos grandes del sitio ni paquetes pequeños necesarios.
3. **Constancia en el paquete:** `manifest.json` incluye `excluded_large_archives` con conteo, bytes y hasta 100 rutas; al terminar la exportación el panel muestra «Paquetes comprimidos omitidos por superar 100 MB: N (X bytes)». No cambia el orden de fases ni la restauración.
4. **Exclusiones por categoría intactas:** `cache`, `logs`, `upgrade`, `backups`, `node_modules` y los `.sql`/`.log` sueltos se siguen excluyendo sin aplicar el umbral.
5. **Probado con archivos dispersos (sparse) de 100–200 MB:** se verificaron 10 casos (6 comprimidos grandes excluidos, 2 no comprimidos grandes incluidos, 2 comprimidos pequeños incluidos) y una recopilación real donde se copiaron los pequeños y se omitieron los seis grandes. Sin errores de sintaxis PHP ni JS.

## Novedades de 0.1.6 frente a 0.1.5

1. **El log baja solo:** cada línea nueva —fases, limpieza, avisos o errores— deja visible la última mediante `scrollTop = scrollHeight` (`appendLog()` / `writeLog()` en `assets/js/admin.js`). Antes el `<pre>` de 260 px se quedaba arriba y parecía que el proceso se había colgado.
2. **Nota sobre contraseñas en el panel:** junto al selector **Usuarios** se explica que «Reemplazar» trae los hashes del backup y cierra las sesiones abiertas, que «Mantener» conserva las contraseñas del destino y que «Recordarme» solo alarga la cookie sin guardar contraseñas.
3. **Sin cambios en el motor ni en las fases:** sigue intacto el orden `preflight → preserve → sql → prefix → users → urls → files → verify → done`. Solo cambia JS de interfaz, un texto de ayuda y la documentación.
4. **Verificado en local:** se forzó un log de 789 px con contenido de 40 líneas dentro de un contenedor de 284 px; el desplazamiento quedó en 505 px, exactamente al final (`scrollTop + clientHeight = scrollHeight`). Sin errores de consola propios; el único 400 fue provocado a propósito con un id de operación inexistente.

## Novedades de 0.1.5 frente a 0.1.4

1. **Verificación SHA-256 opcional:** ya no se calcula al subir, al listar paquetes ni en el preflight normal. Hay una casilla «Verificación SHA-256 completa (opcional)», desactivada por defecto. Si se activa y falla, Ariadne lo convierte en aviso: **no bloquea** la restauración.
2. **Aviso de longitud del archivo:** al analizar se compara el tamaño actual del `.wpbk` con el registrado al subirlo o elegirlo. Si cambió, se avisa de posible subida truncada, pero se continúa.
3. **Aviso de espacio libre:** antes de restaurar se calcula el espacio disponible (cuota real declarada en Ajustes o `disk_free_space()` si no hay cuota) y se estima `3 × tamaño del paquete + 128 MB` para extracción, copia de archivos y margen. Si no llega, es un aviso, no un freno.
4. **Icono de paquetes con tres estados:** «Checksum correcto», «Checksum incorrecto» y «SHA-256 no verificado». El listado ya no recorre paquetes de 200 MB en hosting compartido.
5. **Sin cambios en las fases de restauración:** el orden `preflight → preserve → sql → prefix → users → urls → files → verify → done` sigue intacto. Solo se cambió lo que ocurría antes de `Iniciar`.
6. **Verificado en local:** panel 0.1.5, casilla y avisos visibles, `preflight_ok = 1` con verificación activada y sin errores propios en consola.

## Novedades de 0.1.4 frente a 0.1.3

1. **Borrar este backup:** cada `.wpbk` detectado tiene su botón de borrado con confirmación. No se puede borrar un paquete referenciado por una restauración reciente.
2. **Icono de checksum:** cada fila indica si `checksums.sha256` es correcto. Se comprueba leyendo el ZIP directamente, sin extraer 200 MB; si es incorrecto, avisa antes de usar el paquete. **En 0.1.5 este chequeo dejó de ser automático** y pasó a ser opcional.
3. **Ya no se va a otro sitio por las URLs:** el manifiesto guarda `home` y `siteurl` de origen; en destino se generan pares para ambos, con y sin barra final y ordenados por longitud (subcarpetas). La cabecera muestra `home` y `siteurl` y avisa si difieren. El loopback final prueba `site_url()`, no `home_url()`.
4. **Fallo de lógica corregido:** **Reanudar** pregunta al servidor por la fase guardada en vez de forzar `sql`, por lo que ya no salta `preserve` ni la sincronización de `wp-config.php`. «Iniciar» exige haber pulsado **Analizar archivo**. Los pares también se calculan dentro del motor.
5. **Operaciones coherentes:** las operaciones llevan `kind` (`export`/`restore`), el id lo genera siempre el servidor y el token caduca a las 24 horas.
6. **Rollback y limpieza seguros:** revertir comprueba primero que existan las tablas `old_` y desactiva **Limpiar** (son la única copia). La limpieza no borra paquetes detectados, solo los subidos para esa operación.
7. **Detalles de interfaz:** al usar un paquete detectado se limpian URL, fecha y pares anteriores; los enlaces de descarga funcionan aunque falle el JS; Ajustes guarda con Post-Redirect-Get.
8. **`wp-config.php` se sincroniza justo antes del SQL**, no en el preflight: si falla la preservación de tablas, el prefijo queda intacto.

## Novedades de 0.1.3 frente a 0.1.2

1. **No vuelvas a subir lo que ya está en el servidor:** al abrir **Ariadne Backup → Restaurar backup** se listan automáticamente los `.wpbk` que ya hay en `wp-content/ariadne-private/uploads/`, `backups/` y `packages/`, con tamaño, fecha, origen y SHA-256.
2. **«Usar este archivo»:** crea una operación de restauración nueva apuntando al paquete detectado, con su token y su hash, sin transferir el archivo. Después pulsa **Analizar archivo** y sigue el flujo de siempre.
3. **Seguridad:** solo se pueden usar archivos cuyo `realpath()` esté dentro de `ariadne-private/` y termine en `.wpbk`. El listado cachea el SHA-256 por tamaño y fecha de modificación para no recalcularlo en cada visita.
4. **Cero confusión con la subida vieja:** al elegir un paquete detectado se limpia el selector de archivo y la barra de subida marca 100 % con el mensaje «Paquete detectado en el servidor; no hace falta volver a subirlo».

## Novedades de 0.1.2 frente a 0.1.1

1. **Arreglado el falso «El paquete no trae checksums.sha256»:** al pulsar **Iniciar restauración** sin haber pulsado **Analizar archivo** en esa misma carga de página, el estado no tenía `extract_dir` y la fase `preflight` buscaba el checksum con una ruta vacía (raíz), culpando al `.wpbk`. Ahora la fase vuelve a extraer el paquete desde `wp-content/ariadne-private/uploads/` y continúa.
2. **Diagnóstico real:** si falta el archivo, el error dice la ruta revisada y recuerda analizar el archivo.
3. **Freno en el navegador:** si no hay archivo subido, **Iniciar restauración** muestra «Primero sube el archivo .wpbk…» en vez de «Operación no encontrada».
4. **El `extract_dir` se guarda antes de verificar**, para que un fallo de análisis no deje a la operación sin ruta de trabajo.

## Novedades de 0.1.1 frente a 0.1.0

1. **Cuota real de espacio:** en **Ajustes → Espacio libre real de la cuenta (GB)** se declara el valor de cPanel. Ese valor gobierna las alertas, la comprobación antes de exportar y el aviso de subida en el navegador. La fila del volumen del servidor (`disk_free_space`) ahora dice **Informativo** y ya no marca `BAJO`: en hosting compartido no refleja la cuota del usuario.
2. **Sincronización de `wp-config.php`:** en **Restaurar backup**, el campo «Prefijo destino» ya no exige que coincida a mano. La casilla «Actualizar wp-config.php automáticamente si el prefijo cambia» viene marcada; si el prefijo elegido difiere, Ariadne reescribe `$table_prefix` (desde 0.1.4, justo antes del SQL), guarda una copia del archivo en `wp-content/ariadne-private/` y **Revertir** restaura tanto tablas como configuración.
3. **Freno al desajuste:** si el prefijo no coincide y la casilla está desmarcada, el preflight se detiene con el motivo en vez de iniciar una restauración que termina en la pantalla de instalación de WordPress (`parsererror` con HTTP 200).
4. **Preservación correcta:** las tablas anteriores se renombran desde el prefijo real que había antes del cambio, no desde el prefijo destino.

**Importante:** no edites `$table_prefix` en cPanel antes de restaurar. Si `wp-config.php` apunta a un prefijo sin tablas, WordPress se abre en el instalador y el plugin no puede ni cargarse. Para recuperar un sitio ya roto, devuelve a `wp-config.php` el prefijo que tenían las tablas, entra al backend y deja que Ariadne haga el cambio.

## Requisitos

- WordPress 6.0 o superior.
- Extensión PHP `zip` activa.
- `wp-content` escribible: el plugin crea `wp-content/ariadne-private/`.
- No necesita FTP, WP-CLI ni scripts públicos.
- Para importar, el servidor de destino debe permitir subir un archivo de una pieza.

## Lo que cambia respecto a la versión anterior

1. **Logo** en la cabecera y en el icono del menú.
2. **Crear backup y Restaurar backup son dos pantallas separadas**: el resumen tiene dos tarjetas independientes y los submenús ya no mezclan ambas operaciones.
3. **No se pregunta el destino al crear el backup**: el `.wpbk` guarda la URL de origen; al restaurar se detecta y se propone reescribirla a la URL de este sitio. Sirve igual para producción → localhost, localhost → producción, dominio → dominio y localhost → otra carpeta.
4. **Descarga corregida**: se eliminó el `Content-Length` que provocaba `ERR_INVALID_RESPONSE` en algunos servidores con compresión o salida previa. La descarga se limpia y transmite por bloques.
5. **Reescritura de URLs en el destino**: por fases y con datos serializados seguros (sin hidrar objetos). Se puede ajustar el par en «Ajustar pares de URLs manualmente».
6. **Modo mantenimiento** mientras se sustituyen tablas; se retira antes de la verificación HTTP.
7. **Log descargable** de cada operación, con enlace en exportación y restauración.
8. **Progreso real** y errores AJAX con HTTP, estado y respuesta real. La subida tiene un reintento cuando falla la red o el servidor devuelve 5xx.
9. **Panel de `php.ini` al principio de todas las pantallas**: tabla con valor actual, mínimo recomendado y estado, alerta roja si cualquier valor está por debajo, y acciones para copiar, descargar o aplicar `.user.ini` (solo si el SAPI es PHP-FPM/CGI, con copia de seguridad).
10. **Mejoras parciales de esta revisión**: archivo diario `backups/<slug>-YYYY-MM-DD.wpbk` que se sobrescribe el mismo día, con una sola retención `.bak`; fecha y hora visibles al terminar la exportación y al analizar un paquete; **Limpiar exportaciones** con confirmación `LIMPIAR`; y alerta de espacio libre con comprobación real antes de generar el paquete.
11. **Assets con versión de archivo**: el JS y el CSS se encolan con `filemtime`, así una actualización del plugin no sirve código en caché al operador.
12. **SVG existentes**: Ariadne muestra los `.svg`/`.svgz` ya presentes en `uploads` con sus dimensiones reales, aunque el sitio de destino no tenga un plugin SVG de terceros. No habilita subida de SVG, no cambia los MIME permitidos y no incluye sanitizador.

## Instalación (en ambos extremos)

Instala y activa el mismo ZIP:

1. Sitio pequeño de producción.
2. `localhost` de destino.

Tras activar, debe aparecer el menú **Ariadne Backup** con el logo.

### Ajustar cPanel antes de importar

En cPanel → **Selector de versión de PHP** → **Opciones de PHP**, sube estos valores según el tamaño del `.wpbk`:

| Tamaño del sitio | upload_max_filesize | post_max_size | memory_limit | max_execution_time | max_input_time |
|---|---|---|---|---|---|
| Pequeño (hasta ~50 MB) | 128M | 160M | 256M | 300 | 300 |
| Mediano (hasta ~250 MB) | 512M | 640M | 768M | 600 | 600 |

`post_max_size` debe ser mayor que `upload_max_filesize`. Si el archivo excede el límite, el plugin lo detecta en el navegador y en el servidor y explica qué variable cambiar. Para sitios más grandes, comprime primero los uploads o usa otra vía de transferencia; en v1 no hay fragmentos.

## Prueba A: producción → localhost

### 1. En el sitio de producción

1. **Ariadne Backup → Crear backup**. Arriba dice `https://sitio-pequeno.tld → <archivo .wpbk>`. No hay campo de destino.
2. Marca los **plugins** que deben viajar. Todo lo demás está en avanzadas con valores por defecto.
3. Antes de pulsar, revisa el aviso de espacio libre. Si el servidor no tiene sitio para staging, ZIP y retención, el botón devolverá el motivo real con las cifras.
4. Pulsa **Generar paquete .wpbk**. La barra avanza por fases; al terminar aparecen **Descargar**, la fecha y hora del paquete y **Descargar log**.
5. En la tabla «Paquetes guardados en el servidor» verás el paquete vigente y, si ya habría otro, su `.bak`. Descarga el `.wpbk` y anota el SHA-256 mostrado.

Si generas dos paquetes el mismo día, el segundo sobrescribe al vigente y el primero pasa a `.bak`. **Limpiar exportaciones** borra stages, temporales, estados huérfanos y retenciones antiguas, pero nunca el paquete vigente.

### 2. En localhost

1. Comprueba en **Ajustes** que los límites de subida son suficientes; si no, ajusta cPanel y reinicia PHP.
2. **Ariadne Backup → Restaurar backup**. Arriba dice `<archivo .wpbk> → http://localhost/misitio`.
3. Selecciona el `.wpbk`. La barra muestra el progreso real de la subida; al terminar aparece el SHA-256.
4. Confirma que coincide con el anotado.
5. Pulsar **Analizar archivo**. En «Origen y destino» deben aparecer la URL declarada en el paquete (su `home`, y `siteurl` si difiere), `http://localhost/misitio` como destino y la fecha/hora del paquete. Los pares se rellenan solos y se pueden cambiar en avanzadas.
6. **Prefijo destino**: déjalo como aparece (el que ya tenga `localhost`, ej. `wp_`). Si lo cambias, mantén marcada «Actualizar wp-config.php automáticamente si el prefijo cambia» y no edites el archivo a mano.
7. **Usuarios**: `Reemplazar usuarios del backup` por defecto. `Mantener usuarios actuales` solo si quieres conservar los accesos locales.
8. Pulsar **Iniciar restauración**. Aparecerá la fase `urls` entre usuarios y archivos.
9. Revisar el informe: `siteurl`, `home`, posts, usuarios, `user_roles`, HTTP 200 y la URL del loopback.
10. Usa **Descargar log** si algo no cuadra.

Si algo falla: **Revertir**. La restauración conserva las tablas anteriores como `prefijo_old_*`.

Si todo funciona: escribe `LIMPIAR` cuando el plugin lo pida. Eso borra las tablas `*_old_*` y los temporales.

## Prueba B: localhost → producción

Igual, pero al analizar el archivo en producción verás:

```text
origen: http://localhost/misitio → destino: https://sitio-pequeno.tld
```

No hay que escribir la URL en el exportador. Si necesitas otro destino (por ejemplo `localhost/copia-pruebas`), cambia el par en «Ajustar pares de URLs manualmente» antes de iniciar.

Hazlo solo en un sitio pequeño sin importancia crítica. El flujo es idéntico; el plugin no distingue si el origen es local o remoto.

## Qué registrar en cada prueba

- Tamaño del sitio y número de tablas.
- Prefijo de origen y de destino, distintos e iguales.
- Si había `www` o subdirectorio.
- Estrategia de usuarios elegida.
- Límites de `upload_max_filesize` y `post_max_size` en destino.
- Resultado del preflight.
- SHA-256 de subida.
- Posts, usuarios y `siteurl` después de restaurar.
- Resultado de HTTP 200 y URL del loopback.
- Resultado de la fase `urls` (cuántos valores se reescribieron).
- Porcentajes alcanzados y si hubo algún error AJAX con su código HTTP.
- Si `.maintenance` apareció y desapareció correctamente.
- Si se usó Revertir o Limpiar.

## Límites conocidos de 0.1.4

- El exportador incluye las tablas con el prefijo de WordPress (`$wpdb->prefix`). Si el sitio tiene tablas personalizadas con otro prefijo, aún no se incluyen.
- Los `INSERT` se generan en bloques de 20 filas; el importador lee el gzip en bloques de 2 MB.
- La restauración de archivos **sobrescribe** los archivos incluidos en el paquete.
- La refactorización de prefijo independiente solo tiene vista previa; la ejecución está pendiente.
- No hay programación de backups ni FTP en esta versión.
- La subida no se reanuda: si se corta, hay que volver a seleccionar el archivo.

## Reprocesar una prueba

Si una prueba falla, no parches el sitio a mano: vuelve a generar el `.wpbk` desde el origen, repite la subida y usa **Revertir** antes de intentarlo de nuevo.

## Historial de validación

Las versiones anteriores se probaron en instalaciones locales de ensayo. Las
pruebas incluyeron exportación y restauración por fases, cambio de prefijo,
reescritura de URLs, rollback, limpieza de retenciones y visualización de SVG
existentes. En 0.1.7 se verificaron los límites de exclusión de paquetes
comprimidos con archivos de prueba dispersos y la sintaxis de PHP/JavaScript.

Estas pruebas no sustituyen una validación en el entorno de cada operador.
Realiza primero una restauración de ensayo y conserva una copia independiente
del sitio antes de usar el plugin en producción.
