<?php
namespace Divi5Mcp\Layout;

/**
 * Checks a layout for what must not go live: dead links, buttons without a link, empty modules, placeholder texts
 * and images, images without alt text and a contact form without a recipient. Pure: the layout comes in as nodes
 * and the status of linked posts through a callable.
 *
 * Attribute paths and default texts are from the Divi 5.18.2 source: ButtonModule.php (button.innerContent
 * text/linkUrl), LinkUtils.php (module.advanced.link url), ContactFormHandler.php (email.advanced.receiver, with
 * the site admin address as fallback), InteractionUtils.php (module.decoration.interactions) and the dummy content
 * in includes/builder/frontend-builder/helpers.php and visual-builder/build/module-utils.js.
 */
final class DeliveryCheck
{
    public const ERROR = 'error';
    public const WARNING = 'warning';

    /** Divi's dummy texts for a new module, lower case; the long body text is matched by its first sentence. */
    public const DIVI_DEFAULT_TEXTS = ['your title goes here', 'subtitle goes here', 'name goes here', 'your content goes here.'];
    /** Divi's dummy button label: real sites use it too, so it is only a warning. */
    public const DIVI_DEFAULT_BUTTON = 'click here';
    /** Divi's dummy video. */
    public const DIVI_DEFAULT_VIDEO = 'youtube.com/watch?v=FkQuawiGWUw';
    /** The first characters of Divi's three placeholder images (ET_BUILDER_PLACEHOLDER_*_IMAGE_DATA), after "base64,". */
    public const DIVI_PLACEHOLDER_IMAGES = ['PHN2ZyB3aWR0aD0iMTA4MCIgaGVpZ2h0PSI1NDAi', 'PHN2ZyB3aWR0aD0iNTAwIiBoZWlnaHQ9IjUwMCIg', 'PHN2ZyBpZD0ibXlTdmdFbGVtZW50IiB3aWR0aD0i'];
    public const PLACEHOLDER_IMAGE_HOSTS = ['via.placeholder.com', 'placehold.co', 'placehold.it', 'placeholder.com', 'picsum.photos', 'dummyimage.com', 'placekitten.com', 'loremflickr.com', 'example.com'];
    /** Modules whose button element holds its own link (button.innerContent text/linkUrl in their *PresetAttrsMap.php). */
    public const LINK_BUTTON_MODULES = ['divi/button', 'divi/cta', 'divi/fullwidth-header', 'divi/pricing-table', 'divi/slide'];
    private const TITLE_MODULES = ['divi/heading' => 'heading', 'divi/accordion-item' => 'accordion item', 'divi/toggle' => 'toggle'];
    private const MEDIA_KEYS = ['video', 'audio'];
    private const CLIP = 60;

    /** @var callable|null fn(string $module): array<int, array{src: string, alt: string}> (see useImageFields) */
    private static $imageFields = null;

    /**
     * Lets a module say where its pictures and their alt texts are when it does not keep the alt text inside the
     * image value: a list of {src: attribute path, alt: attribute path}, such as beforeImage.innerContent and
     * beforeAlt.innerContent. Without this call, and for modules that declare nothing, images are found as before.
     *
     * @param callable|null $fields fn(string $module): array<int, array{src: string, alt: string}>
     */
    public static function useImageFields(?callable $fields): void
    {
        self::$imageFields = $fields;
    }

    /** @return array<int, array{src: string, alt: string}> */
    private static function declaredImages(string $name): array
    {
        if (self::$imageFields === null) {
            return [];
        }
        try {
            $pairs = call_user_func(self::$imageFields, $name);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            if (is_array($pair) && isset($pair['src'], $pair['alt']) && is_string($pair['src']) && is_string($pair['alt']) && $pair['src'] !== '' && $pair['alt'] !== '') {
                $out[] = ['src' => $pair['src'], 'alt' => $pair['alt']];
            }
        }
        return $out;
    }

