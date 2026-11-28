<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\DeliveryCheck;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class DeliveryCheckTest extends TestCase
{
    private function module(string $name, ?array $attrs = null, array $children = []): Node
    {
        return Node::block($name, $attrs === null ? null : Values::toObject($attrs), $children);
    }

    /** One section > row > column holding the given modules: the first module is at path 0.0.0.0. */
    private function page(Node ...$modules): array
    {
        return [$this->module('divi/section', [], [$this->module('divi/row', [], [$this->module('divi/column', [], $modules)])])];
    }

    private function value($value): array
    {
        return ['innerContent' => ['desktop' => ['value' => $value]]];
    }

    private function text(string $html): Node
    {
        return $this->module('divi/text', ['content' => $this->value($html)]);
    }

    private function button(string $text, string $url, array $more = []): Node
    {
        return $this->module('divi/button', ['button' => $this->value(['text' => $text, 'linkUrl' => $url])] + $more);
    }

    private function image(string $src, ?string $alt): Node
    {
        return $this->module('divi/image', ['image' => $this->value(['src' => $src] + ($alt === null ? [] : ['alt' => $alt]))]);
    }

    /** @return string[] the rules found, in order */
    private function rules(array $findings): array
    {
        return array_column($findings, 'rule');
    }

    private function check(Node ...$modules): array
    {
        return DeliveryCheck::check($this->page(...$modules), ['link_status' => static function (string $url): ?array {
            if ($url === '/draft-page/') {
                return ['status' => 'draft', 'title' => 'Draft page'];
            }
            return $url === '/live-page/' ? ['status' => 'publish', 'title' => 'Live page'] : null;
        }]);
    }

    public function testCleanPageHasNoFindings(): void
    {
        $findings = $this->check(
            $this->module('divi/heading', ['title' => $this->value('Welcome')]),
            $this->text('<p>We repair bikes. <a href="/live-page/">Our prices</a>, <a href="#contact">contact</a>, <a href="tel:+31201234567">call</a>.</p>'),
            $this->image('/wp-content/uploads/2026/11/shop.webp', 'The shop front'),
            $this->button('See our prices', '/live-page/'),
            $this->module('divi/blurb', ['title' => $this->value('Fast'), 'content' => $this->value('<p>Same day.</p>')]),
            $this->module('divi/contact-form', ['email' => ['advanced' => ['receiver' => ['desktop' => ['value' => 'owner@shop.test']]]]])
        );
        $this->assertSame([], $findings);
        $this->assertSame(['ready' => true, 'errors' => 0, 'warnings' => 0], DeliveryCheck::summary($findings));
    }

    public function testFindingShape(): void
    {
        $findings = $this->check($this->text('<p>ok</p>'), $this->button('More', '#'));
        $this->assertCount(1, $findings);
        $this->assertSame(['level', 'rule', 'area', 'path', 'module', 'message', 'fix'], array_keys($findings[0]));
        $this->assertSame('error', $findings[0]['level']);
        $this->assertSame('link_placeholder', $findings[0]['rule']);
        $this->assertSame('page', $findings[0]['area']);
        $this->assertSame('0.0.0.1', $findings[0]['path']);
        $this->assertSame('divi/button', $findings[0]['module']);
        $this->assertNotSame('', $findings[0]['fix']);
        $this->assertSame(['ready' => false, 'errors' => 1, 'warnings' => 0], DeliveryCheck::summary($findings));

        $header = DeliveryCheck::check($this->page($this->button('More', '#')), ['area' => 'header']);
        $this->assertSame('header', $header[0]['area']);
    }

    /** @dataProvider deadLinks */
    public function testDeadLinks(Node $module, string $rule): void
    {
        $this->assertSame([$rule], $this->rules($this->check($module)));
    }

    public function deadLinks(): array
    {
        return [
            'button to #' => [$this->button('More', '#'), 'link_placeholder'],
            'button to javascript' => [$this->button('More', 'javascript:void(0)'), 'link_javascript'],
            'button to a draft' => [$this->button('More', '/draft-page/'), 'link_unpublished'],
            'text link to #' => [$this->text('<p>Read <a class="x" href="#">more</a></p>'), 'link_placeholder'],
            'text link empty' => [$this->text("<p>Read <a href=''>more</a></p>"), 'link_empty'],
            'text link javascript' => [$this->text('<p><a href="JavaScript:alert(1)">more</a></p>'), 'link_javascript'],
            'text link to a draft' => [$this->text('<p><a href="/draft-page/">more</a></p>'), 'link_unpublished'],
            'image link to #' => [$this->module('divi/image', ['image' => $this->value(['src' => '/a.webp', 'alt' => 'A', 'linkUrl' => '#'])]), 'link_placeholder'],
            'module link to #' => [$this->module('divi/text', ['content' => $this->value('<p>Hi</p>'), 'module' => ['advanced' => ['link' => ['desktop' => ['value' => ['url' => '#']]]]]]), 'link_placeholder'],
            'blurb title link to a draft' => [$this->module('divi/blurb', ['title' => $this->value(['text' => 'x', 'url' => '/draft-page/']), 'content' => $this->value('<p>Text</p>')]), 'link_unpublished'],
        ];
    }

    public function testLinksThatAreFine(): void
    {
        $findings = $this->check(
            $this->button('Anchor', '#prices'),
            $this->button('Live', '/live-page/'),
            $this->button('Elsewhere', 'https://other.example.org/x'),
            $this->button('Dynamic', '$variable({"type":"content","value":{"name":"post_link"}})$'),
            $this->text('<p><a name="top"></a><a href="mailto:info@shop.test">mail</a></p>'),
            // A background image url is not a link.
            $this->module('divi/text', ['content' => $this->value('<p>Hi</p>'), 'module' => ['decoration' => ['background' => ['desktop' => ['value' => ['image' => ['url' => '#']]]]]]])
        );
        $this->assertSame([], $findings);
    }

    public function testDraftTargetIsNamedOnceAndWithoutAStatusSourceNothingIsClaimed(): void
    {
        $findings = $this->check($this->text('<p><a href="/draft-page/">a</a> <a href="/draft-page/">b</a></p>'));
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('"Draft page"', $findings[0]['message']);
        $this->assertStringContainsString('status "draft"', $findings[0]['message']);

        $this->assertSame([], DeliveryCheck::check($this->page($this->button('More', '/draft-page/'))));
    }

    public function testButtonWithoutUrl(): void
    {
        $this->assertSame(['button_no_url'], $this->rules($this->check($this->button('Book now', ''))));
        $this->assertSame(['button_no_url'], $this->rules($this->check($this->module('divi/button', ['button' => $this->value(['text' => 'Book now'])]))));
        $this->assertSame(['button_no_url'], $this->rules($this->check($this->module('divi/cta', ['title' => $this->value('Ready?'), 'button' => $this->value(['text' => 'Start'])]))));
        $this->assertSame(['button_no_url'], $this->rules($this->check($this->module('divi/fullwidth-header', ['buttonTwo' => $this->value(['text' => 'Start', 'linkUrl' => ' '])]))));

        // With a link, or as the trigger of an interaction (a popup), it is fine.
        $this->assertSame([], $this->check($this->button('Book now', '/live-page/')));
        $popup = ['module' => ['decoration' => ['interactions' => ['desktop' => ['value' => ['interactions' => [['trigger' => 'click']]]]]]]];
        $this->assertSame([], $this->check($this->button('Open menu', '', $popup)));
        // The submit button of a form has no link of its own.
        $this->assertSame([], $this->check($this->module('divi/signup', ['button' => $this->value(['text' => 'Subscribe'])])));
        // A call to action without a button label shows no button.
        $this->assertSame([], $this->check($this->module('divi/cta', ['title' => $this->value('Ready?'), 'button' => $this->value(['text' => ''])])));
    }

    public function testEmptyButtonAndButtonWithoutLabelAreWarnings(): void
    {
        $empty = $this->check($this->button('', ''));
        $this->assertSame(['button_empty'], $this->rules($empty));
        $this->assertSame('warning', $empty[0]['level']);
        $noLabel = $this->check($this->button('', '/live-page/'));
        $this->assertSame(['button_no_label'], $this->rules($noLabel));
        $this->assertSame('warning', $noLabel[0]['level']);
    }

    /** @dataProvider emptyModules */
    public function testEmptyModules(Node $module, string $rule): void
    {
        $findings = $this->check($module);
        $this->assertSame([$rule], $this->rules($findings));
        $this->assertSame('error', $findings[0]['level']);
    }

    public function emptyModules(): array
    {
        return [
            'heading without text' => [$this->module('divi/heading', ['title' => $this->value('  ')]), 'empty_module'],
            'heading without title' => [$this->module('divi/heading', ['module' => ['meta' => []]]), 'empty_module'],
            'heading without attributes' => [$this->module('divi/heading'), 'empty_module'],
            'text with empty paragraph' => [$this->text('<p>&nbsp;</p>'), 'empty_module'],
            'image without source' => [$this->module('divi/image', ['image' => $this->value(['src' => '', 'alt' => 'x'])]), 'image_missing'],
            'image without attributes' => [$this->module('divi/image'), 'empty_module'],
            'blurb without anything' => [$this->module('divi/blurb', ['title' => $this->value(''), 'imageIcon' => $this->value(['useIcon' => 'off'])]), 'empty_module'],
            'accordion item without title' => [$this->module('divi/accordion-item', ['content' => $this->value('<p>Answer</p>')]), 'empty_module'],
        ];
    }

    public function testModulesWithContentAreNotEmpty(): void
    {
        $findings = $this->check(
            $this->module('divi/heading', ['title' => ['innerContent' => ['tablet' => ['value' => 'Only on tablet']]]]),
            $this->text('<p><img src="/a.webp" alt="A"></p>'),
            $this->module('divi/blurb', ['imageIcon' => $this->value(['src' => '/icon.svg', 'alt' => 'Icon'])]),
            $this->module('divi/blurb', ['imageIcon' => $this->value(['useIcon' => 'on', 'icon' => ['unicode' => '&#x21;']])]),
            $this->module('divi/blurb', ['content' => $this->value('<p>Only text</p>')]),
            $this->module('divi/divider')
        );
        $this->assertSame([], $findings);
    }

    /** @dataProvider placeholderTexts */
    public function testPlaceholderTexts(string $text, ?string $rule, ?string $level = 'error'): void
    {
        $kind = DeliveryCheck::placeholderKind($text);
        if ($rule === null) {
            $this->assertNull($kind, $text);
            return;
        }
        $this->assertNotNull($kind, $text);
        $this->assertSame($level, $kind[0]);
        $this->assertSame($rule, $kind[1]);
    }

    public function placeholderTexts(): array
    {
        return [
            ['<p>Lorem ipsum dolor sit amet, consectetur.</p>', 'placeholder_text'],
            ['LOREM IPSUM', 'placeholder_text'],
            ['Your Title Goes Here', 'placeholder_text'],
            ['Subtitle goes Here', 'placeholder_text'],
            ['Name Goes Here', 'placeholder_text'],
            ['<p>Your content goes here. Edit or remove this text inline or in the module Content settings.</p>', 'placeholder_text'],
            ['<h2>Your headline goes here</h2>', 'placeholder_text'],
            ['Insert your text here', 'placeholder_text'],
            ['Add a description here', 'placeholder_text'],
            ['REPLACE: the headline', 'placeholder_text'],
            ['<h1>REPLACE: page title</h1>', 'placeholder_text'],
            ['This is placeholder text.', 'placeholder_text'],
            ['Click Here', 'placeholder_label', 'warning'],
            ['click here', 'placeholder_label', 'warning'],
            ['Click here to see our prices', null],
            ['We repair every bike within a day.', null],
            ['Come here for a coffee', null],
            ['Add your bike to the waiting list', null],
            ['', null],
            ['$variable({"type":"content","value":{"name":"post_title"}})$', null],
        ];
    }

    public function testPlaceholderTextIsFoundInAnyContentField(): void
    {
        $findings = $this->check(
            $this->module('divi/heading', ['title' => $this->value('Your Title Goes Here')]),
            $this->module('divi/testimonial', ['author' => $this->value('Name Goes Here'), 'content' => $this->value('<p>Lorem ipsum dolor.</p>')]),
            $this->button('Click Here', '/live-page/'),
            // Outside innerContent (an admin label) it is not page text.
            $this->module('divi/text', ['content' => $this->value('<p>Real</p>'), 'module' => ['meta' => ['adminLabel' => ['desktop' => ['value' => 'Lorem ipsum block']]]]])
        );
        $this->assertSame(['placeholder_text', 'placeholder_text', 'placeholder_label'], $this->rules($findings));
        $this->assertSame(['0.0.0.0', '0.0.0.1', '0.0.0.2'], array_column($findings, 'path'));
        $this->assertStringContainsString('title.innerContent.desktop.value', $findings[0]['fix']);
        $this->assertSame('warning', $findings[2]['level']);
    }

    public function testDiviSampleVideo(): void
    {
        $video = $this->module('divi/video', ['video' => $this->value(['src' => 'https://www.youtube.com/watch?v=FkQuawiGWUw'])]);
        $this->assertSame(['placeholder_video'], $this->rules($this->check($video)));
        $real = $this->module('divi/video', ['video' => $this->value(['src' => 'https://www.youtube.com/watch?v=abcdefghijk'])]);
        $this->assertSame([], $this->check($real));
    }

    /** @dataProvider placeholderImages */
    public function testPlaceholderImageDetection(string $src, bool $expected): void
    {
        $this->assertSame($expected, DeliveryCheck::isPlaceholderImage($src), $src);
    }

    public function placeholderImages(): array
    {
        return [
            ['data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTA4MCIgaGVpZ2h0PSI1NDAiIHZpZXdCb3g9IjAgMCAxMDgwIDU0MCI', true],
            ['data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iNTAwIiBoZWlnaHQ9IjUwMCIgdmlld0JveD0i', true],
            ['data:image/svg+xml;base64,PHN2ZyBpZD0ibXlTdmdFbGVtZW50IiB3aWR0aD0iNTQwIg', true],
            ['REPLACE_WITH_IMPORTED_MEDIA_URL', true],
            ['https://via.placeholder.com/600x400', true],
            ['//placehold.co/600x400', true],
            ['https://images.example.com/a.jpg', true],
            ['data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcv', false],
            ['/wp-content/uploads/2026/11/placeholder.com-logo.webp', false],
            ['https://shop.test/wp-content/uploads/a.webp', false],
            ['https://notplacehold.co/a.png', false],
            ['', false],
        ];
    }

    public function testPlaceholderImagesAreErrorsAlsoAsBackground(): void
    {
        $findings = $this->check(
            $this->image('data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTA4MCIgaGVpZ2h0PSI1NDAiIHZpZXdCb3g9', 'x'),
            $this->module('divi/text', ['content' => $this->value('<p>Hi</p>'), 'module' => ['decoration' => ['background' => ['desktop' => ['value' => ['image' => ['url' => 'https://picsum.photos/1200/600']]]]]]])
        );
        $this->assertSame(['placeholder_image', 'placeholder_image'], $this->rules($findings));
        $this->assertSame('error', $findings[0]['level']);
        $this->assertStringContainsString('module.decoration.background.desktop.value.image.url', $findings[1]['fix']);
    }

    public function testMissingAltIsAWarning(): void
    {
        $findings = $this->check($this->image('/a.webp', null), $this->image('/b.webp', '  '), $this->image('/c.webp', 'A bike'));
        $this->assertSame(['image_no_alt', 'image_no_alt'], $this->rules($findings));
        $this->assertSame('warning', $findings[0]['level']);
        $this->assertSame(['ready' => true, 'errors' => 0, 'warnings' => 2], DeliveryCheck::summary($findings));

        // A gallery counts its items; a background image and a video need no alt.
        $gallery = $this->module('divi/gallery', ['gallery' => ['innerContent' => ['desktop' => ['value' => [
            ['url' => '/1.webp', 'alt' => ''], ['url' => '/2.webp', 'alt' => 'Two'], ['url' => '/3.webp', 'alt' => ''],
        ]]]]]);
        $galleryFindings = $this->check($gallery);
        $this->assertSame(['image_no_alt'], $this->rules($galleryFindings));
        $this->assertStringContainsString('2 images have no alt text', $galleryFindings[0]['message']);
        $background = $this->module('divi/text', ['content' => $this->value('<p>Hi</p>'), 'module' => ['decoration' => ['background' => ['desktop' => ['value' => ['image' => ['url' => '/bg.webp']]]]]]]);
        $video = $this->module('divi/video', ['video' => $this->value(['src' => '/film.mp4'])]);
        $this->assertSame([], $this->check($background, $video));
    }

    public function testContactFormRecipient(): void
    {
        $form = function (array $attrs): Node {
            return $this->module('divi/contact-form', $attrs + ['title' => $this->value('Contact')]);
        };
        $missing = $this->check($form([]));
        $this->assertSame(['form_no_recipient'], $this->rules($missing));
        $this->assertSame('error', $missing[0]['level']);
        $this->assertSame(['form_no_recipient'], $this->rules($this->check($form(['email' => ['advanced' => ['receiver' => ['desktop' => ['value' => '  ']]]]]))));
        $this->assertSame(['form_no_recipient'], $this->rules($this->check($form(['email' => ['advanced' => ['receiver' => ['desktop' => ['value' => 'the owner']]]]]))));

        $this->assertSame([], $this->check($form(['email' => ['advanced' => ['receiver' => ['desktop' => ['value' => 'a@shop.test, b@shop.test']]]]])));
        $this->assertSame([], $this->check($form(['module' => ['advanced' => ['email' => ['desktop' => ['value' => 'a@shop.test']]]]])));
        // The address itself is never repeated in a finding.
        $this->assertStringNotContainsString('the owner', json_encode($this->check($form(['email' => ['advanced' => ['receiver' => ['desktop' => ['value' => 'the owner']]]]]))));
        // Other form modules are not Divi contact forms.
        $this->assertSame([], $this->check($this->module('divi/signup', ['title' => $this->value('News')])));
    }

    public function testPathsFollowTheLayoutAndFreeHtmlIsSkipped(): void
    {
        $roots = [
            Node::html("\n"),
            $this->module('divi/section', [], [$this->module('divi/row', [], [$this->module('divi/column', [], [$this->text('<p>ok</p>')])])]),
            Node::html("\n"),
            $this->module('divi/section', [], [
                $this->module('divi/row', [], [
                    $this->module('divi/column', [], [$this->text('<p>ok</p>')]),
                    $this->module('divi/column', [], [$this->text('<p>ok</p>'), $this->button('More', '#')]),
                ]),
            ]),
        ];
        $findings = DeliveryCheck::check($roots);
        $this->assertSame(['1.0.1.1'], array_column($findings, 'path'));
    }
}
