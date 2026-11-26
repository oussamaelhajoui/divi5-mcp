<?php
/**
 * Test-only PERSISTENT object cache drop-in (what Redis or Memcached do on a real site): every entry is written
 * through to a file under wp-content/it-object-cache/ immediately, and read from there on every get, so all PHP
 * processes (web requests, wp-cli, the runner) share one cache. Installed and removed by the preview scenarios.
 * Transients live in this cache too while it is active, as they do with a real persistent cache.
 */
if (!defined('ABSPATH')) {
    exit;
}

function wp_cache_init()
{
    $GLOBALS['wp_object_cache'] = new IT_Persistent_Object_Cache();
}

function wp_cache_add($key, $data, $group = '', $expire = 0)
{
    return $GLOBALS['wp_object_cache']->add($key, $data, $group, (int) $expire);
}

function wp_cache_replace($key, $data, $group = '', $expire = 0)
{
    return $GLOBALS['wp_object_cache']->replace($key, $data, $group, (int) $expire);
}

function wp_cache_set($key, $data, $group = '', $expire = 0)
{
    return $GLOBALS['wp_object_cache']->set($key, $data, $group, (int) $expire);
}

function wp_cache_get($key, $group = '', $force = false, &$found = null)
{
    return $GLOBALS['wp_object_cache']->get($key, $group, $force, $found);
}

function wp_cache_delete($key, $group = '')
{
    return $GLOBALS['wp_object_cache']->delete($key, $group);
}

function wp_cache_incr($key, $offset = 1, $group = '')
{
    return $GLOBALS['wp_object_cache']->incr($key, $offset, $group);
}

function wp_cache_decr($key, $offset = 1, $group = '')
{
    return $GLOBALS['wp_object_cache']->incr($key, -(int) $offset, $group);
}

function wp_cache_flush()
{
    return $GLOBALS['wp_object_cache']->flush();
}

function wp_cache_flush_runtime()
{
    return true;
}

function wp_cache_flush_group($group)
{
    return $GLOBALS['wp_object_cache']->flush_group($group);
}

function wp_cache_supports($feature)
{
    return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group'], true);
}

function wp_cache_close()
{
    return true;
}

function wp_cache_add_global_groups($groups)
{
    $GLOBALS['wp_object_cache']->global_groups = array_merge($GLOBALS['wp_object_cache']->global_groups, (array) $groups);
}

function wp_cache_add_non_persistent_groups($groups)
{
    $GLOBALS['wp_object_cache']->non_persistent = array_merge($GLOBALS['wp_object_cache']->non_persistent, (array) $groups);
}

function wp_cache_switch_to_blog($blog_id)
{
    return true;
}

function wp_cache_reset()
{
    return true;
}

class IT_Persistent_Object_Cache
{
    public $global_groups = [];
    public $non_persistent = [];
    private $dir;
    private $memory = [];

    public function __construct()
    {
        $this->dir = WP_CONTENT_DIR . '/it-object-cache';
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0777, true);
        }
    }

    private function group($group)
    {
        return $group === '' || $group === null ? 'default' : (string) $group;
    }

    private function path($key, $group)
    {
        return $this->dir . '/' . md5($group) . '-' . md5((string) $key) . '.c';
    }

    private function read($key, $group, &$found)
    {
        $found = false;
        if (in_array($group, $this->non_persistent, true)) {
            if (array_key_exists($group . '|' . $key, $this->memory)) {
                $found = true;
                return $this->memory[$group . '|' . $key];
            }
            return false;
        }
        $raw = @file_get_contents($this->path($key, $group));
        if ($raw === false) {
            return false;
        }
        $entry = @unserialize($raw);
        if (!is_array($entry) || ($entry['e'] > 0 && $entry['e'] < time())) {
            return false;
        }
        $found = true;
        return $entry['d'];
    }

    private function write($key, $data, $group, $expire)
    {
        if (in_array($group, $this->non_persistent, true)) {
            $this->memory[$group . '|' . $key] = $data;
            return true;
        }
        $file = $this->path($key, $group);
        $tmp = $file . '.' . getmypid() . '.tmp';
        $payload = serialize(['e' => $expire > 0 ? time() + $expire : 0, 'd' => $data]);
        if (@file_put_contents($tmp, $payload) === false) {
            return false;
        }
        return @rename($tmp, $file);
    }

    public function add($key, $data, $group, $expire)
    {
        $group = $this->group($group);
        $this->read($key, $group, $found);
        if ($found) {
            return false;
        }
        return $this->write($key, $data, $group, $expire);
    }

    public function replace($key, $data, $group, $expire)
    {
        $group = $this->group($group);
        $this->read($key, $group, $found);
        return $found ? $this->write($key, $data, $group, $expire) : false;
    }

    public function set($key, $data, $group, $expire)
    {
        return $this->write($key, $data, $this->group($group), $expire);
    }

    public function get($key, $group, $force, &$found)
    {
        return $this->read($key, $this->group($group), $found);
    }

    public function delete($key, $group)
    {
        $group = $this->group($group);
        $this->read($key, $group, $found);
        if (!$found) {
            return false;
        }
        if (in_array($group, $this->non_persistent, true)) {
            unset($this->memory[$group . '|' . $key]);
            return true;
        }
        return @unlink($this->path($key, $group));
    }

    public function incr($key, $offset, $group)
    {
        $group = $this->group($group);
        $value = $this->read($key, $group, $found);
        if (!$found) {
            return false;
        }
        $value = max(0, (int) $value + (int) $offset);
        $this->write($key, $value, $group, 0);
        return $value;
    }

    public function flush()
    {
        $this->memory = [];
        foreach ((array) glob($this->dir . '/*.c') as $file) {
            @unlink($file);
        }
        return true;
    }

    public function flush_group($group)
    {
        foreach ((array) glob($this->dir . '/' . md5($this->group($group)) . '-*.c') as $file) {
            @unlink($file);
        }
        return true;
    }
}
