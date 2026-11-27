<?php
declare(strict_types=1);

namespace Mini;

/**
 * 兼容层必须在任何业务代码之前加载：新版本上直接跳过，旧版本上补齐缺失函数。
 */
require_once __DIR__ . '/Compat.php';

/**
 * 极简自动加载器：只加载 Mini\ 命名空间下、framework/ 目录内的类。
 * 系统不引入 Composer，所有依赖皆内置。
 */
final class Loader
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        spl_autoload_register(static function (string $class): void {
            $prefix = 'Mini\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = self::root() . '/framework/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });

        // 全局辅助函数（非 Mini\ 命名空间，自动加载不覆盖，需显式加载）
        require_once __DIR__ . '/helpers.php';
    }

    /** 项目根目录（本文件位于 framework/ 下） */
    public static function root(): string
    {
        return dirname(__DIR__);
    }
}
