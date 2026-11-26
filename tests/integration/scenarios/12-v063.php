<?php
// 0.6.3: the page CSS filter reads the CSS with one CSS-spec tokenizer; every url is checked on its decoded value.

scenario('v063.css_escape_bypasses_are_refused', function () {
    $id = builder_page();
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => '.keep { color: red }']);
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $cases = [
        // the reported bypass: an escape decodes to the quote or ")" that a regex took as the end of the url
        'escaped double quote' => ['a{background:url("https://' . $host . '\22 )@evil.test/x")}', 'rule "url_external"'],
        'escaped single quote' => ["a{background:url('https://" . $host . "\\27 )@evil.test/x')}", 'rule "url_external"'],
        'escaped paren' => ['a{background:url(https://' . $host . '\29 @evil.test/x)}', 'rule "url_external"'],
        'escaped paren, subdomain' => ['a{background:url(https://' . $host . '\29 .evil.test/x)}', 'rule "url_external"'],
        'six digit escape' => ['a{background:url(https://' . $host . '\000029@evil.test/x)}', 'rule "url_external"'],
        'backslash quote' => ['a{background:url("https://' . $host . '\")@evil.test/x")}', 'rule "url_external"'],
        'backslash paren' => ['a{background:url(https://' . $host . '\)@evil.test/x)}', 'rule "url_external"'],
        // host and shape tricks
        'host prefix' => ['a{background:url(https://' . $host . '.evil.test/x)}', 'rule "url_external"'],
        'userinfo' => ['a{background:url(https://' . $host . '@evil.test/x)}', 'rule "url_external"'],
        'port then userinfo' => ['a{background:url(https://' . $host . ':80@evil.test/x)}', 'rule "url_external"'],
        'fragment with at' => ['a{background:url(https://evil.test#@' . $host . ')}', 'rule "url_external"'],
        'custom property' => ['a{--u:url(//evil.test)}', 'rule "url_external"'],
        'font-face' => ['@font-face{src:url(//evil.test/f.woff2)}', 'rule "url_external"'],
        'escaped keyword' => ['a{background:\75 rl(//evil.test/x)}', 'rule "url_external"'],
        'url then space' => ['a{background:url (//evil.test/x)}', 'rule "url_malformed"'],
        'escape in a valid url' => ['a{background:url(/wp-content/a\2e webp)}', 'rule "url_unsafe"'],
        'space in a path' => ['a{background:url("/wp-content/uploads/a b.webp")}', 'rule "url_unsafe"'],
        'relative without slash' => ['a{background:url(a.png)}', 'rule "url_unsafe"'],
        'url of var' => ['a{background:url(var(--x))}', 'rule "url_unsafe"'],
        'svg data' => ['a{background:url("data:image/svg+xml;utf8,%3Csvg%3E")}', 'rule "url_data"'],
        'image function' => ['a{background:image("//evil.test/x")}', 'rule "function"'],
        'cross-fade' => ['a{background:-webkit-cross-fade(url(/a.png), url(/b.png), 50%)}', 'rule "function"'],
        'namespace' => ['@namespace url(//evil.test);', 'rule "at_rule"'],
        'import string' => ['@import "//evil.test/x.css";', 'rule "import"'],
        'import hex escape' => ['@\69 mport "x.css";', 'rule "import"'],
        'range media query' => ['@media (width < 600px) { a { color: red } }', 'rule "html"'],
        'NUL' => ["a{color:red}\x00", 'rule "control"'],
    ];
    foreach ($cases as $name => [$css, $needle]) {
        $e = err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $css], $needle);
        has($e->text, 'Nothing was stored', $name);
        eq('.keep { color: red }', meta_of($id, '_et_pb_custom_css'), "$name: the stored css is unchanged");
    }
    $e = err_call('admin', 'set_page_css', ['post_id' => $id, 'css' => $cases['escaped double quote'][0]], 'evil.test');
    has($e->text, $host . '")@evil.test/x', 'the message shows the decoded address');
});

scenario('v063.css_realistic_stylesheet_is_stored_unchanged', function () {
    $id = builder_page();
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $css = "/* accents */\n"
        . ":root { --brand: #1f4e5f; }\n"
        . ".quote::before { content: \"\\201C\"; color: var(--brand); }\n"
        . ".note::after { content: \"see url(x)\"; }\n"
        . ".hero h1 { font-size: clamp(2rem, 5vw, 4rem); margin: calc(1rem + 2px) 0 min(4vh, 3rem); }\n"
        . ".card:hover { background: linear-gradient(135deg, #fff, rgba(0, 0, 0, .1)); }\n"
        . ".tex { background: url(/wp-content/uploads/2026/11/a.webp); }\n"
        . ".abs { background: url(\"https://$host/wp-content/uploads/b.webp\"); }\n"
        . ".blur { filter: url(#blur); }\n"
        . "@media (min-width: 600px) { .hero { padding: 4rem 0 } }\n"
        . "@supports (display: grid) { .g { display: grid } }\n"
        . "@keyframes rise { from { opacity: 0 } to { opacity: 1 } }\n"
        . "@font-face { font-family: X; src: url(/wp-content/uploads/f.woff2) format(\"woff2\"); }\n"
        . "@property --x { syntax: \"*\"; inherits: false; }";
    ok_call('admin', 'set_page_css', ['post_id' => $id, 'css' => str_replace("\n", "\r\n", $css) . "\r\n"]);
    // v0.6.4: the leading comment is removed on save
    eq(substr($css, strlen("/* accents */\n")), meta_of($id, '_et_pb_custom_css'), 'stored as sent without comments, line endings normalised');
    $get = ok_call('admin', 'get_page_css', ['post_id' => $id])->data;
    has($get['rules'], 'min-width');
    has($get['rules'], 'design system');
});