    /**
     * The desktop value at a declared attribute path (the first breakpoint when there is no desktop value).
     *
     * @return mixed null when nothing is stored there
     */
    private static function declaredValue(array $attrs, string $path)
    {
        $tree = self::dig($attrs, explode('.', $path));
        if (!is_array($tree)) {
            return $tree;
        }
        if (isset($tree['desktop']) && is_array($tree['desktop']) && array_key_exists('value', $tree['desktop'])) {
            return $tree['desktop']['value'];
        }
        foreach ($tree as $breakpoint) {
            if (is_array($breakpoint) && array_key_exists('value', $breakpoint)) {
                return $breakpoint['value'];
            }
        }
        return null;
    }

    /**
     * @param Node[] $roots the layout roots (sections)
     * @param array<string, mixed> $context area: label of the layout ("page", "header", "footer"; default "page");
     *        link_status: callable(string $url): ?array{status: string, title: string} for a link to a post of this
     *        site, null for anything else
     * @return array<int, array{level: string, rule: string, area: string, path: string, module: string, message: string, fix: string}>
     */
    public static function check(array $roots, array $context = []): array
    {
        $area = isset($context['area']) && is_string($context['area']) && $context['area'] !== '' ? $context['area'] : 'page';
        $status = isset($context['link_status']) && is_callable($context['link_status']) ? $context['link_status'] : null;
        $found = [];
        self::walk($roots, '', $area, $status, $found);
        return $found;
    }

    /**
     * @param array<int, array<string, string>> $findings
     * @return array{ready: bool, errors: int, warnings: int}
     */
    public static function summary(array $findings): array
    {
        $errors = 0;
        $warnings = 0;
        foreach ($findings as $finding) {
            if ($finding['level'] === self::ERROR) {
                $errors++;
            } else {
                $warnings++;
            }
        }
        return ['ready' => $errors === 0, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @param Node[] $nodes
     * @param array<int, array<string, string>> $found
     */
    private static function walk(array $nodes, string $prefix, string $area, ?callable $status, array &$found): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix . $i;
            $i++;
            $name = (string) $node->name;
            if (ModuleNames::isModule($name) && $node->attrs !== null) {
                $attrs = self::plain($node->attrs);
                $add = static function (string $level, string $rule, string $message, string $fix) use (&$found, $area, $path, $name): void {
                    $found[] = ['level' => $level, 'rule' => $rule, 'area' => $area, 'path' => $path, 'module' => $name, 'message' => $message, 'fix' => $fix];
                };
                self::links($name, $attrs, $status, $add);
                self::buttons($name, $attrs, $add);
                self::emptyContent($name, $attrs, $add);
                self::placeholderTexts($attrs, $add);
                self::images($name, $attrs, $add);
                self::contactForm($name, $attrs, $add);
            } elseif ($name === 'divi/heading' || $name === 'divi/image' || $name === 'divi/text' || $name === 'divi/blurb') {
                $found[] = ['level' => self::ERROR, 'rule' => 'empty_module', 'area' => $area, 'path' => $path, 'module' => $name,
                    'message' => 'The ' . $name . ' module has no attributes at all, so it shows nothing.', 'fix' => 'Fill it with update_module or remove it with delete_module.'];
            }
            self::walk($node->children, $path . '.', $area, $status, $found);
        }
    }

    // ------------------------------------------------------------------ links

    private static function links(string $name, array $attrs, ?callable $status, callable $add): void
    {
        $seen = [];
        foreach (self::linkValues($attrs) as $link) {
            [$url, $isHref] = $link;
            $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (isset($seen[$url]) || self::isDynamic($url)) {
                continue;
            }
            $seen[$url] = true;
            if ($url === '') {
                if ($isHref) {
                    $add(self::ERROR, 'link_empty', 'A link in the text has an empty address (href="").', 'Give the link its real address with update_module, or remove the link.');
                }
                continue;
            }
            if ($url === '#') {
                $add(self::ERROR, 'link_placeholder', 'A link or button points to "#", which leads nowhere.', 'Set the real address with update_module (a page of this site, tel:, mailto: or an anchor such as #contact).');
                continue;
            }
            if (preg_match('/^\s*javascript\s*:/i', $url) === 1) {
                $add(self::ERROR, 'link_javascript', 'A link or button uses a "javascript:" address.', 'Replace it with a real address with update_module.');
                continue;
            }
            if ($status !== null) {
                try {
                    $target = $status($url);
                } catch (\Throwable $e) {
                    $target = null;
                }
                if (is_array($target) && isset($target['status']) && (string) $target['status'] !== 'publish') {
                    $title = isset($target['title']) && is_string($target['title']) && $target['title'] !== '' ? ' "' . self::clip($target['title']) . '"' : '';
                    $add(self::ERROR, 'link_unpublished', 'A link or button points to' . $title . ', a page of this site with status "' . $target['status'] . '": visitors get a "not found" page.',
                        'Publish the linked page first, or point the link to a published page with update_module.');
                }
            }
        }
    }

