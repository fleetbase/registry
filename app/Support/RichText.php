<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Publisher-written HTML (a listing's `promotional_text`) reduced to the allow-list the website
 * renders with (`resources/js/lib/rich-text.json`, also read by `SafeHtml`), so every client of
 * the catalog receives markup that is safe to render as it is.
 *
 * Elements outside the list are unwrapped (their text stays), except those whose content is not
 * text (script, style, iframe, svg and the like), which go whole. Attributes outside the list
 * go; `href` keeps only http, https, mailto and relative links. Comments go. Text without
 * anything a browser could read as a tag is returned unchanged.
 */
class RichText
{
    /** Removed with everything inside them. */
    protected const DROP_WITH_CONTENT = [
        'script', 'style', 'template', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'noscript', 'noembed', 'noframes',
        'svg', 'math', 'textarea', 'select', 'option', 'button', 'title', 'head', 'xmp', 'plaintext', 'listing', 'audio', 'video',
        'canvas', 'map', 'img', 'picture', 'source', 'track', 'input', 'form', 'link', 'meta', 'base', 'param',
    ];

    /** @var array{tags: array<int, string>, attributes: array<int, string>, schemes: array<int, string>}|null */
    protected static ?array $allowList = null;

    /**
     * @return array{tags: array<int, string>, attributes: array<int, string>, schemes: array<int, string>}
     */
    public static function allowList(): array
    {
        return static::$allowList ??= json_decode((string) file_get_contents(resource_path('js/lib/rich-text.json')), true, 8, JSON_THROW_ON_ERROR);
    }

    public static function sanitize(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        // A browser starts a tag, comment or other markup only at `<` followed by one of these.
        if (! preg_match('/<[a-z!\/?]/i', $html)) {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_COMPACT,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);
        if (! $body instanceof DOMElement) {
            return '';
        }

        $allow = static::allowList();
        static::clean($body, array_flip($allow['tags']), array_flip($allow['attributes']), $allow['schemes']);

        $out = '';
        foreach (iterator_to_array($body->childNodes) as $child) {
            $out .= $document->saveHTML($child);
        }

        return trim($out);
    }

    /**
     * @param  array<string, int>  $tags
     * @param  array<string, int>  $attributes
     * @param  array<int, string>  $schemes
     */
    protected static function clean(DOMNode $node, array $tags, array $attributes, array $schemes): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                continue;
            }

            if (! $child instanceof DOMElement) {
                // comments, CDATA, processing instructions
                $node->removeChild($child);

                continue;
            }

            $name = strtolower($child->localName ?? $child->nodeName);

            if (in_array($name, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);

                continue;
            }

            static::clean($child, $tags, $attributes, $schemes);

            if (! isset($tags[$name])) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }

            foreach (iterator_to_array($child->attributes) as $attribute) {
                $attributeName = strtolower($attribute->nodeName);
                $keep = isset($attributes[$attributeName]) && match ($attributeName) {
                    'href' => $name === 'a' && static::safeHref($attribute->nodeValue ?? '', $schemes),
                    'colspan', 'rowspan' => in_array($name, ['td', 'th'], true) && ctype_digit($attribute->nodeValue ?? ''),
                    default => true,
                };

                if (! $keep) {
                    $child->removeAttributeNode($attribute);
                }
            }
        }
    }

    /**
     * @param  array<int, string>  $schemes
     */
    protected static function safeHref(string $href, array $schemes): bool
    {
        // Browsers ignore ASCII whitespace and control characters inside a URL's scheme.
        $compact = preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';

        if (! preg_match('/^([a-z][a-z0-9+.\-]*):/i', $compact, $match)) {
            return true; // relative, fragment or query
        }

        return in_array(strtolower($match[1]), $schemes, true);
    }
}
