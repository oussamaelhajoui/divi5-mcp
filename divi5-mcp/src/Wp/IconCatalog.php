<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Design\IconSearch;
use Divi5Mcp\Mcp\ToolException;

/**
 * Divi's icon catalogue, read-only.
 * - Divi 5.17+: IconManager::catalog() (server/Packages/IconLibrary/IconManager/IconManager.php), which joins the
 *   built-in sets with the Icon Manager's uploads (attachments with _divi_icon_asset meta) and its collections
 *   (private posts of type divi_icon_collection).
 * - Older Divi 5: the built-in list only, from
 *   includes/builder-5/visual-builder/packages/icon-library/src/components/icon-font/iconList.json.
 */
final class IconCatalog
{
    const MANAGER_CLASS = 'ET\\Builder\\Packages\\IconLibrary\\IconManager\\IconManager';
    const LIST_FILE = 'includes/builder-5/visual-builder/packages/icon-library/src/components/icon-font/iconList.json';
    const MAX_LIST_BYTES = 8000000;

    /**
     * @return array{catalog: array, source: string, custom: bool} custom: the Icon Manager's own collections are included
     * @throws ToolException when no icon list can be read
     */
    public static function load(): array
    {
        $class = self::MANAGER_CLASS;
        if (class_exists($class) && method_exists($class, 'catalog')) {
            try {
                $catalog = $class::catalog();
                if (is_array($catalog) && isset($catalog['icons'], $catalog['collections']) && is_array($catalog['icons']) && count($catalog['icons']) > 0) {
                    return ['catalog' => $catalog, 'source' => 'Divi Icon Manager', 'custom' => true];
                }
            } catch (\Throwable $e) {
                // fall back to the built-in list
            }
        }
        foreach (DiviSource::roots() as $root) {
            $file = $root . '/' . self::LIST_FILE;
            if (!is_file($file) || !is_readable($file) || (int) filesize($file) > self::MAX_LIST_BYTES) {
                continue;
            }
            $rows = json_decode((string) file_get_contents($file), true);
            if (is_array($rows) && count($rows) > 0) {
                return ['catalog' => IconSearch::builtinCatalog($rows), 'source' => 'Divi built-in icon list', 'custom' => false];
            }
        }
        throw new ToolException('Divi\'s icon list was not found on this server: the Icon Manager (Divi 5.17 or later) is not available and iconList.json is not in the Divi theme or the Divi Builder plugin. Icons cannot be searched here; pick one in the Visual Builder instead.');
    }
}
