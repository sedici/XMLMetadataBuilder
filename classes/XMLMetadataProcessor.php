<?php
namespace APP\plugins\generic\XMLMetadataBuilder\classes;

use DOMDocument;
use APP\plugins\generic\XMLMetadataBuilder\classes\JATSBuilder;
use APP\plugins\generic\XMLMetadataBuilder\classes\JatsDocument;
use APP\plugins\generic\XMLMetadataBuilder\classes\MetadataExtractor;

class XMLMetadataProcessor
{
    /**
     * Enrich front section of a JATS XML.
     * Accepts string XML or DOMDocument and returns XML string.
     *
     * Replaces /article/front with the OJS metadata and generates the
     * <front-stub> of each <sub-article article-type="translation">.
     */
    public static function enrichFront($xmlOrDom, $submission = null, $publication = null, $context = null, $parentFileId = null)
    {
        // Load DOM
        if ($xmlOrDom instanceof DOMDocument) {
            $dom = $xmlOrDom;
        } else {
            $dom = new DOMDocument();
            $dom->preserveWhiteSpace = false;
            $dom->formatOutput = true;
            libxml_use_internal_errors(true);
            $loaded = $dom->loadXML($xmlOrDom);
            $errors = libxml_get_errors();
            libxml_clear_errors();
            
            if (!$loaded) {
                $errorMsg = isset($errors[0]) ? trim($errors[0]->message) : 'XML malformado';
                throw new \Exception('No se pudo parsear el archivo XML original: ' . $errorMsg);
            }
        }

        if (!$submission || !$publication || !$context) {
            throw new \Exception('Faltan el envío, la publicación o la revista para enriquecer el XML');
        }

        // Extract metadata from OJS using existing extractor. The images of the
        // document are not listed as supplementary materials.
        $extractor = new MetadataExtractor();
        $meta = $extractor->extract($submission, $context, $publication, $parentFileId, JatsDocument::getGraphicFileNames($dom));

        self::enrichDom($dom, $meta);

        return $dom->saveXML();
    }

