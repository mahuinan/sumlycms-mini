<?php
declare(strict_types=1);

namespace Mini;

/**
 * 图片 SEO 全自动增强（上传即处理，零用户操作）。
 *
 * 三件事，全部在上传瞬间完成，前台无需任何额外配置：
 *   1. 文件名清理：中文→拼音（ICU 中文分词 + Han-Latin 转换）、空格/特殊字符→连字符，
 *      末尾追加 6 位短随机后缀防重名。
 *        设备照片 (3).jpg  →  shebei-zhaopian-3-a7x2q9.jpg
 *   2. WebP 副本：GD 生成 quality=85 的 .webp 同目录副本，**原图完整保留**。
 *   3. Alt 自动填充：正文 <img> 缺 alt 时按「页面标题 + 图片序号」补齐；
 *      封面图走 image_alt 字段（留空则回退页面标题），两者均可手动覆盖。
 *
 * 两个开关（后台「设置 → 站点信息」）：
 *   flags.optimize_images —— 文件名清理 + Alt 自动填充；关闭 = 完全退回旧版随机文件名行为
 *   flags.generate_webp   —— 生成 WebP 副本；关闭 = 只保留原图，前台输出单 <img>
 *
 * 设计约束（向后兼容）：
 *   - 只增不改：原始 Markdown 与原始图片文件都不会被修改或删除；
 *   - 静默降级：intl / GD 缺失、内存不足、图片无法解码时一律跳过增强，不抛异常、不阻断上传；
 *   - 纯文件存储：所有产物仍在 storage/media/YYYYMM/ 下，无数据库。
 */
final class MediaOptimizer
{
    /** 允许处理的图片扩展名 */
    public const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /** media 目录在站点路径中的固定前缀（用于识别站内图片并定位 WebP 副本） */
    private const MEDIA_PREFIX = '/storage/media/';

    /** slug 主干最大长度（不含随机后缀） */
    private const SLUG_MAX = 60;

    /** 随机后缀长度 */
    private const SUFFIX_LEN = 6;

    /** WebP 质量 */
    private const WEBP_QUALITY = 85;

    /** 进程内 WebP 存在性缓存，避免同一请求重复 stat */
    private static array $webpCache = [];

    /** 进程内站点配置缓存（供 picture() 独立使用） */
    private static ?array $siteCache = null;

    // ---------- 开关 ----------

    /** 文件名清理 + Alt 自动填充 */
    public static function optimizeEnabled(array $site): bool
    {
        return (bool) ($site['flags']['optimize_images'] ?? true);
    }

    /** 生成 WebP 副本 */
    public static function webpEnabled(array $site): bool
    {
        return (bool) ($site['flags']['generate_webp'] ?? true);
    }

    // ---------- 文件名清理 ----------

    /**
     * 文件名清理：设备照片 (3).jpg → shebei-zhaopian-3-a7x2q9
     *
     * 规则：
     *   1. 中文按 ICU 词库分词后逐词转拼音（词内音节不加分隔，词间用连字符）
     *      "设备照片" → 设备|照片 → shebei-zhaopian
     *   2. 其余字符统一小写，非字母数字的连续串折叠为一个连字符
     *   3. 末尾追加 6 位短随机后缀，避免同名覆盖
     */
    public static function slugify(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', $originalName));
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $stem = self::toPinyin($stem);
        $stem = mb_strtolower($stem, 'UTF-8');
        $stem = (string) (preg_replace('/[^a-z0-9]+/', '-', $stem) ?? '');
        $stem = trim($stem, '-');
        if ($stem === '') {
            $stem = 'image';
        }
        if (strlen($stem) > self::SLUG_MAX) {
            $stem = rtrim(substr($stem, 0, self::SLUG_MAX), '-');
        }
        return $stem . '-' . self::shortSuffix();
    }