    /**
     * Link addresses in an attribute tree: every "linkUrl", the "url" of a link group or of a title, and every
     * href in HTML under innerContent.
     *
     * @return array<int, array{0: string, 1: bool}> [address, came from an href]
     */
    private static function linkValues(array $attrs): array
    {
        $out = [];
        self::eachString($attrs, [], static function (string $value, array $keys) use (&$out): void {
            $key = (string) end($keys);
            if ($key === 'linkUrl') {
                $out[] = [$value, false];
                return;
            }
            if ($key === 'url' && (in_array('link', $keys, true) || (in_array('title', $keys, true) && in_array('innerContent', $keys, true)))) {
                $out[] = [$value, false];
                return;
            }
            if (in_array('innerContent', $keys, true) && stripos($value, '<a') !== false
                && preg_match_all('/<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $value, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $match) {
                    $out[] = [(string) end($match), true];
                }
            }
        });
        return $out;
    }

    private static function buttons(string $name, array $attrs, callable $add): void
    {
        if (!in_array($name, self::LINK_BUTTON_MODULES, true)) {
            return;
        }
        $triggers = self::dig($attrs, ['module', 'decoration', 'interactions', 'desktop', 'value', 'interactions']);
        if (is_array($triggers) && count($triggers) > 0) {
            return; // the button opens a popup or runs another interaction
        }
        foreach ($attrs as $element => $tree) {
            if (stripos((string) $element, 'button') !== 0) {
                continue;
            }
            $value = self::dig($tree, ['innerContent', 'desktop', 'value']);
            if (!is_array($value)) {
                continue;
            }
            $text = self::text(isset($value['text']) ? $value['text'] : '');
            $url = isset($value['linkUrl']) && is_string($value['linkUrl']) ? trim($value['linkUrl']) : '';
            if ($text !== '' && $url === '') {
                $add(self::ERROR, 'button_no_url', 'The button "' . self::clip($text) . '" has no link, so clicking it does nothing.',
                    'Set ' . $element . '.innerContent.desktop.value.linkUrl with update_module, or remove the button.');
            } elseif ($text === '' && $url === '' && $name === 'divi/button') {
                $add(self::WARNING, 'button_empty', 'The button has neither a label nor a link; Divi does not show it.', 'Give it a label and a link with update_module, or remove it with delete_module.');
            } elseif ($text === '' && $url !== '' && $name === 'divi/button') {
                $add(self::WARNING, 'button_no_label', 'The button has a link but no label; Divi shows the address as its label.', 'Set button.innerContent.desktop.value.text with update_module.');
            }
        }
    }

    // ---------------------------------------------------------------- content

