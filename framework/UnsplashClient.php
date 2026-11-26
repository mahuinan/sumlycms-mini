<?php
declare(strict_types=1);

namespace Mini;

/**
 * Unsplash 官方 API 客户端（仅调用 api.unsplash.com，不做全站抓取）。
 *
 * 设计约束：
 * - 未配置 access_key 或 enabled=false 时 enabled()=false，后台搜索区隐藏，手动上传不受影响。
 * - 下载复用 MediaOptimizer::optimize()，自动重命名 + WebP 副本 + 本地存储。
 * - 任何 API / 下载失败都返回结构化错误，不抛给文章编辑器。
 */
final class UnsplashClient
{
    private const API_BASE = 'https://api.unsplash.com';

    private array $cfg;

    public function __construct(array $config)
    {
        $this->cfg = $config;
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->get('unsplash'));
    }

    public function enabled(): bool
    {
        return !empty($this->cfg['enabled'])
            && trim((string) ($this->cfg['access_key'] ?? '')) !== '';
    }

    public function configuredKey(): string
    {
        return trim((string) ($this->cfg['access_key'] ?? ''));
    }

    private function perPage(): int
    {
        $n = (int) ($this->cfg['per_page'] ?? 6);
        return max(1, min(30, $n));
    }

    private function maxWidth(): int
    {
        $n = (int) ($this->cfg['max_width'] ?? 1200);
        return max(320, min(2400, $n));
    }

    /**
     * 搜索照片，返回 ['ok'=>bool,'items'=>array,'error'=>string]
     * 只请求官方 /search/photos 端点，带 Client-ID 认证头。
     */
    public function search(string $keyword, int $page = 1, int $perPage = 0): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return ['ok' => false, 'items' => [], 'error' => '请输入搜索关键词'];
        }
        if (!$this->enabled()) {
            return ['ok' => false, 'items' => [], 'error' => 'Unsplash API Key 未配置或未启用'];
        }
        if ($perPage <= 0) {
            $perPage = $this->perPage();
        }

        $url = self::API_BASE . '/search/photos?' . http_build_query([
            'query'       => $keyword,
            'page'        => max(1, min(10, $page)),
            'per_page'    => $perPage,
            'orientation' => 'landscape',
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Client-ID ' . $this->configuredKey(),
                'Accept-Version: v1',
                'User-Agent: SumlyCMS-Mini/1.0',
            ],
        ]);
        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch); // PHP 8.5 起 curl_close() 已废弃

        if ($body === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'items' => [], 'error' => $err !== '' ? $err : ('HTTP ' . $code)];
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json) || !isset($json['results']) || !is_array($json['results'])) {
            $msg = is_array($json) && isset($json['errors']) ? implode('; ', (array) $json['errors']) : '响应格式异常';
            return ['ok' => false, 'items' => [], 'error' => $msg];
        }

        $items = [];
        foreach ($json['results'] as $p) {
            if (!is_array($p)) { continue; }
            $id = (string) ($p['id'] ?? '');
            $thumb = (string) ($p['urls']['small'] ?? $p['urls']['regular'] ?? '');
            $raw   = (string) ($p['urls']['raw'] ?? '');
            if ($id === '' || $thumb === '' || $raw === '') { continue; }
            $items[] = [
                'id'          => $id,
                'thumb'       => $thumb,
                'raw'         => $raw,
                'alt'         => trim((string) ($p['alt_description'] ?? $p['description'] ?? '')) ?: 'Unsplash ' . $id,
                'author'      => trim((string) ($p['user']['name'] ?? '')),
                'author_url'  => trim((string) ($p['user']['links']['html'] ?? '')),
                'description' => trim((string) ($p['description'] ?? '')),
            ];
        }
        return ['ok' => true, 'items' => $items, 'error' => '', 'total' => (int) ($json['total'] ?? count($items))];
    }

    /**
     * 下载并本地化一张 Unsplash 图片。
     *
     * @param array  $photo   search() 返回的条目
     * @param string $keyword 当前搜索词（用于生成语义化文件名）
     * @param array  $site    站点配置（传给 MediaOptimizer 读取图片开关）
     * @return array|null gallery 条目，失败返回 null
     */
    public function downloadAndSave(array $photo, string $keyword, array $site): ?array
    {
        $raw = trim((string) ($photo['raw'] ?? ''));
        $id  = trim((string) ($photo['id'] ?? ''));
        if ($raw === '' || $id === '') { return null; }

        // 官方图片 CDN 参数：限制宽度与质量，避免下载原尺寸巨图
        $sep = str_contains($raw, '?') ? '&' : '?';
        $url = $raw . $sep . http_build_query([
            'w'    => $this->maxWidth(),
            'fit'  => 'max',
            'q'    => 82,
            'auto' => 'format',
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_HTTPHEADER     => ['User-Agent: SumlyCMS-Mini/1.0'],
        ]);
        $binary = curl_exec($ch);
        $err    = curl_error($ch);
        $code   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if ($binary === false || $code < 200 || $code >= 300 || strlen((string) $binary) < 1024) {
            return null;
        }

        // 安全文件名：关键词（中英数字）+ id 短哈希，杜绝路径穿越
        $safe = preg_replace('/[^a-zA-Z0-9\x{4e00}-\x{9fa5}]+/u', '-', $keyword) ?: '';
        $safe = strtolower(trim($safe, '-'));
        if ($safe === '') { $safe = 'unsplash'; }
        $name = mb_substr($safe, 0, 24) . '-' . substr(md5($id), 0, 8) . '.jpg';

        try {
            $opt = MediaOptimizer::optimize($name, (string) $binary, $site, (string) ($photo['alt'] ?? ''));
        } catch (\Throwable $ex) {
            return null;
        }

        $alt = trim((string) ($photo['alt'] ?? ''));
        if ($alt === '') { $alt = (string) ($opt['alt'] ?? 'Unsplash ' . $id); }

        return [
            'url'        => '/storage/media/' . $opt['rel'],
            'alt'        => $alt,
            'source'     => 'unsplash',
            'source_id'  => $id,
            'author'     => (string) ($photo['author'] ?? ''),
            'author_url' => (string) ($photo['author_url'] ?? ''),
        ];
    }
}
