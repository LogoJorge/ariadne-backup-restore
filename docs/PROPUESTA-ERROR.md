# Plantilla: informar de un error

Los errores **no** se mezclan con las propuestas de funciones. Si algo que ya
está documentado no se comporta como dice su ficha, abre una incidencia con este
formato y enlaza el ID (`F-NN`) correspondiente.

```md
## Error en F-NN · <nombre de la funcionalidad>

- **Versión del plugin:** <por ejemplo 0.1.7>
- **Estado del catalogo:** <lo que dice docs/FUNCIONALIDADES.md que debería pasar>
- **Lo que ocurrió:** <comportamiento real, sin interpretaciones>
- **Cómo reproducirlo:** <pasos numerados desde el panel de WP-Admin>
- **Entorno:** <WP, PHP, hosting compartido o propio, tamaño aproximado del sitio>
- **Mensaje real:** <HTTP, estado y texto del error AJAX o del log; nunca «error genérico»>
- **Captura o log:** <ruta o descripción de lo adjuntado>
- **¿Afecta a la BD o al paquete?:** <sí/no y por qué>
```

## Reglas

1. No pegues contraseñas, tokens, cookies ni rutas de credenciales. Si el log las contiene, ocúltalas antes de publicar.
2. Adjunta el log descargable del panel cuando el fallo ocurra durante una fase.
3. Si el error viene de una regla de `docs/CONTRATO-INTERNO.md`, indícalo: puede ser necesario corregir el contrato y el código en la misma revisión.