    private static function emptyContent(string $name, array $attrs, callable $add): void
    {
        if (isset(self::TITLE_MODULES[$name])) {
            if (!self::anyText(self::dig($attrs, ['title', 'innerContent']))) {
                $add(self::ERROR, 'empty_module', 'The ' . self::TITLE_MODULES[$name] . ' has no text.', 'Set title.innerContent.desktop.value with update_module, or remove the module with delete_module.');
            }
            return;
        }
        if ($name === 'divi/text') {
            $content = self::dig($attrs, ['content', 'innerContent']);
            if (!self::anyText($content) && !self::anyMatch($content, '/<(img|iframe|video|svg)\b/i')) {
                $add(self::ERROR, 'empty_module', 'The text module is empty.', 'Set content.innerContent.desktop.value with update_module, or remove the module with delete_module.');
            }
            return;
        }
        if ($name === 'divi/image') {
            $src = self::dig($attrs, ['image', 'innerContent', 'desktop', 'value', 'src']);
            if (!is_string($src) || trim($src) === '') {
                $add(self::ERROR, 'image_missing', 'The image module has no image.', 'Pick an image with list_media (or import_media) and set image.innerContent.desktop.value.src and alt with update_module, or remove the module.');
            }
            return;
        }
        if ($name === 'divi/blurb') {
            $picture = self::dig($attrs, ['imageIcon', 'innerContent', 'desktop', 'value']);
            $hasPicture = is_array($picture) && ((isset($picture['src']) && is_string($picture['src']) && trim($picture['src']) !== '')
                || ((isset($picture['useIcon']) ? $picture['useIcon'] : '') === 'on' && !empty($picture['icon'])));
            if (!$hasPicture && !self::anyText(self::dig($attrs, ['title', 'innerContent'])) && !self::anyText(self::dig($attrs, ['content', 'innerContent']))) {
                $add(self::ERROR, 'empty_module', 'The blurb has no title, no text and no image or icon.', 'Fill title.innerContent and content.innerContent with update_module, or remove the module with delete_module.');
            }
        }
    }

    private static function placeholderTexts(array $attrs, callable $add): void
    {
        $seen = [];
        self::eachString($attrs, [], static function (string $value, array $keys) use ($add, &$seen): void {
            if (stripos($value, self::DIVI_DEFAULT_VIDEO) !== false && !isset($seen['video'])) {
                $seen['video'] = true;
                $add(self::ERROR, 'placeholder_video', 'The video is Divi\'s own sample video.', 'Set the real video address with update_module, or remove the module.');
            }
            if (!in_array('innerContent', $keys, true)) {
                return;
            }
            $kind = self::placeholderKind($value);
            if ($kind === null || isset($seen[$kind[1]])) {
                return;
            }
            $seen[$kind[1]] = true;
            $add($kind[0], $kind[1], $kind[2] . ' Found: "' . self::clip(self::text($value)) . '".', 'Write the real text with update_module at ' . implode('.', $keys) . '.');
        });
    }

