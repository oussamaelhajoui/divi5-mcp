<?php
namespace Divi5Mcp\Layout;

/**
 * Helpers for JSON-like values. Objects are \stdClass so that an empty object
 * survives json_encode as {} instead of turning into [].
 */
final class Values
{
    /**
     * Associative arrays become \stdClass (recursively), lists stay lists and
     * an empty array becomes an empty \stdClass.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function toObject($value)
    {
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $out->{(string) $key} = self::toObject($item);
            }
            return $out;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (count($value) === 0) {
            return new \stdClass();
        }
        if (array_keys($value) === range(0, count($value) - 1)) {
            return array_map([self::class, 'toObject'], $value);
        }
        $out = new \stdClass();
        foreach ($value as $key => $item) {
            $out->{(string) $key} = self::toObject($item);
        }
        return $out;
    }

    /**
     * Deep clone of a json_decode() (non-assoc) tree: objects stay objects,
     * lists stay lists, an empty list stays [] and an empty object stays {}.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function fromJson($value)
    {
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $out->{(string) $key} = self::fromJson($item);
            }
            return $out;
        }
        if (is_array($value)) {
            return array_map([self::class, 'fromJson'], $value);
        }
        return $value;
    }

    /**
     * Client input to the stored form: an object-decoded tree is cloned as it
     * is, an array (assoc-decoded input, where [] and {} cannot be told apart)
     * goes through toObject().
     *
     * @param mixed $value
     * @return mixed
     */
    public static function normalize($value)
    {
        return $value instanceof \stdClass ? self::fromJson($value) : self::toObject($value);
    }

    /**
     * RFC 7396 JSON merge patch. $base is not modified.
     *
     * @param mixed $patch object (json_decode without assoc) or associative array
     */
    public static function mergePatch(?\stdClass $base, $patch): \stdClass
    {
        $patch = self::normalize($patch);
        if (!($patch instanceof \stdClass)) {
            throw new LayoutException('A patch must be a JSON object (key/value pairs), not a list or a single value.');
        }
        return self::merge($base, $patch);
    }

    private static function merge(?\stdClass $base, \stdClass $patch): \stdClass
    {
        $result = new \stdClass();
        if ($base !== null) {
            foreach (get_object_vars($base) as $key => $value) {
                $result->{(string) $key} = $value;
            }
        }
        foreach (get_object_vars($patch) as $key => $value) {
            $key = (string) $key;
            if ($value === null) {
                unset($result->{$key});
            } elseif ($value instanceof \stdClass) {
                $existing = isset($result->{$key}) && $result->{$key} instanceof \stdClass ? $result->{$key} : null;
                $result->{$key} = self::merge($existing, $value);
            } else {
                $result->{$key} = $value;
            }
        }
        return $result;
    }
}