    /**
     * 汉字 → 拼音：ICU 中文分词 + Han-Latin 转换。
     * intl 不可用时原样返回（后续清洗会把汉字整体降级为连字符，仍可正常出 URL）。
     */
    private static function toPinyin(string $s): string
    {
        if ($s === '' || !preg_match('/\p{Han}/u', $s)) {
            return $s;
        }
        $out = [];
        foreach (self::segmentHan($s) as $word) {
            if (preg_match('/\p{Han}/u', $word)) {
                $out[] = self::stripTones(self::hanToLatin($word));
            } else {
                $out[] = $word;
            }
        }
        return implode('-', $out);
    }

    /**
     * ICU 中文分词：把字符串切成词。
     * ICU 不可用时退化为按单字切分 —— 结果不完美但绝不报错。
     */
    private static function segmentHan(string $s): array
    {
        if (!class_exists('IntlBreakIterator')) {
            return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [$s];
        }
        $it = \IntlBreakIterator::createWordInstance('zh_CN');
        if ($it === null) {
            return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [$s];
        }
        $it->setText($s);
        $parts = [];
        foreach ($it->getPartsIterator() as $part) {
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        return $parts ?: [$s];
    }

    /** 汉字串 → 拉丁转写（Han-Latin），去掉音节间空格 */
    private static function hanToLatin(string $han): string
    {
        if (!class_exists('Transliterator')) {
            return $han;
        }
        $t = \Transliterator::create('Han-Latin');
        if ($t === null) {
            return $han;
        }
        $out = $t->transliterate($han);
        if ($out === false || $out === '') {
            return $han;
        }
        return (string) (preg_replace('/\s+/u', '', $out) ?? $out);
    }

    /** 去掉声调符号：shè → she */
    private static function stripTones(string $s): string
    {
        if (!class_exists('Normalizer')) {
            return $s;
        }
        $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
        if ($d === false) {
            return $s;
        }
        $d = (string) (preg_replace('/\p{Mn}/u', '', $d) ?? $d);
        $c = \Normalizer::normalize($d, \Normalizer::FORM_C);
        return $c === false ? $d : $c;
    }

    /** 6 位短随机后缀（a-z0-9），用于同名防冲突 */
    private static function shortSuffix(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        try {
            $bytes = random_bytes(self::SUFFIX_LEN);
        } catch (\Throwable $e) {
            $bytes = (string) substr(md5((string) microtime(true)), 0, self::SUFFIX_LEN);
        }
        $out = '';
        for ($i = 0; $i < self::SUFFIX_LEN; $i++) {
            $out .= $alphabet[ord($bytes[$i]) % 36];
        }
        return $out;
    }

    // ---------- 上传即处理 ----------

    /**
     * 上传即处理：写原图 + 生成 WebP 副本，返回可直接使用的文件信息。
     *
     * @param string $originalName 浏览器传来的原始文件名（用于生成语义化文件名）
     * @param string $binary       原始二进制内容
     * @param array  $site         站点配置（读取两个开关）
     * @param string $altHint      Alt 建议值（通常是当前页面标题）
     *
     * @return array{rel:string,webpRel:?string,name:string,stem:string,alt:string}
     */
    public static function optimize(string $originalName, string $binary, array $site, string $altHint = ''): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if (!in_array($ext, self::IMAGE_EXTS, true)) {
            $ext = 'jpg';
        }
        $dir = date('Ym');

        // 开关关闭 → 完全退回旧版行为：随机文件名、不生成 WebP
        if (!self::optimizeEnabled($site)) {
            $stem = bin2hex(random_bytes(10));
            $rel = $dir . '/' . $stem . '.' . $ext;
            FileWriter::write('media', $rel, $binary);
            return [
                'rel' => $rel, 'webpRel' => null, 'name' => $stem . '.' . $ext,
                'stem' => $stem, 'alt' => trim($altHint),
            ];
        }

        $stem = self::slugify($originalName);
        $rel = $dir . '/' . $stem . '.' . $ext;
        FileWriter::write('media', $rel, $binary);

        $webpRel = null;
        if (self::webpEnabled($site) && $ext !== 'webp') {
            $webp = self::toWebp($binary);
            if ($webp !== null) {
                $webpRel = $dir . '/' . $stem . '.webp';
                FileWriter::write('media', $webpRel, $webp);
            }
        }

        return [
            'rel'     => $rel,
            'webpRel' => $webpRel,
            'name'    => $stem . '.' . $ext,
            'stem'    => $stem,
            'alt'     => trim($altHint) !== '' ? trim($altHint) : $stem,
        ];
    }

