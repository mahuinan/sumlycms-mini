<?php
declare(strict_types=1);

namespace Mini;

/**
 * PHP 层安全守卫 + 301 重定向表。
 *
 * 目的：把原先**完全依赖 nginx 规则**的职责下沉到 PHP，
 * 使系统在 Apache / IIS / PHP 内置服务器等任意环境下都具备同等安全性与 SEO 行为。
 *
 * 覆盖 nginx 原有的两类规则：
 *   1) 敏感目录与敏感文件 → 404
 *      （framework / templates / storage（media、output 除外） / .git
 *        + .user.ini / .htaccess / .env* / composer.json / *.sql / *.bak / *.log …）
 *   2) 旧站 URL → 新站 URL 的 301 重定向（读 storage/config/redirects.json）
 *
 * 注意：nginx 仍是首选部署方式（静态资源直出更快），
 * 但本类保证「没有 nginx 也能安全跑」，两套规则互不冲突。
 */
final class Guard
{
    /**
     * 整目录禁止访问
     *
     * /cli/ —— 命令行工具目录，只能通过 `php cli/mini.php` 执行，
     *          任何 web 访问都必须 404。
     */
    private const BLOCKED_DIRS = [
        '/framework/', '/templates/', '/storage/', '/cli/', '/.git/', '/.svn/', '/.hg/',
    ];

    /** storage 下允许公开的子目录（与 nginx 的 ^~ 放行规则保持一致） */
    private const ALLOWED_PREFIXES = [
        '/storage/media/', '/storage/output/',
    ];

    /**
     * 敏感文件（扩展名 / 文件名）
     *
     * router\.php —— 通用前端控制器，只能被 web server 作为路由脚本加载；
     *                直接访问会导致自 require 递归，必须 404。
     */
    private const BLOCKED_FILE_RE = '#(\.user\.ini|\.htaccess|\.htpasswd|\.env.*|composer\.(json|lock)|\.sql(\.gz)?|README\.md|LICENSE\.txt|router\.php|\.bak|\.old|\.log|\.tmp|\.swp)$#i';

    /**
     * 备份 / 临时目录段（路径中任意一段以 _bak 开头即拦截）
     *
     * 备份目录里包含旧版 index.php、admin/、framework/ 等完整源码 ——
     * 一旦暴露，等同于把历史版本的入口与后台登录页公开。必须 404。
     *
     * 当前部署已把备份根目录移到 web root 之外（site.json 的 backup.root），
     * 本规则作为**纵深防御**保留：防止有人手工在站点内新建 `_bak_*` 目录，
     * 或在备份根目录回退到站点内 storage/ 的场景下漏网。
     *
     * 匹配示例：/_bak_portable_20261118-151426/index.php → 拦截
     *          /foo/_bak_x/                  → 拦截
     */
    private const BLOCKED_SEGMENT_RE = '#(^|/)(_bak[^/]*)(/|$)#i';

    /**
     * 站点根目录下的 Markdown 文档（README.md / DELIVERY.md / CHANGELOG.md …）
     *
     * 这些是内部文档，含架构细节与部署信息，不应被公网直接读取。
     * 仅拦截「根目录一层」的 .md；storage/ 等目录另有规则覆盖。
     */
    private const BLOCKED_ROOT_MD_RE = '#^/[^/]+\.md$#i';

    /** @var array<string,string>|null 301 规则缓存 */
    private static ?array $redirects = null;

    /**
     * 判断某个 URL 路径是否应被拒绝（404）。
     * @param string $path 已解码的 URL 路径（不含 query）
     */
    public static function isBlocked(string $path): bool
    {
        $p = '/' . ltrim($path, '/');
        if ($p === '/') {
            return false;
        }

        // 放行白名单优先（与 nginx ^~ 优先级一致）
        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (stripos($p, $prefix) === 0) {
                return false;
            }
        }

        foreach (self::BLOCKED_DIRS as $dir) {
            if (stripos($p, $dir) === 0) {
                return true;
            }
        }

        // 备份 / 临时目录段（_bak*）—— 任意层级命中即拦截
        if (preg_match(self::BLOCKED_SEGMENT_RE, $p)) {
            return true;
        }

        // 根目录一层的 Markdown 内部文档
        if (preg_match(self::BLOCKED_ROOT_MD_RE, $p)) {
            return true;
        }

        return (bool) preg_match(self::BLOCKED_FILE_RE, $p);
    }

    /**
     * 查询 301 重定向目标。
     * 规则来源优先级：storage/config/redirects.json → storage/scan/redirects.json
     * @return string|null 目标路径（站内绝对路径）；无匹配返回 null
     */
    public static function redirectFor(string $path): ?string
    {
        $map = self::redirectMap();
        if ($map === []) {
            return null;
        }
        $p = '/' . ltrim($path, '/');
        return $map[$p] ?? null;
    }

    /** 301 规则表（带进程内缓存） */
    public static function redirectMap(): array
    {
        if (self::$redirects !== null) {
            return self::$redirects;
        }
        $map = [];
        // 优先读 config/redirects.json（正式规则），回退 scan/redirects.json（导入产物）
        foreach ([['config', 'redirects.json'], ['scan', 'redirects.json']] as [$scope, $file]) {
            $raw = FileWriter::read($scope, $file);
            if ($raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $src => $dst) {
                if (is_string($src) && is_string($dst) && $src !== '') {
                    $map[$src] = $dst;
                }
            }
            if ($map !== []) {
                break;
            }
        }
        return self::$redirects = $map;
    }

    /** 清空缓存（后台修改重定向后调用） */
    public static function flush(): void
    {
        self::$redirects = null;
    }
}
