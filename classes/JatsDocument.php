<?php

/**
 * @file plugins/generic/XMLMetadataBuilder/classes/JatsDocument.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class JatsDocument
 *
 * @brief Operaciones de DOM sobre el JATS de la publicación, sin dependencias
 *  de OJS (se pueden probar con scripts sueltos).
 *
 * El JATS puede tener traducciones como <sub-article article-type="translation">,
 * hijos directos de <article> después de <back>. Por eso el artículo principal
 * se selecciona siempre con XPath absoluto (/article/front, /article/body...) y
 * nunca con getElementsByTagName() o //body, que también encontrarían los
 * elementos de las traducciones.
 */

namespace APP\plugins\generic\XMLMetadataBuilder\classes;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

class JatsDocument
{
    public const XML_NS = 'http://www.w3.org/XML/1998/namespace';

    /**
     * Código ISO 639-1 de 2 letras de un locale de OJS (es, en, pt_BR → pt).
     */
    public static function localeToLang(?string $locale): string
    {
        return strtolower(explode('_', str_replace('-', '_', (string) $locale))[0]);
    }

    /**
     * Locale de OJS para un xml:lang: el primero de la lista cuyo prefijo
     * coincida. Si se indica $preferWithValue, entre los que coinciden se
     * prefiere el primero que tenga un valor no vacío en ese array
     * (p. ej. el título), para distinguir pt_BR de pt_PT.
     */
    public static function langToLocale(string $lang, array $locales, array $preferWithValue = []): ?string
    {
        $lang = strtolower($lang);
        $matches = array_values(array_filter(
            array_unique($locales),
            fn ($locale) => self::localeToLang($locale) === $lang
        ));

        foreach ($matches as $locale) {
            if (trim(strip_tags((string) ($preferWithValue[$locale] ?? ''))) !== '') {
                return $locale;
            }
        }

        return $matches[0] ?? null;
    }

    public static function xpath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');

        return $xpath;
    }

    /**
     * Reemplazar /article/front, o insertarlo antes de /article/body, si no de
     * /article/back, si no del primer sub-article, si no al final de <article>.
     *
     * Solo toca el <front> del artículo principal: el <front> o <front-stub>
     * de un sub-article no se modifica.
     */
    public static function replaceFront(DOMDocument $dom, DOMElement $front): DOMElement
    {
        $root = $dom->documentElement;
        $front = $front->ownerDocument === $dom ? $front : $dom->importNode($front, true);
        $xpath = self::xpath($dom);

        $old = $xpath->query('/article/front')->item(0);
        if ($old) {
            $root->replaceChild($front, $old);
            return $front;
        }

        $before = $xpath->query('/article/body')->item(0)
            ?? $xpath->query('/article/back')->item(0)
            ?? $xpath->query('/article/sub-article')->item(0);

        if ($before) {
            $root->insertBefore($front, $before);
        } else {
            $root->appendChild($front);
        }

        return $front;
    }

    /**
     * Sub-articles de traducción, en orden de documento: [[lang, DOMElement], ...]
     */
    public static function getTranslationSubArticles(DOMDocument $dom): array
    {
        $result = [];
        foreach (self::xpath($dom)->query("/article/sub-article[@article-type='translation']") as $subArticle) {
            /** @var DOMElement $subArticle */
            $lang = $subArticle->getAttributeNS(self::XML_NS, 'lang') ?: $subArticle->getAttribute('xml:lang');
            if ($lang !== '') {
                $result[] = [strtolower($lang), $subArticle];
            }
        }

        return $result;
    }

    /**
     * El <front-stub> (o <front>) de un sub-article, si lo tiene.
     */
    public static function getSubArticleFront(DOMElement $subArticle): ?DOMElement
    {
        foreach ($subArticle->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->localName, ['front-stub', 'front'])) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Reemplazar el <front-stub> (o <front>) de un sub-article, o insertarlo como
     * primer hijo elemento.
     */
    public static function replaceFrontStub(DOMElement $subArticle, DOMElement $frontStub): DOMElement
    {
        $dom = $subArticle->ownerDocument;
        $frontStub = $frontStub->ownerDocument === $dom ? $frontStub : $dom->importNode($frontStub, true);

        if ($old = self::getSubArticleFront($subArticle)) {
            $subArticle->replaceChild($frontStub, $old);
            return $frontStub;
        }

        $firstElement = null;
        foreach ($subArticle->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $firstElement = $child;
                break;
            }
        }

        if ($firstElement) {
            $subArticle->insertBefore($frontStub, $firstElement);
        } else {
            $subArticle->appendChild($frontStub);
        }

        return $frontStub;
    }

    /**
     * Todos los @id del documento, menos los que están dentro de los nodos
     * excluidos (p. ej. un front-stub que se va a reemplazar).
     *
     * @param DOMNode[] $excluded
     *
     * @return array<string, true>
     */
    public static function collectIds(DOMDocument $dom, array $excluded = []): array
    {
        $ids = [];
        foreach (self::xpath($dom)->query('//@id') as $attr) {
            foreach ($excluded as $node) {
                if ($node === $attr->ownerElement || self::isAncestor($node, $attr->ownerElement)) {
                    continue 2;
                }
            }
            $ids[$attr->value] = true;
        }

        return $ids;
    }

    protected static function isAncestor(DOMNode $ancestor, DOMNode $node): bool
    {
        for ($parent = $node->parentNode; $parent; $parent = $parent->parentNode) {
            if ($parent === $ancestor) {
                return true;
            }
        }

        return false;
    }

    /**
     * Siguiente id libre con un prefijo: el prefijo + el menor entero >= 1 que
     * no esté usado. Lo registra en $usedIds.
     */
    public static function nextFreeId(string $prefix, array &$usedIds): string
    {
        $n = 1;
        while (isset($usedIds[$prefix . $n])) {
            $n++;
        }
        $id = $prefix . $n;
        $usedIds[$id] = true;

        return $id;
    }

    /**
     * Nombres de archivo de las imágenes del documento: basename del xlink:href
     * de cada <graphic> e <inline-graphic>, incluidas las de los sub-articles.
     * Se devuelven tal cual y decodificados (%20 → espacio).
     *
     * @return string[]
     */
    public static function getGraphicFileNames(DOMDocument $dom): array
    {
        $names = [];
        $nodes = self::xpath($dom)->query('//*[local-name()="graphic" or local-name()="inline-graphic"]/@*[local-name()="href"]');
        foreach ($nodes as $attr) {
            $href = trim($attr->value);
            if ($href === '') {
                continue;
            }
            $path = parse_url($href, PHP_URL_PATH) ?: $href;
            $names[basename($href)] = true;
            $names[basename(rawurldecode($path))] = true;
        }

        return array_keys($names);
    }

    /**
     * Conteos del artículo principal, sin los sub-articles.
     */
    public static function countMainArticle(DOMDocument $dom): array
    {
        $xpath = self::xpath($dom);
        $count = fn (string $name) => (int) $xpath->evaluate(
            "count(/article/*[not(self::sub-article)]//{$name})"
        );

        return [
            'fig-count' => $count('fig'),
            'table-count' => $count('table-wrap'),
            'equation-count' => $count('disp-formula'),
            'ref-count' => $count('ref'),
        ];
    }
}
