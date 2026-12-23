# XML Metadata Builder

OJS plugin that keeps the metadata of the JATS XML of each publication up to date. It writes the title, authors, affiliations, abstracts, dates, issue and license stored in OJS, following the [SciELO Publishing Schema](https://scielo.readthedocs.io/projects/scielo-publishing-schema/).

It works automatically: there is no button to press.

## Compatibility

| OJS | Branch |
|---|---|
| 3.5 | `migrate-to-3-5` |
| 3.4 | `stable-3_4` |
| 3.3 | `stable-3_3` |

The rest of this document describes the OJS 3.5 version.

## Installation

Requires OJS 3.5 and PHP 8.2 or later. From the OJS root directory:

```bash
git clone -b migrate-to-3-5 https://github.com/sedici/XMLMetadataBuilder.git plugins/generic/XMLMetadataBuilder
php lib/pkp/tools/installPluginVersion.php plugins/generic/XMLMetadataBuilder/version.xml
```

Then enable **XML Metadata Builder** in *Settings > Website > Plugins*.

## What it does

The metadata is written when:

- the JATS XML of the publication is uploaded, converted from a DOCX or edited;
- the metadata or the authors change;
- the publication is scheduled or published;
- a new version is created.

Only the `<front>` of the article and the `<front-stub>` of each translation are replaced. The text and the references are not modified. Each change is saved as a new revision of the file and recorded in the activity log of the submission.

If a publication has no JATS XML of its own, nothing is written: the one OJS generates from the metadata is not touched.

After editing metadata, open the *JATS XML* tab again to see the change.

## XML galley

When a publication is scheduled or published, the plugin also creates or updates an XML galley from its JATS XML, with its images. XML galleys uploaded by hand are not modified.

This is enabled by default. Each journal can disable it in the plugin's *Settings*; existing galleys are kept.

## Known limitations

- Reordering authors does not update the file until the next change or until publication, because OJS does not notify plugins about it.
- The ROR identifiers of affiliations are not written yet.
- There is no button to restore a previous revision of the JATS XML.

## Documentation

[docs/enrichment.md](docs/enrichment.md) describes the hooks, how translations are written and the structure of the code.

## Part of SUMARC

[SUMARC](https://portalderevistas.unlp.edu.ar/sumarc) is the set of OJS plugins that [PREBI-SEDICI](https://prebi-sedici.unlp.edu.ar/) (Universidad Nacional de La Plata) uses to publish articles from a single JATS XML file. In OJS 3.5 that file is the JATS XML of the publication, and every plugin reads or writes it.

| Plugin | Role |
|---|---|
| [docxConverter](https://github.com/sedici/docxConverter) | Converts the DOCX of a submission to JATS XML |
| [texture](https://github.com/sedici/texture) | Edits the JATS XML in the browser |
| **XMLMetadataBuilder** (this repository) | Writes the OJS metadata into the JATS XML |
| [JATSParserPlugin](https://github.com/sedici/JATSParserPlugin) | Produces the HTML, PDF and EPUB versions |
| scieloAdapter | Exports packages for SciELO (repository not public) |

## Support

Report problems in the [issue tracker](https://github.com/sedici/XMLMetadataBuilder/issues). If the file is not updated, include the PHP error log: a failure never blocks the upload or the publication, so it is only recorded there.

## License

Developed by PREBI-SEDICI, Universidad Nacional de La Plata. Distributed under the GNU GPL v3. See [LICENSE](LICENSE).
