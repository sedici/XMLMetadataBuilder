# XML Metadata Builder para OJS 3.5

Plugin genérico que enriquece **automáticamente** el JATS de cada publicación con los metadatos de OJS, siguiendo el perfil SciELO/SPS. No tiene interfaz de usuario.

## Qué XML enriquece

Solo el **JATS de la publicación** de OJS 3.5: el archivo que se sube en *Publicación → JATS* (`SubmissionFile` con `fileStage = SUBMISSION_FILE_JATS`, asociado a la publicación).

Si la publicación no tiene archivo subido, OJS muestra un JATS generado al vuelo por `jatsTemplate`; ese no se toca.

Ese archivo es la única fuente del XML: docxConverter guarda ahí el resultado de la conversión, Texture lo edita y JATSParser y el adaptador a SciELO lo leen. El plugin no depende de ellos ni ellos de él: se entera de los cambios por los hooks de OJS.

## Cuándo se enriquece

| Momento | Hook | Qué hace |
|---|---|---|
| Se sube o se crea el JATS de la publicación (panel JATS, docxConverter) | `SubmissionFile::add` | Reemplaza el `<front>`, completa los `<front-stub>` de las traducciones y guarda el resultado como nueva revisión del mismo archivo |
| Se reemplaza el contenido del JATS (docxConverter, Texture) | `SubmissionFile::edit` | Vuelve a enriquecer al final de la petición |
| Se editan metadatos o autores (antes de publicar) | `Publication::edit`, `Author::add/edit/delete` | Vuelve a enriquecer al final de la petición, cuando los cambios ya están guardados |
| Se programa o publica | `Publication::publish` | Vuelve a enriquecer con los metadatos definitivos y genera o actualiza la galerada XML |
| Se crea una versión nueva | `Publication::add` + `Publication::version` | Core copia el XML a la versión nueva; esa copia no se toma como una subida. Cuando la versión ya está armada, el plugin copia las imágenes (core no las copia), enriquece la copia y lo registra como copia a la versión nueva |

Los hooks de edición (también `SubmissionFile::edit`) corren antes de que OJS guarde los cambios (y las afiliaciones se guardan dentro del update del autor), por eso el enriquecimiento se hace al final de la petición. Varios cambios en una misma petición producen un solo enriquecimiento. Reordenar autores no dispara ningún hook de OJS: el orden se actualiza en la próxima edición o al publicar.

El panel JATS carga el contenido al abrir la sección: después de editar metadatos hay que volver a entrar a la sección para ver el cambio.

- Si el contenido no cambia, no se crea una revisión nueva.
- Las revisiones que escribe el propio plugin no vuelven a disparar el enriquecimiento.
- Si el enriquecimiento falla (por ejemplo, XML mal formado), se registra en el log de PHP y el archivo queda como estaba. Nunca bloquea la subida ni la publicación.
- Cada enriquecimiento deja una entrada en el historial de actividad del envío.

## Qué se escribe

El plugin solo reescribe metadatos: el `<front>` del artículo principal (`/article/front`) y el `<front-stub>` de cada traducción. El `<body>`, el `<back>` y el cuerpo de los `sub-article` no se tocan. El artículo principal se selecciona siempre con XPath absoluto, nunca con `//front` o `getElementsByTagName()`, que también encontrarían elementos de las traducciones.

- Si no hay `<front>`, se inserta antes de `/article/body`, si no de `/article/back`, si no del primer `sub-article`, si no al final.
- `counts` (figuras, tablas, ecuaciones, referencias) cuenta solo el artículo principal.
- Las imágenes del documento (`<graphic>` e `<inline-graphic>`, también las de las traducciones) son archivos dependientes del JATS, pero no se listan como `<supplementary-material>`: solo los dependientes cuyo nombre no aparece en ningún `xlink:href`.

## Traducciones (`sub-article`)

