<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\ContactFormExample;
use Divi5Mcp\Design\Examples;
use Divi5Mcp\Layout\AttributeReference;
use PHPUnit\Framework\TestCase;

/** Uses the synthetic contact form metadata of the integration stack (tests/integration/mu-plugins/fake-contact-form.json). */
final class ContactFormExampleTest extends TestCase
{
    private static function meta(): array
    {
        $all = json_decode((string) file_get_contents(dirname(__DIR__) . '/integration/mu-plugins/fake-contact-form.json'), true);
        unset($all['_note']);
        return $all;
    }

    public function testTheReferenceListsContentSideSettingsAndPaths(): void
    {
        $form = self::meta()['divi/contact-form']['attributes'];
        $groups = array_column(AttributeReference::groups($form), null, 'group');
        foreach (['title.innerContent', 'successMessage.innerContent', 'button.innerContent', 'module.advanced.email', 'module.advanced.redirect'] as $g) {
            $this->assertArrayHasKey($g, $groups, $g . ' is listed');
        }
        $this->assertSame('content', $groups['title.innerContent']['kind']);
        $this->assertSame('Email', $groups['module.advanced.email']['label']);
        $paths = array_column(AttributeReference::settablePaths($form), 'label', 'path');
        $this->assertSame('Email', $paths['module.advanced.email.desktop.value']);
        $this->assertSame('Redirect URL', $paths['module.advanced.redirect.desktop.value.redirectUrl']);
        $this->assertSame('Submit Button', $paths['button.innerContent.desktop.value.text']);
        $this->assertArrayNotHasKey('module.decoration.spacing.desktop.value', $paths, 'design groups are not in the flat list');

        $field = AttributeReference::settablePaths(self::meta()['divi/contact-field']['attributes']);
        $this->assertContains('fieldItem.advanced.required.desktop.value', array_column($field, 'path'));
    }

    public function testBareKeysResolveAndWrongNamesGetSuggestions(): void
    {
        $form = self::meta()['divi/contact-form']['attributes'];
        $groups = AttributeReference::groups($form);
        $this->assertSame('module.advanced.email', AttributeReference::resolveGroup('email', $groups));
        $this->assertSame('module.advanced.email', AttributeReference::resolveGroup('module.advanced.email', $groups));
        $this->assertNull(AttributeReference::resolveGroup('innerContent', $groups), 'ambiguous: several elements have it');
        $s = AttributeReference::suggest('emailAddress', $groups, AttributeReference::settablePaths($form));
        $this->assertContains('module.advanced.email', $s);
        $s2 = AttributeReference::suggest('module.content.success', $groups, AttributeReference::settablePaths($form));
        $this->assertContains('successMessage.innerContent', $s2, 'found through the label');
    }

    public function testRolesAreFoundByLabelAndKey(): void
    {
        $m = self::meta();
        $found = ContactFormExample::resolve($m['divi/contact-form']['attributes'], ContactFormExample::FORM_ROLES);
        $this->assertSame([
            'recipient' => 'module.advanced.email.desktop.value',
            'title' => 'title.innerContent.desktop.value',
            'success_message' => 'successMessage.innerContent.desktop.value',
            'use_redirect' => 'module.advanced.redirect.desktop.value.useRedirect',
            'redirect_url' => 'module.advanced.redirect.desktop.value.redirectUrl',
            'captcha' => 'module.advanced.spamProtection.desktop.value.captcha',
            'custom_message' => 'module.advanced.customMessage.desktop.value',
            'button_text' => 'button.innerContent.desktop.value.text',
        ], $found);
        foreach (['Success Message Text Color' => 'success_message', 'Captcha Text' => 'captcha', 'Captcha Field Background' => 'captcha'] as $label => $role) {
            $this->assertSame(0, preg_match(ContactFormExample::FORM_ROLES[$role][0], $label), $label . ' is not the ' . $role . ' setting');
        }
        $field = ContactFormExample::resolve($m['divi/contact-field']['attributes'], ContactFormExample::FIELD_ROLES);
        $this->assertSame('fieldItem.advanced.id.desktop.value', $field['id']);
        $this->assertSame('fieldItem.innerContent.desktop.value', $field['title']);
        $this->assertSame('fieldItem.advanced.fullwidth.desktop.value', $field['fullwidth']);
    }

    public function testTheExampleIsAFormWithThreeFieldsAndAStyledButton(): void
    {
        $m = self::meta();
        $ex = Examples::build('contact_form', ['colors' => ['primary' => '#1b4d3e', 'accent' => '#c8553d']], [], static function (string $module) use ($m): ?array {
            return isset($m[$module]) ? $m[$module] : null;
        });
        $json = json_decode((string) json_encode($ex['layout']), true);
        $form = $json[0]['children'][0]['children'][0]['children'][1];
        $this->assertSame('divi/contact-form', $form['module']);
        $this->assertStringStartsWith('REPLACE:', $form['attrs']['module']['advanced']['email']['desktop']['value']);
        $this->assertSame('on', $form['attrs']['button']['decoration']['button']['desktop']['value']['enable']);
        $this->assertCount(3, $form['children']);
        $this->assertSame(['name', 'email', 'message'], array_map(function ($c) {
            return $c['attrs']['fieldItem']['advanced']['id']['desktop']['value'];
        }, $form['children']));
        $this->assertSame('email', $form['children'][1]['attrs']['fieldItem']['advanced']['type']['desktop']['value']);
        $this->assertContains('form recipient: module.advanced.email.desktop.value', $ex['notes']);
        $this->assertSame([], array_values(array_filter($ex['warnings'], function ($w) {
            return strpos($w, 'Not found') !== false;
        })), 'every role found');
    }

    public function testWithoutTheModuleTheKindSaysSo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('divi/contact-form');
        Examples::build('contact_form', [], [], static function (string $module): ?array {
            return null;
        });
    }
}
