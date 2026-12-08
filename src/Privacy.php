<?php
namespace Tribe;

class Privacy
{
    public const LEVELS           = ['none', 'read', 'full'];
    public const RESTRICTED_TYPES = ['apikey_record', 'blueprint_record', 'deleted_record'];
    public const SECRET_FIELDS    = ['password_md5', 'mysql_access_log', 'mysql_activity_log'];

    private static string $level              = 'none';
    private static ?array $secretFieldsByType = null;

    public static function setAccessLevel(string $level): void
    {
        self::$level = in_array($level, self::LEVELS, true) ? $level : 'none';
    }

    public static function accessLevel(): string
    {
        return self::$level;
    }

    public static function canReadType(?string $type, ?string $level = null): bool
    {
        $level = $level ?? self::$level;

        if ($type === null || $type === '') {
            return false;
        }

        return $level === 'full' || ! in_array($type, self::RESTRICTED_TYPES, true);
    }

    public static function canRead($object, ?string $level = null): bool
    {
        $level = $level ?? self::$level;

        if (! is_array($object) || empty($object['id'])) {
            return false;
        }

        if (! self::canReadType(isset($object['type']) ? (string) $object['type'] : null, $level)) {
            return false;
        }

        return $level !== 'none' || ($object['content_privacy'] ?? null) === 'public';
    }

    public static function redact(array $object, ?string $level = null): array
    {
        $level = $level ?? self::$level;

        if ($level === 'full') {
            return $object;
        }

        $type = isset($object['type']) ? (string) $object['type'] : null;

        foreach (array_merge(self::SECRET_FIELDS, self::secretFieldsOf($type)) as $field) {
            unset($object[$field]);
        }

        return $object;
    }

    public static function isSecretField(string $field, ?string $type = null): bool
    {
        $root = explode('.', trim($field))[0];
        return in_array($root, self::SECRET_FIELDS, true) || in_array($root, self::secretFieldsOf($type), true);
    }

    public static function secretFieldsOf(?string $type = null): array
    {
        if (self::$secretFieldsByType === null) {
            self::$secretFieldsByType = [];

            try {
                foreach ((new Config)->getTypes() as $slug => $definition) {
                    foreach ((is_array($definition) ? ($definition['modules'] ?? []) : []) as $module) {
                        if (is_array($module) && ($module['input_type'] ?? '') === 'password' && ! empty($module['input_slug'])) {
                            self::$secretFieldsByType[$slug][] = (string) $module['input_slug'];
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log('[Privacy] secret field lookup failed: ' . $e->getMessage());
            }
        }

        if ($type === null || $type === '') {
            return array_values(array_unique(array_merge([], ...array_values(self::$secretFieldsByType))));
        }

        return self::$secretFieldsByType[$type] ?? [];
    }
}
