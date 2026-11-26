<?php
declare(strict_types=1);

namespace Mini;

/**
 * 备份根目录解析（单一真源）。
 *
 * 背景：CMS 在运行时会生成备份目录（内容导入前的 `storage/_bak_content_*`、
 * 部署脚本的 `_bak_<name>_<ts>/`）。若这些目录落在 web root 内，
 * 一旦 nginx 规则缺失或被改写，历史版本的入口文件与后台登录页就会
 * 直接暴露在公网 —— 属于「源码级泄露」，不是普通的静态文件暴露。
 *
 * 策略：
 *   1. 配置优先：site.json 的 `backup.root` 指向站点根之外的目录（如 /www/backup/mini.cms.wang）；
 *   2. 未配置时回退到 web root 内的 `storage/`（自托管用户开箱即用，不因路径不存在而报错）；
 *   3. 无论目录在哪，Guard 与 nginx 仍按 `_bak` 段拦截 —— 纵深防御不依赖单一层。
 *
 * 设计约束：所有新字段非必填，空值不破坏任何现有流程。
 */
final class Backup
{
    /** web root 内的默认备份根（相对 Loader::root()） */
    private const DEFAULT_SUBDIR = 'storage';

    /**
     * 解析备份根目录的绝对路径。
     *
     * @param array|null $site 站点配置（省略时自动读取 storage/config/site.json）
     * @return string 绝对路径；末尾不带斜杠
     */
    public static function root(?array $site = null): string
    {
        $site = self::resolveSite($site);
        $root = Loader::root();
        $cfg  = self::configuredRoot($site);

        if ($cfg === '') {
            return $root . '/' . self::DEFAULT_SUBDIR;
        }

        // 绝对路径：直接采用（需自行保证存在且可写，调用方负责 mkdir）
        if (self::isAbsolute($cfg)) {
            return rtrim(self::normalize($cfg), '/\\');
        }

        // 相对路径：相对 web root 解析，允许 `../` 形式指到站点根之外
        return rtrim(self::normalize($root . '/' . $cfg), '/\\');
    }

    /**
     * 备份根目录是否在 web root 之外（用于后台提示与自检）。
     */
    public static function isOutsideWebRoot(?array $site = null): bool
    {
        $root = self::root($site);
        $web  = rtrim(self::normalize(Loader::root()), '/\\');
        if ($root === '' || $web === '') {
            return false;
        }
        return str_starts_with($root . '/', $web . '/') === false;
    }

    /**
     * 生成一个备份目录的绝对路径（不创建目录）。
     *
     * @param string      $name  备份名（建议形如 `_bak_xxx_20260101_120000`）
     * @param array|null  $site  站点配置
     */
    public static function dir(string $name, ?array $site = null): string
    {
        return self::root($site) . '/' . self::sanitizeName($name);
    }

    /**
     * 备份名清洗：只保留字母数字与 `_-.`，杜绝路径穿越（`../`）。
     */
    public static function sanitizeName(string $name): string
    {
        $name = (string) $name;
        $name = str_replace(['..', '/', '\\', "\0"], '', $name);
        $name = preg_replace('/[^A-Za-z0-9_.\-]/', '_', $name) ?: 'backup';
        return trim($name, '.-') ?: 'backup';
    }

    /**
     * 备份根目录输入清洗（后台设置页用）。
     *
     * - 只接受绝对路径或相对 web root 的相对路径；
     * - 去掉控制字符与首尾空白；
     * - 末尾斜杠去掉（便于拼接目录名）。
     *
     * 注意：`..` 的判定在调用方（admin 保存逻辑）完成，此处只做字符级清洗。
     */
    public static function sanitizeRootInput(string $root): string
    {
        $root = (string) $root;
        // 去掉控制字符（换行/回车/制表等），防止日志注入与路径解析异常
        $root = preg_replace('/[\x00-\x1F\x7F]/u', '', $root) ?? '';
        $root = trim($root);
        $root = rtrim($root, "/\\");
        return $root;
    }

    /**
     * 从站点配置里取 backup.root（空串 = 未配置）。
     */
    public static function configuredRoot(?array $site = null): string
    {
        $site = self::resolveSite($site);
        $cfg  = $site['backup']['root'] ?? '';
        if (!is_scalar($cfg)) {
            return '';
        }
        return trim((string) $cfg);
    }

    /**
     * 读取站点配置；失败时返回空数组（不抛异常 —— 备份路径解析不应阻断任何流程）。
     */
    private static function resolveSite(?array $site): array
    {
        if (is_array($site)) {
            return $site;
        }
        try {
            $c = (new Config())->get('site');
            return is_array($c) ? $c : [];
        } catch (\Throwable $ex) {
            return [];
        }
    }

    /** 是否绝对路径（Windows 盘符 / UNC / POSIX 根） */
    private static function isAbsolute(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }
        // Windows: C:\ 或 C:/
        return (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }

    /**
     * 路径规范化：统一分隔符、解析 `.` 与 `..`（不要求路径存在）。
     */
    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', (string) $path);
        $isWin = (bool) preg_match('#^[A-Za-z]:/#', $path);
        $parts = [];

        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($parts && end($parts) !== '..') {
                    array_pop($parts);
                    continue;
                }
                if ($isWin) {
                    continue;
                }
                $parts[] = '..';
                continue;
            }
            $parts[] = $seg;
        }

        $joined = implode('/', $parts);
        if ($isWin && preg_match('#^[A-Za-z]:#', $path)) {
            $joined = substr($path, 0, 2) . '/' . $joined;
        } elseif (str_starts_with($path, '/')) {
            $joined = '/' . $joined;
        }
        return $joined;
    }
}
