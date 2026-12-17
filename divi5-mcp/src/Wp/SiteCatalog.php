<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\BlockParser;
use Divi5Mcp\Layout\Catalog;
use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\ModuleRelations;
use Divi5Mcp\Layout\Node;

/**
 * What this site knows about Divi modules: the registered block types plus
 * what the most recently edited Divi posts actually contain.
 */
final class SiteCatalog implements Catalog
{
    const TRANSIENT = 'divi5_mcp_catalog';
    const TTL = 600;
    const RELATIONS_TRANSIENT = 'divi5_mcp_relations_';
    const RELATIONS_TTL = 3600;
    const SAMPLE_POSTS = 100;
    const MAX_SCAN_BYTES = 3000000;
    const MAX_EXAMPLES = 3;
    const EXAMPLE_MAX_JSON = 6000;
    const WRAPPER = 'divi/placeholder';
    const DIVI_LIKE = '<!-- wp:divi/';

    private static ?self $instance = null;

    /** @var array<string, string[]>|null registered block name => top-level attribute keys */
    private ?array $registered = null;
    /** @var array{usage: array<string,int>, keys: array<string,string[]>, pairs: array<string,bool>, examples: array<string,array<string,int>>}|null */
    private ?array $observed = null;
    /** @var array{items: array<string, string[]>, containers: array<string, string[]>}|null */
    private ?array $relations = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function flush(): void
    {
        delete_transient(self::TRANSIENT);
        delete_transient(self::RELATIONS_TRANSIENT . self::relationsKey());
        ThirdPartyModules::flush();
        self::$instance = null;
    }

    public function isEmpty(): bool
    {
        return count($this->names()) === 0;
    }

    public function knows(string $module): bool
    {
        return $module === self::WRAPPER || isset($this->registered()[$module]) || isset($this->observed()['usage'][$module]);
    }

    /**
     * @return string[] sorted names of the Divi modules that are registered or were observed: every divi/ block, and
     *         the blocks of other plugins that Divi's module library registered
     */
    public function names(): array
    {
        $names = array_merge(array_keys($this->registered()), array_keys($this->observed()['usage']));
        $names = array_values(array_unique(array_filter(array_map('strval', $names), static function (string $name): bool {
            return ModuleNames::isModule($name);
        })));
        sort($names);
        return $names;
    }

    /** @return string[] */
    public function attrKeys(string $module): array
    {
        $keys = array_merge(
            isset($this->registered()[$module]) ? $this->registered()[$module] : [],
            isset($this->observed()['keys'][$module]) ? $this->observed()['keys'][$module] : [],
            // Extra attributes that a plugin says it stores on Divi's own blocks are known keys there.
            strpos($module, ModuleNames::CORE) === 0 && isset($this->registered()[$module]) ? ThirdPartyModules::nativeAttributeKeys() : []
        );
        $keys = array_values(array_unique(array_map('strval', $keys)));
        sort($keys);
        return $keys;
    }

    public function pairObserved(?string $parent, string $child): bool
    {
        return isset($this->observed()['pairs'][self::pairKey($parent, $child)]);
    }

    /** @return string[] */
    public function itemsOf(string $container): array
    {
        $relations = $this->relations();
        return isset($relations['items'][$container]) ? $relations['items'][$container] : [];
    }

    /** @return string[] */
    public function containersOf(string $item): array
    {
        $relations = $this->relations();
        return isset($relations['containers'][$item]) ? $relations['containers'][$item] : [];
    }

