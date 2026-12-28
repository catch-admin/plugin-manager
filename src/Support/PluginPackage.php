<?php

namespace Catch\Plugin\Support;

use Catch\Plugin\Enums\PluginType;

final class PluginPackage
{
    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}\z/', $id);
    }

    public static function validVersion(mixed $version): bool
    {
        return is_string($version) && strlen($version) <= 100
            && preg_match('/\Av?\d+(?:\.\d+){1,3}(?:-[a-zA-Z0-9]+(?:[.-][a-zA-Z0-9]+)*)?(?:\+[a-zA-Z0-9.-]+)?\z/', $version);
    }

    public static function validName(mixed $name, bool $composer = true): bool
    {
        if (!is_string($name) || strlen($name) > 200) {
            return false;
        }

        $part = '[a-z0-9]+(?:[._-]+[a-z0-9]+)*';

        return (bool) preg_match($composer ? "#\A$part/$part\z#" : "#\A(?:$part/)?$part\z#i", $name);
    }

    public static function validRelease(string $name, string $version, string $id, string $type): bool
    {
        $pluginType = PluginType::tryFrom($type);

        return $pluginType && self::validName($name, $pluginType->supportsComposer())
            && self::validId($id) && self::validVersion($version);
    }
}
