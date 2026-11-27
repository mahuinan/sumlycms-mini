<?php

namespace Mini;

/**
 * 内容索引缓存：扫描 storage/content/ 下全部 .md，生成 page_index.json。
 * 缓存可随时删除，下次访问自动重建；后台保存内容后调用 clear() 即刷新前台。
 *
 * 用 JSON 而非 .php(include)：生产环境 PHP-FPM 常开启 opcache，
 * include 缓存的 .php 会命中旧的已编译脚本，导致后台保存后前台读不到新内容。
 * JSON 经 file_get_contents + json_decode 读取，不经过 opcache，写入即时生效。
 */
final class Cache
{
    const INDEX = 'page_index.json';
    public static function index()
    {
        $file = str_replace('\\', '/', Loader::root()) . '/storage/cache/' . self::INDEX;
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                return $data;
            }
        }
        return self::rebuild();
    }
    public static function rebuild()
    {
        // 归一化为正斜杠：Windows 下 SplFileInfo::getPathname() 返回反斜杠，
        // 不归一会导致后续 substr 相对路径计算错位
        $root = str_replace('\\', '/', Loader::root()) . '/storage/content';
        $items = [];
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if ($f->getExtension() !== 'md') {
                    continue;
                }
                $parsed = MarkdownFrontmatter::parse((string) file_get_contents($f->getPathname()));
                $meta = $parsed['meta'];
                $full = str_replace('\\', '/', $f->getPathname());
                $rel = ltrim(substr($full, strlen($root)), '/');
                if ($meta['slug'] === '') {
                    $meta['slug'] = pathinfo($rel, PATHINFO_FILENAME);
                }
                $items[] = [
                    'file' => $rel,
                    'title' => $meta['title'],
                    'slug' => $meta['slug'],
                    'type' => $meta['type'],
                    'date' => $meta['date'],
                    'summary' => $meta['summary'],
                    'image' => $meta['image'],
                    'tags' => $meta['tags'],
                    // GEO 页面级字段（v1.1）
                    'geo_service_area' => isset($meta['geo_service_area']) ? $meta['geo_service_area'] : '',
                    'geo_keywords' => isset($meta['geo_keywords']) ? $meta['geo_keywords'] : '',
                    'geo_region_tag' => isset($meta['geo_region_tag']) ? $meta['geo_region_tag'] : '',
                    'geo_hide_from_llms' => !empty($meta['geo_hide_from_llms']),
                    // P1 高级设置（缺省值由 blankMeta 兜底，旧内容自动补默认）
                    'status' => isset($meta['status']) ? $meta['status'] : 'published',
                    'sort_weight' => (int) (isset($meta['sort_weight']) ? $meta['sort_weight'] : 0),
                    'mtime' => $f->getMTime(),
                ];
            }
        }
        usort($items, static function ($a, $b) {
            return ($b['mtime'] === $a['mtime'] ? 0 : ($b['mtime'] < $a['mtime'] ? -1 : 1)) ? $b['mtime'] === $a['mtime'] ? 0 : ($b['mtime'] < $a['mtime'] ? -1 : 1) : strcmp($a['slug'], $b['slug']);
        });
        FileWriter::writeJson('cache', self::INDEX, $items);
        return $items;
    }
    public static function clear()
    {
        $dir = str_replace('\\', '/', Loader::root()) . '/storage/cache';
        foreach (glob($dir . '/*') ? glob($dir . '/*') : [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        return self::rebuild();
    }
}