    /**
     * Container/item pairs from the registered modules' settings (childrenName). Asking Divi for every module's
     * settings is slow, so the result is kept for an hour per Divi version.
     *
     * @return array{items: array<string, string[]>, containers: array<string, string[]>}
     */
    private function relations(): array
    {
        if ($this->relations !== null) {
            return $this->relations;
        }
        $key = self::RELATIONS_TRANSIENT . self::relationsKey();
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['items'], $cached['containers'])) {
            $this->relations = $cached;
            return $this->relations;
        }
        $info = [];
        foreach (array_keys($this->registered()) as $name) {
            if (!ModuleNames::isModule((string) $name) || ModuleRelations::isStructure((string) $name)) {
                continue;
            }
            $facts = ModuleMeta::relationInfo((string) $name);
            if ($facts !== null) {
                $info[(string) $name] = $facts;
            }
        }
        $this->relations = ModuleRelations::compute($info);
        set_transient($key, $this->relations, self::RELATIONS_TTL);
        return $this->relations;
    }

    private static function relationsKey(): string
    {
        // Modules of other plugins come and go with their plugin: they are part of the key.
        $extra = ThirdPartyModules::fingerprint();
        return md5((defined('ET_BUILDER_VERSION') ? (string) ET_BUILDER_VERSION : 'none') . ($extra === '' ? '' : '|' . $extra));
    }

    /** @return array<int, \stdClass> at most three example attribute sets seen on this site (objects, so empty maps stay {}) */
    public function examples(string $module): array
    {
        $out = [];
        $stored = isset($this->observed()['examples'][$module]) ? $this->observed()['examples'][$module] : [];
        foreach (array_keys($stored) as $json) {
            $decoded = json_decode((string) $json);
            if ($decoded instanceof \stdClass) {
                $out[] = $decoded;
            }
        }
        return $out;
    }

    /** @return array<string,int> module name => times used in the sampled posts, most used first */
    public function usage(): array
    {
        $usage = $this->observed()['usage'];
        arsort($usage);
        return $usage;
    }

    /** @return array<string, string[]> */
    private function registered(): array
    {
        if ($this->registered !== null) {
            return $this->registered;
        }
        $this->registered = [];
        try {
            foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
                $attributes = isset($type->attributes) && is_array($type->attributes) ? array_map('strval', array_keys($type->attributes)) : [];
                $this->registered[(string) $name] = $attributes;
            }
        } catch (\Throwable $e) {
            // an empty registered set is reported through isEmpty()
        }
        return $this->registered;
    }

    /** @return array{usage: array<string,int>, keys: array<string,string[]>, pairs: array<string,bool>, examples: array<string,array<string,int>>} */
    private function observed(): array
    {
        if ($this->observed !== null) {
            return $this->observed;
        }
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached) && isset($cached['usage'], $cached['keys'], $cached['pairs'], $cached['examples'])) {
            $this->observed = $cached;
            return $this->observed;
        }

        $this->observed = self::scan();
        set_transient(self::TRANSIENT, $this->observed, self::TTL);
        return $this->observed;
    }

    /** @return array{usage: array<string,int>, keys: array<string,string[]>, pairs: array<string,bool>, examples: array<string,array<string,int>>} */
    private static function scan(): array
    {
        global $wpdb;
        $acc = ['usage' => [], 'keys' => [], 'pairs' => [], 'examples' => []];

        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status IN ('publish','draft','private') AND post_type <> 'revision' ORDER BY post_modified DESC, ID DESC LIMIT %d",
                '%' . $wpdb->esc_like(self::DIVI_LIKE) . '%',
                self::SAMPLE_POSTS
            ), ARRAY_A);
            $bytes = 0;
            foreach ((array) $rows as $row) {
                $id = isset($row['ID']) ? (int) $row['ID'] : 0;
                // Module usage and attribute keys come from every sampled post; examples only from published ones.
                $published = isset($row['post_status']) && (string) $row['post_status'] === 'publish';
                $content = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id));
                $content = (string) $content;
                $bytes += strlen($content);
                try {
                    self::walk(BlockParser::parse($content), null, $acc, $published);
                } catch (\Throwable $e) {
                    // skip a post that cannot be parsed
                }
                unset($content);
                if ($bytes >= self::MAX_SCAN_BYTES) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // fall through with whatever was collected
        }

        foreach ($acc['keys'] as $module => $set) {
            $keys = array_map('strval', array_keys($set));
            sort($keys);
            $acc['keys'][$module] = $keys;
        }
        foreach ($acc['examples'] as $module => $sets) {
            $acc['examples'][$module] = self::richest($sets, self::MAX_EXAMPLES);
        }
        return $acc;
    }

    /**
     * @param Node[] $nodes
     * @param array{usage: array, keys: array, pairs: array, examples: array} $acc
     */
    private static function walk(array $nodes, ?string $parent, array &$acc, bool $collectExamples): void
    {
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $name = (string) $node->name;
            $isWrapper = $name === self::WRAPPER && $parent === null;

            $acc['usage'][$name] = (isset($acc['usage'][$name]) ? $acc['usage'][$name] : 0) + 1;
            if (!$isWrapper) {
                $acc['pairs'][self::pairKey($parent, $name)] = true;
            }

            if ($node->attrs !== null) {
                $vars = get_object_vars($node->attrs);
                foreach (array_keys($vars) as $key) {
                    $acc['keys'][$name][(string) $key] = true;
                }
                if ($collectExamples && count($vars) > 0) {
                    self::addExample($acc, $name, $node->attrs);
                }
            }

            self::walk($node->children, $isWrapper ? null : $name, $acc, $collectExamples);
        }
    }

    /**
     * Remembers the attribute set as an example of the module when it is small enough
     * to show; of those the richest (largest JSON) are kept.
     *
     * @param array{examples: array<string, array<string,int>>} $acc
     */
    public static function addExample(array &$acc, string $module, \stdClass $attrs): void
    {
        $json = json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || strlen($json) > self::EXAMPLE_MAX_JSON) {
            return;
        }
        $acc['examples'][$module][$json] = strlen($json);
        if (count($acc['examples'][$module]) > self::MAX_EXAMPLES * 2) {
            $acc['examples'][$module] = self::richest($acc['examples'][$module], self::MAX_EXAMPLES);
        }
    }

    /**
     * @param array<string,int> $sets json => length
     * @return array<string,int> the $count largest, largest first
     */
    public static function richest(array $sets, int $count): array
    {
        arsort($sets);
        return array_slice($sets, 0, $count, true);
    }

    private static function pairKey(?string $parent, string $child): string
    {
        return ($parent === null ? '' : $parent) . '>' . $child;
    }
}
