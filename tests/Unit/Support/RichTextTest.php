<?php

use App\Support\RichText;

it('keeps the website allow-list as it is', function (string $html) {
    expect(RichText::sanitize($html))->toBe($html);
})->with([
    'paragraphs and emphasis' => '<p>See where your fleet <em>really</em> spends its <strong>time</strong>.</p>',
    'lists' => '<ul><li>One</li><li>Two</li></ul><ol><li>Three</li></ol>',
    'headings and code' => '<h2>Setup</h2><pre><code>flb install x</code></pre>',
    'links' => '<p><a href="https://example.test/docs" title="Docs">docs</a>, <a href="/relative">here</a>, <a href="#top">top</a>, <a href="mailto:help@example.test">mail</a></p>',
    'unicode and entities' => '<p>Café — 日本 🚚 &amp; &lt;b&gt;</p>',
    'tables' => '<table><thead><tr><th colspan="2">Plan</th></tr></thead><tbody><tr><td>A</td><td>B</td></tr></tbody></table>',
]);

it('leaves text without markup untouched', function (?string $text) {
    expect(RichText::sanitize($text))->toBe($text);
})->with([null, '', 'Plain text, 2 < 3 & 4 > 1.', "Two\n\nparagraphs"]);

it('removes script, handlers, styles and dangerous links', function (string $html, string $expected) {
    expect(RichText::sanitize($html))->toBe($expected);
})->with([
    'script' => ['<p>Hi</p><script>alert(1)</script>', '<p>Hi</p>'],
    'handler' => ['<p onclick="alert(1)" class="x" style="color:red">Hi</p>', '<p>Hi</p>'],
    'img onerror' => ['<p>a<img src=x onerror=alert(1)>b</p>', '<p>ab</p>'],
    'svg onload' => ['<svg/onload=alert(1)>', ''],
    'iframe' => ['<iframe src="https://evil.test"></iframe><p>x</p>', '<p>x</p>'],
    'javascript link' => ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'],
    'obfuscated javascript link' => ['<a href=" jav&#x09;ascript:alert(1)">x</a>', '<a>x</a>'],
    'data link' => ['<a href="data:text/html,<script>alert(1)</script>">x</a>', '<a>x</a>'],
    'unknown element keeps its text' => ['<p><custom-el>kept</custom-el> <font color="red">too</font></p>', '<p>kept too</p>'],
    'comment' => ['<p>a<!-- <script>alert(1)</script> -->b</p>', '<p>ab</p>'],
    'style element' => ['<style>body{display:none}</style><p>x</p>', '<p>x</p>'],
    'form' => ['<form action="https://evil.test"><input name="password"></form><p>x</p>', '<p>x</p>'],
    'noscript mutation' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', ''],
    'href on a non-link' => ['<p href="https://example.test">x</p>', '<p>x</p>'],
]);

it('reads the same allow-list file as the website', function () {
    $list = json_decode(file_get_contents(resource_path('js/lib/rich-text.json')), true);

    expect(RichText::allowList())->toBe($list)
        ->and($list['tags'])->not->toContain('script', 'img', 'iframe', 'style', 'svg')
        ->and($list['attributes'])->not->toContain('style', 'src', 'class');
});
