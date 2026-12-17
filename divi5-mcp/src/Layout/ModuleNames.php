<?php
namespace Divi5Mcp\Layout;

/**
 * Which block names are Divi 5 modules. Every "divi/..." block is one; a block of another namespace is one when the
 * site's Divi module library registered it (a plugin with its own native Divi 5 modules). Pure: the site answers
 * through a resolver that is asked once per name; without a resolver only "divi/" names are modules.
 */
final class ModuleNames
{
    const CORE = 'divi/';

    /** @var callable|null fn(string $name): ?bool; null = cannot tell yet (not remembered) */
    private static $resolver = null;
    /** @var array<string, bool> */
    private static array $known = [];

    /** @param callable|null $resolver fn(string $name): ?bool */
    public static function useResolver(?callable $resolver): void
    {
        self::$resolver = $resolver;
        self::$known = [];
    }

    /**
     * Marks names as Divi modules of another plugin (tests, or a caller that already knows them).
     *
     * @param string[] $names
     */
    public static function register(array $names): void
    {
        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                self::$known[$name] = true;
            }
        }
    }

    public static function reset(): void
    {
        self::$resolver = null;
        self::$known = [];
    }

    /** True for a Divi module: a "divi/" block, or a block of another plugin that Divi's module library registered. */
    public static function isModule(?string $name): bool
    {
        $name = (string) $name;
        if ($name === '') {
            return false;
        }
        if (strpos($name, self::CORE) === 0) {
            return true;
        }
        if (isset(self::$known[$name])) {
            return self::$known[$name];
        }
        if (self::$resolver === null) {
            return false;
        }
        try {
            $answer = call_user_func(self::$resolver, $name);
        } catch (\Throwable $e) {
            $answer = null;
        }
        if ($answer === null) {
            return false;
        }
        self::$known[$name] = (bool) $answer;
        return self::$known[$name];
    }

    /** A Divi module that does not come from Divi itself. */
    public static function isThirdParty(?string $name): bool
    {
        return strpos((string) $name, self::CORE) !== 0 && self::isModule($name);
    }

    /** "acme" for "acme/gallery"; "" when the name has no namespace. */
    public static function namespaceOf(string $name): string
    {
        $slash = strpos($name, '/');
        return $slash === false ? '' : substr($name, 0, $slash);
    }
}