    /**
     * Enrich a JATS DOM with the metadata returned by MetadataExtractor::extract().
     *
     * Does not depend on OJS, so it can be tested with simulated metadata.
     *
     *  1. Each <sub-article article-type="translation"> whose language has a
     *     title in OJS gets a new <front-stub> in that language. If there is no
     *     title in that language, its current <front-stub> is kept.
     *  2. The main <front> (/article/front) is replaced. The languages of the
     *     generated <front-stub>s are left out of its trans-title-group,
     *     trans-abstract and kwd-group, as in the SciELO PS samples.
     *  3. The ids of the affiliations of each <front-stub> are unique in the
     *     whole document: "aff" + the next free integer.
     */
    public static function enrichDom(DOMDocument $dom, array $meta): void
    {
        if (!$dom->documentElement || $dom->documentElement->localName !== 'article') {
            throw new \Exception('El XML no tiene <article> como elemento raíz');
        }

        $titles = (array) ($meta['article']['title'] ?? []);
        $locales = $meta['locales'] ?? array_keys($titles);

        // The main article is in the language written in the JATS (<article xml:lang>): if the submission
        // language changed after converting, the main <front> keeps the language of the main body.
        $jatsLang = JatsDocument::localeToLang($dom->documentElement->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang'));
        if ($jatsLang !== '' && $jatsLang !== JatsDocument::localeToLang($meta['article']['primaryLocale'] ?? '')) {
            $jatsLocale = JatsDocument::langToLocale($jatsLang, $locales, $titles);
            if ($jatsLocale !== null) {
                $meta['article']['primaryLocale'] = $jatsLocale;
                $meta['article']['languages'] = $jatsLocale;
            }
        }

        $builderMeta = self::buildFrontMetadata($meta);

        // Translations whose <front-stub> is generated from OJS
        $stubTargets = [];
        foreach (JatsDocument::getTranslationSubArticles($dom) as [$lang, $subArticle]) {
            $locale = JatsDocument::langToLocale($lang, $locales, $titles);
            if ($locale !== null && trim(strip_tags((string) ($titles[$locale] ?? ''))) !== '') {
                $stubTargets[] = [$lang, $locale, $subArticle];
            }
        }
        $builderMeta['excludedLangs'] = array_values(array_unique(array_column($stubTargets, 0)));

        // Calculate counts dynamically from the main article (without the
        // sub-articles) instead of preserving old ones
        $counts = JatsDocument::countMainArticle($dom);

        // An article is electronic if it has an elocation-id.
        // Electronic-only articles do not have a page-count.
        // Otherwise, page-count is calculated as the difference (inclusive) between lastPage and firstPage.
        $isElectronic = !empty($builderMeta['elocationId']);
        if (!$isElectronic) {
            $firstPage = $builderMeta['firstPage'];
            $lastPage = $builderMeta['lastPage'];
            if ($firstPage !== null && $lastPage !== null && is_numeric($firstPage) && is_numeric($lastPage)) {
                $counts['page-count'] = (int)$lastPage - (int)$firstPage + 1;
            }
        }

        $builderMeta['counts'] = $counts;
        
        // Build <front> with JATSBuilder and replace or insert /article/front
        $builder = new JATSBuilder();
        JatsDocument::replaceFront($dom, $builder->buildFront($builderMeta));

        // Ids already used, without the <front-stub>s that are replaced
        $replaced = array_filter(array_map(
            fn ($target) => JatsDocument::getSubArticleFront($target[2]),
            $stubTargets
        ));
        $usedIds = JatsDocument::collectIds($dom, $replaced);

        foreach ($stubTargets as [$lang, $locale, $subArticle]) {
            $stub = self::buildFrontStubMetadata($meta, $lang, $locale, $usedIds);
            JatsDocument::replaceFrontStub($subArticle, $builder->buildFrontStub($stub));
        }
    }

    /**
     * Metadata of the <front-stub> of a translation, in its locale.
     *
     * Same authors as the main article (names in that locale if they have
     * them) and the affiliations they reference, with the name in that locale
     * if it exists and new ids that are not used in the document.
     */
    public static function buildFrontStubMetadata(array $meta, string $lang, string $locale, array &$usedIds): array
    {
        $article = $meta['article'] ?? [];
        $primaryLocale = $article['primaryLocale'] ?? null;
        $localized = fn ($values) => is_array($values) ? ($values[$locale] ?? null) : null;

        $authors = $meta['authors'] ?? [];

        // New id and label (1, 2...) for each affiliation referenced by the authors
        $affiliationsById = [];
        foreach ($meta['affiliations'] ?? [] as $affiliation) {
            $affiliationsById[$affiliation['id']] = $affiliation;
        }
        $idMap = [];
        $affiliations = [];
        foreach ($authors as $author) {
            foreach (self::authorAffiliationIds($author) as $oldId) {
                if (isset($idMap[$oldId]) || !isset($affiliationsById[$oldId])) {
                    continue;
                }
                $source = $affiliationsById[$oldId];
                $idMap[$oldId] = JatsDocument::nextFreeId('aff', $usedIds);
                $affiliations[] = [
                    'id' => $idMap[$oldId],
                    'label' => (string) count($idMap),
                    'name' => ($source['names'][$locale] ?? '') ?: $source['name'],
                    'country' => $source['country'] ?? null,
                ];
            }
        }

        $stubAuthors = [];
        foreach ($authors as $author) {
            $stubAuthors[] = [
                'given' => ($author['givenNames'][$locale] ?? '') ?: ($author['given'] ?? ''),
                'surname' => ($author['familyNames'][$locale] ?? '') ?: ($author['surname'] ?? ''),
                'orcid' => $author['orcid'] ?? null,
                'affiliationIds' => array_values(array_filter(array_map(
                    fn ($id) => $idMap[$id] ?? null,
                    self::authorAffiliationIds($author)
                ))),
            ];
        }

        $sections = $meta['sections'] ?? [];

        return [
            'lang' => $lang,
            'section' => $localized($sections['titles'] ?? null) ?: ($sections['title'] ?? null),
            'title' => (string) $localized($article['title'] ?? null),
            'subtitle' => $localized($article['subtitle'] ?? null),
            'authors' => $stubAuthors,
            'affiliations' => $affiliations,
            'abstract' => $localized($article['abstract'] ?? null),
            'keywords' => (array) ($localized($article['keywords'] ?? null) ?? []),
            'primaryLocale' => $primaryLocale,
        ];
    }

    protected static function authorAffiliationIds(array $author): array
    {
        $ids = $author['affiliationIds'] ?? [];
        if (empty($ids) && !empty($author['affiliationId'])) {
            $ids = [$author['affiliationId']];
        }

        return $ids;
    }

    /**
     * Map the MetadataExtractor output to the format of JATSBuilder::buildFront().
     */
    public static function buildFrontMetadata(array $meta): array
    {
        return [
            'journal' => [
                'id' => $meta['journal']['id'] ?? null,
                'names' => [$meta['journal']['title'] ?? ''],
                'abbrev' => $meta['journal']['abbrev'] ?? null,
                'onlineIssn' => $meta['journal']['onlineIssn'] ?? null,  // Electronic ISSN
                'printIssn' => $meta['journal']['printIssn'] ?? null,    // Print ISSN
                'publisher' => $meta['journal']['publisher'] ?? null,
                'publisherEmail' => $meta['journal']['publisherEmail'] ?? null, // Publisher contact email
            ],
            'articleId' => $meta['article']['submissionId'] ?? null,
            'doi' => $meta['article']['doi'] ?? null,
            'title' => $meta['article']['title'] ?? [],              // Array multilingüe completo
            'subtitle' => $meta['article']['subtitle'] ?? [],        // Array multilingüe
            'primaryLocale' => $meta['article']['primaryLocale'] ?? 'es', // Idioma principal
            'abstract' => $meta['article']['abstract'] ?? [],        // Array multilingüe completo
            'keywords' => $meta['article']['keywords'] ?? [],
            'languages' => $meta['article']['languages'] ?? 'en', // For xml:lang attribute
            'volume' => $meta['article']['volume'] ?? null,
            'issue' => $meta['article']['issue'] ?? null,
            'firstPage' => $meta['article']['firstPage'] ?? null,
            'lastPage' => $meta['article']['lastPage'] ?? null,
            'elocationId' => $meta['article']['elocationId'] ?? null,
            'articleUrl' => $meta['article']['articleUrl'] ?? null,  // For self-uri
            'dates' => $meta['pubDates'] ?? [],
            'history' => [
                'submitted' => $meta['pubDates']['submitted'] ?? null,
                'revised' => $meta['pubDates']['revised'] ?? null,
                'accepted' => $meta['pubDates']['accepted'] ?? null,
            ],
            'affiliations' => $meta['affiliations'] ?? [], // Pass unique affiliations list here
            'authors' => array_map(function($a){
                return [
                    'surname' => $a['surname'] ?? '',
                    'given' => $a['given'] ?? '',
                    'email' => $a['email'] ?? null,
                    'orcid' => $a['orcid'] ?? null,
                    'affiliationId' => $a['affiliationId'] ?? null, // ID for xref (first affiliation)
                    'affiliationIds' => $a['affiliationIds'] ?? [], // All affiliation IDs (OJS 3.5: several per author)
                    'sequence' => $a['sequence'] ?? null,
                    'isPrimary' => $a['isPrimary'] ?? false,
                    'biography' => $a['biography'] ?? null, // For <bio> element in <contrib>
                ];
            }, $meta['authors'] ?? []),
            'license' => [
                'url' => $meta['permissions']['licenseUrl'] ?? null,
                'text' => is_array($meta['permissions']['rights'] ?? null) ? reset($meta['permissions']['rights']) : ($meta['permissions']['rights'] ?? null),
                'copyrightYear' => $meta['permissions']['copyrightYear'] ?? null,
                'copyrightHolder' => $meta['permissions']['copyrightHolder'] ?? null,
                'lang' => $meta['permissions']['locale'] ?? $meta['article']['languages'] ?? 'en', // For xml:lang in license
            ],
            'custom' => [
                'section-title' => $meta['sections']['title'] ?? null,
                'section-abbrev' => $meta['sections']['abbrev'] ?? null
            ],
            'supplementaryMaterials' => $meta['supplementaryMaterials'] ?? [],
        ];
    }

    /**
     * Normalizes URIs in href and xlink:href attributes across the XML document.
     * Replaces spaces with %20 to ensure compatibility with LensGalley.
     *
     * LensGalley resolves images by applying rawurlencode() to the DB file name
     * and searching for that pattern inside the raw XML string. If the xlink:href
     * has a literal space, rawurlencode("figura 1.jpg") = "figura%201.jpg" won't
     * match "figura 1.jpg" in the XML. Encoding the href to %20 fixes this.
     *
     * This method must be called ONLY when generating the galley (PROOF) XML,
     * NOT for the production file (which Texture edits). Texture compares
     * basename(xlink:href) literally with basename(name in DB); if both keep
     * the original space the match works fine without any encoding.
     *
     * @param DOMDocument $dom The document to normalize in-place
     * @return void
     */
    public static function normalizeUris(DOMDocument $dom): void
    {
        $xpath = new \DOMXPath($dom);
        $hrefAttributes = $xpath->query('//@*[local-name()="href"]');
        if ($hrefAttributes) {
            foreach ($hrefAttributes as $attr) {
                $val = trim($attr->nodeValue);
                if ($val !== '' && strpos($val, ' ') !== false) {
                    $attr->nodeValue = str_replace(' ', '%20', $val);
                }
            }
        }
    }

    /**
     * Convenience wrapper: applies normalizeUris() to an XML string and returns
     * the normalized XML string. Intended for use when generating galley files.
     *
     * @param string $xmlString Raw XML content
     * @return string Normalized XML content
     */
    public static function normalizeUrisInXmlString(string $xmlString): string
    {
        $dom = new \DOMDocument('1.0', 'utf-8');
        libxml_use_internal_errors(true);
        $dom->loadXML($xmlString);
        libxml_use_internal_errors(false);
        self::normalizeUris($dom);
        return $dom->saveXML();
    }
}