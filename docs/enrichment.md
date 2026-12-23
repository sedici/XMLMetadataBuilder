# How the JATS XML is enriched

The plugin works on the JATS XML of the publication: the `SubmissionFile` with `fileStage = SUBMISSION_FILE_JATS`. It does not depend on the plugins that write that file; it finds out about changes through OJS hooks.

## Hooks

| Event | Hook | Action |
|---|---|---|
| The file is added | `SubmissionFile::add` | Enriches it |
| Its content is replaced | `SubmissionFile::edit` | Enriches it at the end of the request |
| Metadata or authors change before publication | `Publication::edit`, `Author::add`, `Author::edit`, `Author::delete` | Enriches it at the end of the request |
| Scheduled or published | `Publication::publish` | Enriches it with the final metadata and updates the XML galley |
| New version | `Publication::add`, `Publication::version` | Copies the images, which OJS does not copy, and enriches the copy once the version is complete |

Edit hooks run before OJS saves the data, and affiliations are saved during the update of the author. That is why the file is enriched at the end of the request. Several changes in one request produce a single revision.

- If the content does not change, no revision is created.
- Revisions written by the plugin do not trigger it again.
- If it fails, for example because the XML is malformed, the error is written to the PHP log and the file is left as it was.

## Main article

`/article/front` is replaced. If there is none, it is inserted before `body`, `back` or the first `sub-article`, whichever comes first. The main article is always selected with an absolute XPath: `//front` or `getElementsByTagName()` would also find elements of the translations.

- `counts` only includes the main article.
- Images used in a `<graphic>` or `<inline-graphic>` are not listed as `<supplementary-material>`. Other dependent files are.

## Translations

Each `<sub-article article-type="translation">` gets a `<front-stub>` with the OJS metadata in its language:

```xml
<sub-article article-type="translation" id="s1" xml:lang="en">
  <front-stub>
    <article-categories>...</article-categories>
    <title-group><article-title>...</article-title></title-group>
    <contrib-group>...</contrib-group>
    <aff id="aff3"><label>1</label>...</aff>
    <abstract>...</abstract>
    <kwd-group kwd-group-type="author" xml:lang="en">...</kwd-group>
  </front-stub>
  <body>...</body>
</sub-article>
```

- `xml:lang` is matched with the first locale of the publication or the journal with that prefix (`pt` matches `pt_BR`). A locale with a title is preferred.
- If the publication has no title in that language, the existing `<front-stub>` is kept.
- Dates, volume, issue, pages and permissions are not repeated.
- Names and affiliations are written in that language when OJS has them.
- `aff` ids are unique in the whole file. Labels start at 1 in each `<front-stub>`.
- Languages with their own `<front-stub>` are left out of the `trans-title-group`, `trans-abstract` and `kwd-group` of the main `<front>`.

## XML galley

- It is recognized because its file has the JATS XML of the publication as its source (`sourceSubmissionFileId`).
- Spaces in `xlink:href` are replaced with `%20` in the galley, so that Lens finds the images. The JATS XML keeps the original names.
- When OJS creates a version, its galleys point to the file of the previous one. On publication, the plugin gives the new version its own file.

## Code

| File | Responsibility |
|---|---|
| `XMLMetadataBuilderPlugin.php` | Registers the hooks |
| `classes/JatsEnrichmentService.php` | Finds the JATS XML, saves it and copies dependent files |
| `classes/XMLMetadataProcessor.php` | Replaces `front` and `front-stub`; `enrichDom` does not depend on OJS |
| `classes/JatsDocument.php` | DOM operations: XPath, ids, images |
| `classes/MetadataExtractor.php` | Reads the metadata from OJS, by language |
| `classes/JATSBuilder.php` | Builds `front` and `front-stub` |
| `classes/XmlGalleyService.php` | Creates and updates the XML galley |
| `classes/CountryMapper/` | ISO 3166 codes of country names |
