<?php
declare(strict_types=1);

namespace Mini;

/**
 * 系统唯一写入口：原子 rename 防损坏 + 路径白名单 + 目录遍历防护。
 *
 * 写入范围（scope）为固定白名单，相对路径一律禁止 '../'、绝对路径与空字节。
 * 内容写入（content/media）严格限制；config/scan/output/temp/cache 属系统运行
 * 所必需的配置与产物目录，同样经本类校验后写入，不另开后门。
 */
final class FileWriter
{
    private const SCOPES = [
        'content' => '/storage/content',
        'media'   => '/storage/media',
        'config'  => '/storage/config',
        'scan'    => '/storage/scan',
        'output'  => '/storage/output',
        'temp'    => '/storage/temp',
        'cache'   => '/storage/cache',
    ];

    public static function write(string $scope, string $relative, string $content): string
    {
        $target = self::safePath($scope, $relative);
        self::atomicWrite($target, $content);
        return $target;
    }

    public static function writeJson(string $scope, string $relative, array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('JSON 编码失败');
        }
        return self::write($scope, $relative, $json . "\n");
    }

    public static function delete(string $scope, string $relative): bool
    {
        $target = self::safePath($scope, $relative);
        return is_file($target) ? @unlink($target) : true;
    }

    public static function exists(string $scope, string $relative): bool
    {
        return is_file(self::safePath($scope, $relative));
    }

    public static function read(string $scope, string $relative): string
    {
        $target = self::safePath($scope, $relative);
        return is_file($target) ? (string) file_get_contents($target) : '';
    }

    /** 校验 scope + 相对路径，返回最终绝对路径 */
    private static function safePath(string $scope, string $relative): string
    {
        if (!isset(self::SCOPES[$scope])) {
            throw new \InvalidArgumentException('不被允许的写入范围：' . $scope);
        }
        if ($relative === '' || str_contains($relative, "\0")) {
            throw new \InvalidArgumentException('非法路径');
        }
        // 禁止绝对路径（POSIX 与 Windows 盘符）
        if ($relative[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $relative)) {
            throw new \InvalidArgumentException('禁止绝对路径');
        }

        $segments = preg_split('#[\\\\/]+#', $relative) ?: [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new \InvalidArgumentException('禁止目录遍历');
            }
        }

        $base = Loader::root() . self::SCOPES[$scope];
        $target = $base . '/' . implode('/', $segments);

        // realpath 父目录必须仍在 base 内（防软链接逃逸）
        // 比较前需归一：统一分隔符 + Windows 盘符路径按大小写不敏感处理 + 消除 '..'
        $realBase = self::normalizeForCompare(realpath($base) ?: $base);
        $parent = dirname($target);
        $realParent = self::normalizeForCompare(realpath($parent) ?: $parent);
        if ($realParent !== $realBase && strpos($realParent, rtrim($realBase, '/') . '/') !== 0) {
            throw new \InvalidArgumentException('目标目录越界');
        }
        return $target;
    }

    /**
     * 路径比较归一化：
     *   1. 统一分隔符为正斜杠；
     *   2. 消除 '.' 与 '..' 片段（防止 ../ 逃逸绕过前缀比较）；
     *   3. Windows 盘符路径（形如 C:/）按大小写不敏感处理。
     *
     * 之所以按「路径是否含盘符」而非按运行平台判断大小写：
     * 站点可能在 Windows 上部署、也可能从 Linux 访问同一份代码，
     * 判定必须跟随路径本身而非当前 SAPI。
     */
    private static function normalizeForCompare(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = self::collapseSegments($path);
        if (preg_match('#^[A-Za-z]:#', $path)) {
            $path = strtolower($path);
        }
        return $path;
    }

    /** 消除路径中的 '.' 与 '..' 片段 */
    private static function collapseSegments(string $path): string
    {
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)?/#', $path, $m)) {
            $prefix = $m[0];
            $path = substr($path, strlen($prefix));
        }
        $out = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        return rtrim($prefix . implode('/', $out), '/') ?: $prefix;
    }

    private static function atomicWrite(string $target, string $content): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建目录：' . $dir);
        }
        $tmp = $target . '.tmp.' . bin2hex(random_bytes(6));
        $fh = fopen($tmp, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('无法创建临时文件');
        }
        try {
            fwrite($fh, $content);
            fflush($fh);
        } finally {
            fclose($fh);
        }
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('原子写入失败');
        }
        @chmod($target, 0664);
    }
}