    /**
     * GD 生成 WebP（quality 85）。任何异常 → null（静默跳过，不影响原图上传）。
     */
    private static function toWebp(string $binary): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            return null;
        }
        // 内存余量不足时跳过：避免大图触发不可捕获的 OOM 致命错误
        if (!self::hasMemoryHeadroom(64 * 1024 * 1024)) {
            return null;
        }
        $im = @imagecreatefromstring($binary);
        if ($im === false) {
            return null;
        }
        ob_start();
        $ok = @imagewebp($im, null, self::WEBP_QUALITY);
        $out = (string) ob_get_clean();
        // PHP 8.0+ GdImage 由 GC 自动释放；imagedestroy() 自 8.5 起已废弃，
        // 调用它会向输出流写入 Deprecated 警告，污染上传接口的 JSON 响应，故不再调用。
        if (!$ok || $out === '') {
            return null;
        }
        return $out;
    }

    /** 内存余量判断（memory_limit=-1 时视为充足） */
    private static function hasMemoryHeadroom(int $need): bool
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '' || $limit === '-1') {
            return true;
        }
        $bytes = 0;
        if (preg_match('/^(\d+)([kmg])?$/i', trim($limit), $m)) {
            $unit = strtolower($m[2] ?? 'b');
            $factor = $unit === 'g' ? 1024 * 1024 * 1024
                : ($unit === 'm' ? 1024 * 1024
                : ($unit === 'k' ? 1024 : 1));
            $bytes = (int) $m[1] * $factor;
        }
        if ($bytes <= 0) {
            return true;
        }
        return memory_get_usage(true) + $need < $bytes;
    }

    // ---------- 前台输出增强 ----------

    /**
     * 正文 HTML 增强：Alt 自动填充 + <picture> 包裹（WebP 优先、原图兜底）。
     *
     * 只处理 <img> 标签，不改动其他标签与结构；原始 Markdown 文件完全不受影响。
     */
    public static function enhanceHtml(string $html, string $pageTitle, array $site): string
    {
        if ($html === '' || stripos($html, '<img') === false) {
            return $html;
        }
        $opt = self::optimizeEnabled($site);
        $webpOn = self::webpEnabled($site);
        $title = trim($pageTitle);
        $idx = 0;

        $out = preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use (&$idx, $opt, $webpOn, $title): string {
            $tag = $m[0];
            $idx++;
            if ($opt) {
                $alt = self::attr($tag, 'alt');
                if ($alt === null || trim($alt) === '') {
                    $tag = self::setAttr($tag, 'alt', $title !== '' ? $title . ' 图' . $idx : '图' . $idx);
                }
            }
            if ($webpOn) {
                $src = (string) self::attr($tag, 'src');
                $webp = $src !== '' ? self::webpUrlFor($src) : null;
                if ($webp !== null) {
                    $img = (string) (preg_replace('#\s*/>$#', '>', $tag) ?? $tag);
                    return '<picture><source type="image/webp" srcset="' . self::esc($webp) . '">' . $img . '</picture>';
                }
            }
            return $tag;
        }, $html);

        return $out === null ? $html : $out;
    }

    /**
     * 站内图片的 WebP 副本 URL；副本不存在 / 非站内图片 / 本身即 WebP → 返回 null（静默跳过）。
     */
    public static function webpUrlFor(string $src): ?string
    {
        $src = trim($src);
        if ($src === '') {
            return null;
        }
        $clean = (string) (preg_replace('/[?#].*$/', '', $src) ?? $src);
        $pos = strpos($clean, self::MEDIA_PREFIX);
        if ($pos === false) {
            return null;
        }
        $rel = substr($clean, $pos + strlen(self::MEDIA_PREFIX));
        if ($rel === '' || str_contains($rel, '..')) {
            return null;
        }
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) === 'webp') {
            return null; // 本身即 WebP，无需再包一层
        }
        $stem = pathinfo($rel, PATHINFO_FILENAME);
        if ($stem === '') {
            return null;
        }
        $dir = dirname($rel);
        $webpRel = ($dir === '.' ? '' : $dir . '/') . $stem . '.webp';

        if (!array_key_exists($webpRel, self::$webpCache)) {
            self::$webpCache[$webpRel] = is_file(Loader::root() . self::MEDIA_PREFIX . $webpRel);
        }
        if (!self::$webpCache[$webpRel]) {
            return null;
        }
        return substr($clean, 0, $pos) . self::MEDIA_PREFIX . $webpRel;
    }

    /**
     * 输出 <picture>（WebP 优先、原图兜底）；无 WebP 副本时输出单个 <img>。
     * 主题可直接使用，也可通过全局函数 media_picture() 调用。
     */
    public static function picture(string $src, string $alt = '', string $class = '', array $attrs = []): string
    {
        $src = trim($src);
        if ($src === '') {
            return '';
        }
        $img = '<img src="' . self::esc($src) . '" alt="' . self::esc(trim($alt)) . '"';
        if ($class !== '') {
            $img .= ' class="' . self::esc($class) . '"';
        }
        foreach ($attrs as $k => $v) {
            $img .= ' ' . self::esc((string) $k) . '="' . self::esc((string) $v) . '"';
        }
        $img .= '>';

        if (!self::webpEnabled(self::site())) {
            return $img;
        }
        $webp = self::webpUrlFor($src);
        if ($webp === null) {
            return $img;
        }
        return '<picture><source type="image/webp" srcset="' . self::esc($webp) . '">' . $img . '</picture>';
    }

    // ---------- 内部工具 ----------

    /** 站点配置（进程内缓存，供 picture() 独立使用） */
    private static function site(): array
    {
        if (self::$siteCache === null) {
            try {
                self::$siteCache = (new Config())->get('site');
            } catch (\Throwable $e) {
                self::$siteCache = [];
            }
        }
        return self::$siteCache;
    }

    /** 读取标签属性值；不存在返回 null */
    private static function attr(string $tag, string $name): ?string
    {
        $q = preg_quote($name, '#');
        if (preg_match('#\b' . $q . '\s*=\s*"([^"]*)"#i', $tag, $m)) {
            return $m[1];
        }
        if (preg_match("#\\b" . $q . "\\s*=\\s*'([^']*)'#i", $tag, $m)) {
            return $m[1];
        }
        if (preg_match('#\b' . $q . '\s*=\s*([^\s>]+)#i', $tag, $m)) {
            return $m[1];
        }
        return null;
    }

    /** 写入标签属性：存在则替换值，不存在则追加 */
    private static function setAttr(string $tag, string $name, string $value): string
    {
        $q = preg_quote($name, '#');
        $encoded = self::esc($value);
        if (preg_match('#\b' . $q . '\s*=#i', $tag)) {
            return (string) preg_replace_callback(
                '#(\b' . $q . '\s*=\s*)("|\')(.*?)\2#is',
                static fn(array $m): string => $m[1] . $m[2] . $encoded . $m[2],
                $tag,
                1
            );
        }
        $pos = strrpos($tag, '>');
        if ($pos === false) {
            return $tag;
        }
        return substr($tag, 0, $pos) . ' ' . $name . '="' . $encoded . '"' . substr($tag, $pos);
    }

    /** HTML 转义 */
    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
