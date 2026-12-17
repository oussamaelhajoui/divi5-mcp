<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Interactions;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\ModuleClone;
use Divi5Mcp\Layout\ModuleLock;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageStore;

/**
 * lock_module, unlock_module and duplicate_module (group "pages"): Divi's element lock and "Duplicate", by the path
 * get_page returns. The lock is the block attribute locked.desktop.value ("on" / "off").
 */
final class ModuleLockTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $postId = ['type' => 'integer', 'description' => 'ID of the page.'];
        $path = ['type' => 'string', 'description' => 'Path of the module as returned by get_page, for example "0.0.1".'];
        $expectedHash = ['type' => 'string', 'description' => 'The module\'s hash from get_page or a previous write response. Required unless expected_content_hash is passed.'];
        $expectedContent = ['type' => 'string', 'description' => 'The content_hash from your latest get_page call or the previous write response.'];

        $registry->register(new Tool(
            'lock_module',
            'Locks a section, row, column or module the way Divi\'s "Lock" does, so it cannot be changed by accident: the Visual Builder refuses to edit it and everything inside it, and update_module, move_module, delete_module and insert_module refuse too unless force is true. Call get_page first; expected_hash or expected_content_hash is required. Returns the new hash and content_hash. The page looks the same to visitors.',
            ['post_id' => $postId, 'path' => $path, 'expected_hash' => $expectedHash, 'expected_content_hash' => $expectedContent],
            ['post_id', 'path'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'lockModule']
        ));

        $registry->register(new Tool(
            'unlock_module',
            'Removes Divi\'s lock from a section, row, column or module, so it can be edited again. A module inside a locked parent stays protected until the parent is unlocked (the answer says which). Ask the user before unlocking something they locked. Call get_page first; expected_hash or expected_content_hash is required.',
            ['post_id' => $postId, 'path' => $path, 'expected_hash' => $expectedHash, 'expected_content_hash' => $expectedContent],
            ['post_id', 'path'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'unlockModule']
        ));

        $registry->register(new Tool(
            'duplicate_module',
            'Copies a module with everything inside it and puts the copy right after the original, like "Duplicate" in the Visual Builder. Interaction targets and loops inside the copy get new ids, so it does not share them with the original; a locked module is copied locked. Call get_page first; expected_hash or expected_content_hash is required. Returns the copy\'s path and hash and the new content_hash; paths of later siblings shift by one.',
            ['post_id' => $postId, 'path' => $path, 'expected_hash' => $expectedHash, 'expected_content_hash' => $expectedContent, 'force' => ['type' => 'boolean', 'description' => 'true: also copy a module that sits inside a locked parent (the copy changes that parent). Default false.']],
            ['post_id', 'path'],
            'pages',
            Tool::RISK_WRITE,
            'edit_posts',
            [self::class, 'duplicateModule']
        ));
    }

    public static function lockModule(array $args): array
    {
        return self::setLock($args, true);
    }

    public static function unlockModule(array $args): array
    {
        return self::setLock($args, false);
    }

    private static function setLock(array $args, bool $lock): array
    {
        return ContentTools::guard(function () use ($args, $lock) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);
            $path = self::pathArg($args);
            ContentTools::assertExpected($args, $layout, $path);

            $node = $layout->find($path);
            if (!ModuleNames::isModule($node->name)) {
                throw new ToolException(sprintf('Only Divi modules can be locked; "%s" at path "%s" is not one.', (string) $node->name, $path));
            }
            $was = ModuleLock::isLocked($node);
            if ($was === $lock) {
                $state = [
                    'post_id' => (int) $post->ID,
                    'saved' => false,
                    'path' => $path,
                    'module' => (string) $node->name,
                    'locked' => $lock,
                    'hash' => $layout->hashOf($path),
                    'content_hash' => $layout->contentHash(),
                    'message' => $lock ? 'This module was already locked. Nothing was changed.' : 'This module was not locked itself. Nothing was changed.',
                ];
                return self::withCover($state, $layout, $path);
            }

            $layout->updateAttrs($path, ModuleLock::patch($lock));
            $report = PageStore::save($post, $layout, $before);
            $report['path'] = $path;
            $report['module'] = (string) $node->name;
            $report['locked'] = $lock;
            $report['hash'] = $layout->hashOf($path);
            return self::withCover($report, $layout, $path);
        });
    }

    /** Says when a parent's lock still covers the module. */
    private static function withCover(array $report, Layout $layout, string $path): array
    {
        $cover = ModuleLock::lockedOnPath($layout->roots(), $path);
        if ($cover !== null && $cover !== $path) {
            $report['locked_by_parent'] = $cover;
            $report['note'] = sprintf('The module at "%s" above it is locked, so this module stays protected until that one is unlocked.', $cover);
        }
        return $report;
    }

    public static function duplicateModule(array $args): array
    {
        return ContentTools::guard(function () use ($args) {
            $loaded = PageStore::load(ContentTools::intArg($args, 'post_id', 0));
            $post = $loaded['post'];
            $layout = $loaded['layout'];
            $before = ContentTools::parseContent((string) $post->post_content);
            $path = self::pathArg($args);
            ContentTools::assertExpected($args, $layout, $path);

            $node = $layout->find($path);
            $copied = ModuleClone::copy([$node], [Interactions::class, 'newId']);
            $copy = $copied['nodes'][0];

            $cut = strrpos($path, '.');
            $parentPath = $cut === false ? null : substr($path, 0, $cut);
            $index = (int) ($cut === false ? $path : substr($path, $cut + 1));
            $cover = $parentPath === null ? null : ModuleLock::lockedOnPath($layout->roots(), $parentPath);
            if ($cover !== null && !ContentTools::boolArg($args, 'force', false)) {
                throw new ToolException(ModuleLock::refusal('duplicated', $path, $cover));
            }
            $newPath = $layout->insert($parentPath, $index + 1, $copy);
            self::makeFieldIdUnique($layout, $parentPath, $newPath);

            $report = PageStore::save($post, $layout, $before);
            $report['source_path'] = $path;
            $report['path'] = $newPath;
            $report['module'] = (string) $copy->name;
            $report['hash'] = $layout->hashOf($newPath);
            $report['new_interaction_targets'] = count($copied['targets']);
            if (ModuleLock::isLocked($copy)) {
                $report['locked'] = true;
                $report['note'] = 'The original is locked, so the copy is locked too. Use unlock_module on the copy before changing it.';
            }
            $report['next_step'] = ContentTools::NEXT_STEP;
            SeoTools::attachCheck($report, $layout, (int) $post->ID);
            return $report;
        });
    }

    /**
     * A copied contact form field must not share its field id with a sibling (Divi's clone filter appends _2, _3, ...).
     */
    private static function makeFieldIdUnique(Layout $layout, ?string $parentPath, string $newPath): void
    {
        $copy = $layout->find($newPath);
        $id = self::fieldId($copy);
        if ($copy->name !== 'divi/contact-field' || $id === '' || $parentPath === null) {
            return;
        }
        $taken = [];
        foreach ($layout->find($parentPath)->children as $sibling) {
            if ($sibling !== $copy && self::fieldId($sibling) !== '') {
                $taken[] = self::fieldId($sibling);
            }
        }
        $layout->updateAttrs($newPath, ['fieldItem' => ['advanced' => ['id' => ['desktop' => ['value' => ModuleClone::uniqueFieldId($id, $taken)]]]]]);
    }

    private static function fieldId(Node $node): string
    {
        $value = $node->attrs;
        foreach (['fieldItem', 'advanced', 'id', 'desktop', 'value'] as $key) {
            if (!($value instanceof \stdClass) || !property_exists($value, $key)) {
                return '';
            }
            $value = $value->{$key};
        }
        return is_string($value) ? $value : '';
    }

    private static function pathArg(array $args): string
    {
        $path = ContentTools::strArg($args, 'path');
        if ($path === null || $path === '') {
            throw new ToolException('"path" is required. Call get_page to find the path of the module, for example "0.0.1".');
        }
        return $path;
    }
}
