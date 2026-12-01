# Plantilla: proponer una funcionalidad nueva

Copia el bloque siguiente tal cual, cambia `F-NN` por el primer ID libre del
`docs/FUNCIONALIDADES.md` (ahora mismo `F-22`; F-17 a F-21 están reservados al
backlog) y rellena los huecos. **Usa los mismos nombres de campo que una ficha vigente**: así tu
propuesta puede convertirse en ficha del catálogo sin reescribirla.

```md
### F-NN · <nombre de la función propuesta>

- **Estado:** propuesta · **Autor:** <nombre o @usuario> · **Fecha:** <AAAA-MM-DD>
- **Problema:** <qué problema real resuelve; un caso concreto mejor que una idea general>
- **Comportamiento propuesto:** <qué ve y qué hace el usuario, paso a paso>
- **Entradas / controles:** <opciones del panel, archivos, parámetros>
- **Reglas y límites:** <umbrales, AND/OR, exclusiones, qué NO debe hacer>
- **Salidas / efectos:** <qué se guarda, dónde y en qué formato>
- **Fichas afectadas:** <F-01, F-05…; o «ninguna»>
- **Compatibilidad:** <¿cambia el formato `.wpbk`? ¿rompe paquetes o restauraciones antiguas?>
- **Alternativas descartadas:** <y por qué>
- **Prueba de aceptación propuesta:** <cómo se demostraría que funciona>
- **Licencia:** GNU GPL-2.0-or-later
```

## Antes de publicar la propuesta

1. Busca en `docs/FUNCIONALIDADES.md` si ya existe algo parecido, aunque esté en backlog.
2. Si es un fallo de algo que ya existe, usa `docs/PROPUESTA-ERROR.md` en lugar de esta plantilla.
3. Abre una incidencia en GitHub con la plantilla **Nueva funcionalidad**: ya trae estos campos.
4. Si la propuesta se acepta, el ID se mantiene y el estado pasa a `vigente` en la versión que la incluya.
5. El código debe respetar `docs/CONTRATO-INTERNO.md`. Si la idea lo contradice, explica en la propuesta qué regla hay que cambiar y por qué.

## Backlog ya conocido

Estas funciones están propuestas pero **no implementadas**: F-17 (mezcla de usuarios),
F-18 (FTP/SFTP), F-19 (programación), F-20 (restauración parcial) y F-21
(`engine/` versionado dentro del `.wpbk`). Si quieres retomar una, copia su ficha
del catálogo y añade el caso de uso concreto que la justifica.
