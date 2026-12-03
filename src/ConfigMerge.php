<?php

namespace PaulBonnette\ServerKit;

use Illuminate\Support\Arr;

/**
 * A project's config/server-kit.php holds only what it changes. It is laid
 * over the package defaults: keyed arrays merge key by key, while lists
 * (rules, extensions, services, check lists) are replaced as a whole.
 */
final class ConfigMerge
{
    public static function merge(array $defaults, array $project): array
    {
        foreach ($project as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key])
                && ! array_is_list($value) && ! array_is_list($defaults[$key])) {
                $defaults[$key] = self::merge($defaults[$key], $value);
            } else {
                $defaults[$key] = $value;
            }
        }

        return $defaults;
    }
}