    /**
     * What kind of placeholder a text is.
     *
     * @return array{0: string, 1: string, 2: string}|null [level, rule, message]
     */
    public static function placeholderKind(string $value): ?array
    {
        $text = self::text($value);
        if ($text === '' || self::isDynamic($text)) {
            return null;
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
        if (strpos($lower, 'lorem ipsum') !== false || strpos($lower, 'dolor sit amet') !== false) {
            return [self::ERROR, 'placeholder_text', 'The text is filler text (lorem ipsum).'];
        }
        if (preg_match('/(?:^|>)\s*REPLACE:/', $value) === 1 || strpos($text, 'REPLACE:') === 0) {
            return [self::ERROR, 'placeholder_text', 'The text is an instruction from a design example ("REPLACE: ...").'];
        }
        foreach (self::DIVI_DEFAULT_TEXTS as $default) {
            if (strpos($lower, $default) !== false) {
                return [self::ERROR, 'placeholder_text', 'The text is Divi\'s default text for a new module.'];
            }
        }
        if (preg_match('/\b(?:goes|go) here\b/i', $text) === 1
            || preg_match('/\b(?:insert|add|enter|type|put|write)\s+(?:your\s+|the\s+|a\s+|some\s+)?(?:text|title|heading|headline|content|copy|description|caption)\s+here\b/i', $text) === 1
            || preg_match('/\bplaceholder text\b/i', $text) === 1) {
            return [self::ERROR, 'placeholder_text', 'The text reads like a placeholder.'];
        }
        if ($lower === self::DIVI_DEFAULT_BUTTON) {
            return [self::WARNING, 'placeholder_label', 'The label is Divi\'s default "Click Here", which says nothing about the target.'];
        }
        return null;
    }

    // ----------------------------------------------------------------- images

    private static function images(string $name, array $attrs, callable $add): void
    {
        $placeholder = false;
        self::eachString($attrs, [], static function (string $value, array $keys) use ($add, &$placeholder): void {
            if (!$placeholder && self::isPlaceholderImage($value)) {
                $placeholder = true;
                $add(self::ERROR, 'placeholder_image', 'An image is a placeholder (Divi\'s grey sample image, a placeholder service or an example address).',
                    'Pick a real image with list_media (or import_media) and set it at ' . implode('.', $keys) . ' with update_module.');
            }
        });
        $missing = 0;
        $emptyAltFields = [];
        // Pictures the module declares itself: the alt text is in the field it names, not inside the image value.
        foreach (self::declaredImages($name) as $pair) {
            $image = self::declaredValue($attrs, $pair['src']);
            $src = is_array($image) ? (isset($image['src']) && is_string($image['src']) ? $image['src'] : (isset($image['url']) && is_string($image['url']) ? $image['url'] : '')) : (is_string($image) ? $image : '');
            $src = trim($src);
            $alt = self::declaredValue($attrs, $pair['alt']);
            $alt = is_string($alt) ? trim($alt) : '';
            // The generic search below must not count this picture again.
            unset($attrs[(string) strtok($pair['src'], '.')]);
            if ($src === '' || self::isPlaceholderImage($src) || self::isDynamic($src)) {
                continue;
            }
            if ($alt === '' && is_array($image) && isset($image['alt']) && is_string($image['alt'])) {
                $alt = trim($image['alt']);
            }
            if ($alt === '') {
                $missing++;
                $emptyAltFields[] = $pair['alt'] . '.desktop.value';
            }
        }
        self::eachImage($attrs, [], static function (array $image) use (&$missing): void {
            $src = isset($image['src']) && is_string($image['src']) ? trim($image['src']) : (isset($image['url']) && is_string($image['url']) ? trim($image['url']) : '');
            if ($src === '' || self::isPlaceholderImage($src) || self::isDynamic($src)) {
                return;
            }
            $alt = '';
            foreach (['alt', 'titleText'] as $key) {
                if ($alt === '' && isset($image[$key]) && is_string($image[$key])) {
                    $alt = trim($image[$key]);
                }
            }
            if ($alt === '') {
                $missing++;
            }
        });
        if ($missing > 0) {
            $add(self::WARNING, 'image_no_alt', $missing === 1 ? 'An image has no alt text.' : $missing . ' images have no alt text.',
                $emptyAltFields !== []
                    ? 'Describe what each picture shows with update_module: this module keeps its alt texts in ' . implode(' and ', $emptyAltFields) . '.'
                    : 'Describe what each picture shows in its alt field (for divi/image: image.innerContent.desktop.value.alt) with update_module.');
        }
    }

    public static function isPlaceholderImage(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (strpos($value, Validator::PLACEHOLDER_URL) !== false) {
            return true;
        }
        if (strpos($value, 'data:image/svg+xml;base64,') === 0) {
            $data = substr($value, 26, 60);
            foreach (self::DIVI_PLACEHOLDER_IMAGES as $start) {
                if (strpos($data, $start) === 0) {
                    return true;
                }
            }
            return false;
        }
        if (preg_match('~^(?:https?:)?//([^/?#:]+)~i', $value, $m) !== 1) {
            return false;
        }
        $host = strtolower($m[1]);
        foreach (self::PLACEHOLDER_IMAGE_HOSTS as $known) {
            if ($host === $known || substr($host, -strlen('.' . $known)) === '.' . $known) {
                return true;
            }
        }
        return false;
    }

    /**
     * Content images, in the shapes the SEO audit reads: an object with a string "src" at
     * ...innerContent.<breakpoint>.value, and list items under innerContent with a src (or a url next to alt).
     *
     * @param mixed $value
     * @param string[] $keys
     */
    private static function eachImage($value, array $keys, callable $visit): void
    {
        if (!is_array($value) || (count($keys) > 0 && in_array((string) end($keys), self::MEDIA_KEYS, true))) {
            return;
        }
        if (in_array('innerContent', $keys, true)) {
            $hasSrc = isset($value['src']) && is_string($value['src']);
            $galleryItem = isset($value['url']) && is_string($value['url']) && array_key_exists('alt', $value);
            if ($hasSrc || $galleryItem) {
                $visit($value);
                return;
            }
        }
        foreach ($value as $key => $child) {
            self::eachImage($child, array_merge($keys, [(string) $key]), $visit);
        }
    }

    // ------------------------------------------------------------------ forms

    private static function contactForm(string $name, array $attrs, callable $add): void
    {
        if ($name !== 'divi/contact-form') {
            return;
        }
        $receiver = self::dig($attrs, ['email', 'advanced', 'receiver', 'desktop', 'value']);
        if (!is_string($receiver) || trim($receiver) === '') {
            $receiver = self::dig($attrs, ['module', 'advanced', 'email', 'desktop', 'value']);
        }
        $receiver = is_string($receiver) ? trim($receiver) : '';
        if ($receiver === '') {
            $add(self::ERROR, 'form_no_recipient', 'The contact form has no recipient address; Divi then sends the messages to the WordPress admin address, which is often not the site owner\'s.',
                'Ask the user which address receives the messages and set it in the form\'s e-mail setting (look the path up with get_attribute_reference for divi/contact-form, group email) with update_module.');
        } elseif (!self::isDynamic($receiver) && strpos($receiver, '@') === false) {
            $add(self::ERROR, 'form_no_recipient', 'The recipient of the contact form is not an e-mail address.', 'Set a real address in the form\'s e-mail setting with update_module.');
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param mixed $value
     * @param string[] $keys
     */
    private static function eachString($value, array $keys, callable $visit): void
    {
        if (is_string($value)) {
            $visit($value, $keys);
            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                self::eachString($child, array_merge($keys, [(string) $key]), $visit);
            }
        }
    }

    /** True when a breakpoint/state tree (innerContent) holds visible text anywhere. */
    private static function anyText($tree): bool
    {
        $found = false;
        self::eachString($tree, [], static function (string $value) use (&$found): void {
            if (self::text($value) !== '') {
                $found = true;
            }
        });
        return $found;
    }

    private static function anyMatch($tree, string $pattern): bool
    {
        $found = false;
        self::eachString($tree, [], static function (string $value) use (&$found, $pattern): void {
            if (preg_match($pattern, $value) === 1) {
                $found = true;
            }
        });
        return $found;
    }

    /** Dynamic content and variables are filled in by Divi when the page is shown. */
    private static function isDynamic(string $value): bool
    {
        return strpos($value, '$variable(') !== false;
    }

    /** @param mixed $value */
    private static function text($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $text = html_entity_decode(strip_tags((string) preg_replace('#</?(?:p|br|div|li|h[1-6])\b[^>]*>#i', ' ', $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $squashed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        return trim($squashed === null ? $text : $squashed);
    }

    private static function clip(string $text): string
    {
        if (function_exists('mb_strlen') && mb_strlen($text) > self::CLIP) {
            return mb_substr($text, 0, self::CLIP) . '...';
        }
        return strlen($text) > self::CLIP && !function_exists('mb_strlen') ? substr($text, 0, self::CLIP) . '...' : $text;
    }

    /**
     * @param mixed $root
     * @param string[] $keys
     * @return mixed null when the path does not exist
     */
    private static function dig($root, array $keys)
    {
        foreach ($keys as $key) {
            if (!is_array($root) || !array_key_exists($key, $root)) {
                return null;
            }
            $root = $root[$key];
        }
        return $root;
    }

    /** @return array<mixed> the attributes as nested arrays */
    private static function plain(\stdClass $attrs): array
    {
        $decoded = json_decode((string) json_encode($attrs, JSON_INVALID_UTF8_SUBSTITUTE), true);
        return is_array($decoded) ? $decoded : [];
    }
}
