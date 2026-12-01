# Cómo contribuir

Gracias por tu interés en Ariadne Backup & Restore. Las contribuciones se
publican bajo **GNU GPL-2.0-or-later**, la misma licencia del plugin.

## Proponer cambios

1. Revisa `docs/FUNCIONALIDADES.md` y `docs/CONTRATO-INTERNO.md`.
2. Para una función nueva, abre una incidencia con la plantilla **Nueva
   funcionalidad**. Para un fallo, usa la plantilla **Error**.
3. No incluyas contraseñas, tokens, cookies, copias de bases de datos ni datos
   identificables de sitios en incidencias o pull requests.

## Antes de enviar un pull request

1. Ejecuta `php -l` en todos los archivos PHP y `node --check
   assets/js/admin.js`.
2. Actualiza la documentación y `CHANGELOG.md` cuando corresponda.
3. Describe las pruebas realizadas y las limitaciones conocidas. Las pruebas
   que restauran una base de datos deben hacerse en un sitio de ensayo.
4. No incluyas paquetes `.wpbk`, credenciales ni datos de sitios reales.

Las versiones instalables se adjuntan a [GitHub
Releases](https://github.com/LogoJorge/ariadne-backup-restore/releases), junto
con el archivo `.sha256` de cada ZIP.