Las traducciones van dentro del mismo JATS como `<sub-article article-type="translation" xml:lang="xx">`, después del `<back>` del principal. Para cada una, el plugin genera un `<front-stub>` con los metadatos de OJS en ese idioma, como en las muestras de SciELO PS:

```xml
<sub-article article-type="translation" id="s1" xml:lang="en">
  <front-stub>
    <article-categories>…sección en inglés…</article-categories>
    <title-group><article-title>…</article-title><subtitle>…</subtitle></title-group>
    <contrib-group>…mismos autores, xref a aff3, aff4…</contrib-group>
    <aff id="aff3"><label>1</label>…afiliación en inglés si existe…</aff>
    <abstract>…</abstract>
    <kwd-group kwd-group-type="author" xml:lang="en">…</kwd-group>
  </front-stub>
  <body>…</body>
</sub-article>
```

- El `xml:lang` (2 letras) se pasa al primer locale de la publicación o de la revista con ese prefijo (`pt` → `pt_BR`), prefiriendo el que tiene título.
- Si la publicación no tiene título en ese idioma, el `<front-stub>` existente se deja como está.
- No se repiten fechas, volumen, número, páginas ni permisos: valen los del `<front>` principal.
- Los autores son los mismos del principal, con el nombre en ese idioma si lo tienen. Las afiliaciones llevan el nombre en ese idioma si existe.
- Los ids de las `aff` son únicos en todo el archivo (`aff` + el siguiente entero libre); los labels se numeran desde 1 dentro de cada `<front-stub>`. Enriquecer dos veces da el mismo XML.
- En el `<front>` principal ya no van `trans-title-group`, `trans-abstract` ni `kwd-group` de los idiomas que tienen su `<front-stub>`; los demás idiomas siguen como antes.

## Galerada XML

Como en OJS 3.3 y 3.4, el plugin puede publicar el XML como galerada (etiqueta "XML", visible con Lens). Se activa por revista en *Ajustes → Sitio web → Módulos → XML Metadata Builder → Ajustes* y viene **activado por defecto**.

- Se genera al programar o publicar, a partir del JATS enriquecido de la publicación, con sus imágenes como archivos dependientes.
- En la galerada, los `xlink:href` con espacios se pasan a `%20` para que Lens encuentre las imágenes; el JATS de la publicación conserva los nombres originales.
- La galerada del plugin se reconoce porque su archivo tiene como origen (`sourceSubmissionFileId`) el JATS de la publicación. Las galeradas que se suben a mano no se tocan.
- Al crear una versión, OJS clona las galeradas apuntando al archivo de la versión anterior. Al publicar la versión nueva, el plugin le asigna un archivo propio y la versión anterior no cambia.
- Si se desactiva el ajuste, las galeradas ya generadas se mantienen.

## Componentes

```
XMLMetadataBuilderPlugin.php        Registro de hooks
classes/JatsEnrichmentService.php   Localiza el JATS de la publicación, lo reescribe y copia dependientes
classes/XMLMetadataProcessor.php    Reemplaza el <front> y genera los <front-stub> (enrichDom no depende de OJS)
classes/JatsDocument.php            Operaciones de DOM sobre el JATS (XPath absoluto, ids, imágenes), sin OJS
classes/MetadataExtractor.php       Lee los metadatos de OJS de la publicación, por idioma
classes/XmlGalleyService.php        Genera y mantiene la galerada XML a partir del JATS
classes/JATSBuilder.php             Construye el <front> y los <front-stub> (perfil SciELO/SPS)
XMLMetadataBuilderSettingsForm.php  Ajustes por revista (galerada XML)
classes/CountryMapper/              Códigos ISO 3166 de país
```

## Pendiente

- Acción "Restaurar revisión anterior del JATS" (OJS guarda el historial en `submission_file_revisions`, pero no ofrece cómo volver a una revisión).
- ROR de las afiliaciones: se extrae pero todavía no se escribe en el XML.

## Instalación

Copiar en `plugins/generic/XMLMetadataBuilder` y habilitarlo en *Ajustes → Sitio web → Módulos*.
