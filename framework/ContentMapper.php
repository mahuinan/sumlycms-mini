<?php

namespace Mini;

/**
 * 旧站内容 → 新站栏目映射器。
 *
 * 三保险：预览对比 → 草稿隔离（storage/temp/drafts/）→ 人工确认发布。
 * 绝不直接写入或覆盖 storage/content/ 下的正式内容。
 *
 * 识别策略：本地关键词规则为底座（离线可用）；若 AI 已配置，则一次性批量请求
 * AI 做语义增强，AI 失败自动回退规则结果，不阻断迁移流程。
 */
final class ContentMapper
{
    const DRAFT_DIR = 'drafts';
    const DRAFT_INDEX = 'drafts/index.json';
    /** 旧站页面 → 栏目类型的关键词规则（AI 增强前的底座） */
    private $typePatterns = ['home_intro' => ['首页', '主页', '欢迎', '公司简介', '企业介绍'], 'about' => ['关于我们', '公司简介', '企业简介', '集团介绍', '发展历程', '企业文化'], 'product_list' => ['产品中心', '产品展示', '产品列表', '主营产品', '设备型号'], 'product_item' => ['产品详情', '产品参数', '规格型号', '技术参数'], 'service' => ['服务项目', '服务内容', '售后服务', '技术支持', '解决方案'], 'news_list' => ['新闻动态', '资讯中心', '企业新闻', '行业资讯', '最新消息'], 'news_item' => ['新闻详情', '公告', '通知', '动态'], 'case' => ['客户案例', '成功案例', '项目案例', '应用案例'], 'faq' => ['常见问题', '帮助中心', '咨询问答', 'faq'], 'contact' => ['联系我们', '联系方式', '在线留言', '公司地址'], 'policy' => ['隐私政策', '隐私声明', '用户协议', '法律声明', '网站地图']];
    private $ai;
    public function __construct($ai = null)
    {
        $this->ai = $ai;
    }
    public static function fromConfig($config)
    {
        return new self(AIClient::fromConfig($config));
    }
    /** 分析扫描结果，输出映射建议清单（不写入任何文件） */
    public function analyzeAndMap($scannedPages)
    {
        $pages = [];
        foreach ($scannedPages as $p) {
            if (!is_array($p)) {
                continue;
            }
            $title = trim((string) (isset($p['title']) ? $p['title'] : ''));
            $url = trim((string) (isset($p['url']) ? $p['url'] : ''));
            if ($title === '' && $url === '') {
                continue;
            }
            $pages[] = $p;
        }
        if (!$pages) {
            return [];
        }
        $aiHints = $this->aiHints($pages);
        $mapped = [];
        foreach ($pages as $i => $page) {
            $title = trim((string) (isset($page['title']) ? $page['title'] : ''));
            $url = trim((string) (isset($page['url']) ? $page['url'] : ''));
            $text = $this->pageText($page);
            $type = $this->detectType($title, $text, $url);
            $target = $this->suggestTarget($type, $page, $title);
            $hint = isset($aiHints[$i]) ? $aiHints[$i] : null;
            if (is_array($hint)) {
                $valid = ['home_intro', 'about', 'product', 'service', 'article', 'case', 'faq', 'contact', 'skip'];
                if (isset($hint['target_type']) && in_array($hint['target_type'], $valid, true)) {
                    $target = $this->targetFromAi((string) $hint['target_type'], $title, $page);
                    $type = (string) (isset($hint['detected_type']) ? $hint['detected_type'] : $type);
                }
                if (isset($hint['confidence'])) {
                    $target['confidence'] = max(0, min(100, (int) $hint['confidence']));
                }
                if (!empty($hint['reason'])) {
                    $target['reason'] = (string) $hint['reason'];
                }
                if (!empty($hint['suggested_title'])) {
                    $target['suggested_title'] = (string) $hint['suggested_title'];
                }
                if (!empty($hint['extract_summary'])) {
                    $target['extract_summary'] = (string) $hint['extract_summary'];
                }
                $target['ai_enhanced'] = true;
            }
            $mapped[] = ['source_title' => $title, 'source_url' => $url, 'source_type' => $type, 'target_type' => $target['type'], 'target_path' => $target['path'], 'confidence' => $target['confidence'], 'action' => $target['type'] === 'skip' ? 'skipped' : 'suggested', 'exists' => $target['path'] !== '' && FileWriter::exists('content', $target['path']), 'reason' => isset($target['reason']) ? $target['reason'] : '', 'ai_enhanced' => !empty($target['ai_enhanced']), 'preview' => $this->generatePreview($page, $target)];
        }
        return $mapped;
    }
    /** 关键词识别；命中数越多置信度越高，无命中返回 skip */
    private function detectType($title, $text, $url)
    {
        $hay = mb_strtolower($title . ' ' . mb_substr($text, 0, 800) . ' ' . $url);
        $best = '';
        $bestScore = 0;
        foreach ($this->typePatterns as $type => $words) {
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($hay, mb_strtolower((string) $w))) {
                    $score++;
                }
            }
            // 标题命中权重更高
            foreach ($words as $w) {
                if (str_contains(mb_strtolower($title), mb_strtolower((string) $w))) {
                    $score += 2;
                }
            }
            if ($score > $bestScore) {
                $best = $type;
                $bestScore = $score;
            }
        }
        if ($bestScore === 0) {
            // URL 兜底：常见栏目段
            $path = mb_strtolower((string) (($__cg56_1 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_1 : ''));
            foreach (['products?', 'news', 'cases?', 'faq', 'about', 'contact', 'service'] as $seg) {
                if (preg_match('#/' . $seg . '(/|$)#', $path)) {
                    return true === str_starts_with($seg, 'product') ? 'product_item' : (true === str_starts_with($seg, 'news') ? 'news_item' : (true === str_starts_with($seg, 'case') ? 'case' : rtrim($seg, '?')));
                }
            }
            return 'skip';
        }
        return $best;
    }
    private function suggestTarget($type, $page, $title)
    {
        $base = 55 + min(35, 10 * 1);
        $slug = $this->slugFrom($title, (string) (isset($page['url']) ? $page['url'] : ''));
        switch ($type) {
            case 'home_intro':
                return ['type' => 'page', 'path' => 'home.md', 'confidence' => min(95, $base + 30), 'reason' => '首页简介区块（已存在，需人工预览差异）'];
            case 'about':
                return ['type' => 'page', 'path' => 'about.md', 'confidence' => min(95, $base + 25), 'reason' => '关于我们页面'];
            case 'contact':
                return ['type' => 'page', 'path' => 'contact.md', 'confidence' => min(92, $base + 20), 'reason' => '联系页联系方式（已存在，需人工确认）'];
            case 'faq':
                return ['type' => 'faq', 'path' => 'faq.md', 'confidence' => min(92, $base + 18), 'reason' => 'FAQ 页面追加条目'];
            case 'product_list':
            case 'product_item':
                return ['type' => 'product', 'path' => 'products/' . $slug . '.md', 'confidence' => $base + 12, 'reason' => '产品中心 · 新建产品页'];
            case 'service':
                return ['type' => 'service', 'path' => 'services/' . $slug . '.md', 'confidence' => $base + 8, 'reason' => '服务介绍页面'];
            case 'news_list':
            case 'news_item':
                return ['type' => 'article', 'path' => 'articles/' . $slug . '.md', 'confidence' => $base + 10, 'reason' => '资讯文章 · 新建文章'];
            case 'case':
                return ['type' => 'case', 'path' => 'cases/' . $slug . '.md', 'confidence' => $base + 8, 'reason' => '客户案例页面'];
            case 'policy':
            default:
                return ['type' => 'skip', 'path' => '', 'confidence' => 82, 'reason' => '不导入此页面'];
        }
    }
    private function targetFromAi($targetType, $title, $page)
    {
        $slug = $this->slugFrom($title, (string) (isset($page['url']) ? $page['url'] : ''));
        switch ($targetType) {
            case 'home_intro':
                return ['type' => 'page', 'path' => 'home.md', 'confidence' => 0, 'reason' => 'AI 判定：首页简介'];
            case 'about':
                return ['type' => 'page', 'path' => 'about.md', 'confidence' => 0, 'reason' => 'AI 判定：关于我们'];
            case 'product':
                return ['type' => 'product', 'path' => 'products/' . $slug . '.md', 'confidence' => 0, 'reason' => 'AI 判定：产品'];
            case 'service':
                return ['type' => 'service', 'path' => 'services/' . $slug . '.md', 'confidence' => 0, 'reason' => 'AI 判定：服务'];
            case 'article':
                return ['type' => 'article', 'path' => 'articles/' . $slug . '.md', 'confidence' => 0, 'reason' => 'AI 判定：文章'];
            case 'case':
                return ['type' => 'case', 'path' => 'cases/' . $slug . '.md', 'confidence' => 0, 'reason' => 'AI 判定：案例'];
            case 'faq':
                return ['type' => 'faq', 'path' => 'faq.md', 'confidence' => 0, 'reason' => 'AI 判定：FAQ'];
            case 'contact':
                return ['type' => 'page', 'path' => 'contact.md', 'confidence' => 0, 'reason' => 'AI 判定：联系页'];
            default:
                return ['type' => 'skip', 'path' => '', 'confidence' => 0, 'reason' => 'AI 判定：跳过'];
        }
    }
    /** 一次性批量 AI 分析（最多 15 页），失败返回空数组，自动回退规则 */
    private function aiHints($pages)
    {
        if ($this->ai === null || !$this->ai->enabled()) {
            return [];
        }
        $batch = array_slice($pages, 0, 15);
        $list = [];
        foreach ($batch as $i => $p) {
            $list[] = ['index' => $i, 'title' => (string) (isset($p['title']) ? $p['title'] : ''), 'url' => (string) (isset($p['url']) ? $p['url'] : ''), 'excerpt' => mb_substr($this->pageText($p), 0, 300)];
        }
        $prompt = "你是网站内容迁移助手。分析以下旧站页面，识别类型并建议新站对应栏目。\n" . "可选目标栏目：home_intro / about / product / service / article / case / faq / contact / skip\n" . "页面清单（JSON）：\n" . json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n" . "仅基于实际内容判定，不确定标注低置信度，绝不编造内容。\n" . "输出纯 JSON 数组，每项格式：\n" . '[{"index":0,"detected_type":"类型编码","target_type":"目标栏目","confidence":85,' . '"reason":"判定依据简述","suggested_title":"优化后的标题","extract_summary":"核心摘要"}]';
        try {
            $text = $this->ai->generate($prompt);
        } catch (\Exception $ex) {
            return [];
        }
        $json = json_decode($text, true);
        if (!is_array($json)) {
            // 兼容 AI 返回 ```json ... ``` 包裹
            if (preg_match('/\[[\s\S]*\]/', $text, $m)) {
                $json = json_decode($m[0], true);
            }
        }
        if (!is_array($json)) {
            return [];
        }
        $out = [];
        foreach ($json as $item) {
            if (!is_array($item) || !isset($item['index'])) {
                continue;
            }
            $i = (int) $item['index'];
            if ($i >= 0 && $i < count($pages)) {
                $out[$i] = $item;
            }
        }
        return $out;
    }
    /** 生成「旧内容 vs 建议」预览摘要（用于采纳前的对比展示） */
    private function generatePreview($page, $target)
    {
        $title = (string) (isset($page['title']) ? $page['title'] : '');
        $text = $this->pageText($page);
        $out = '旧站：' . ($title !== '' ? $title : '（无标题）') . ' · ' . (string) (isset($page['url']) ? $page['url'] : '') . "\n" . '摘要：' . mb_substr($text, 0, 120) . (mb_strlen($text) > 120 ? '…' : '') . "\n" . '→ 新站：' . ($target['path'] !== '' ? $target['path'] : '跳过（不导入）') . '（' . (int) (isset($target['confidence']) ? $target['confidence'] : 0) . '%）';
        return $out;
    }
    /**
     * 采纳选中项 → 写入草稿库。已存在目标则标记 needs_review + 差异预览，绝不覆盖。
     *
     * @return array{success:array,skipped:array,failed:array}
     */
    public function writeToDraft($selectedMappings)
    {
        $result = ['success' => [], 'skipped' => [], 'failed' => []];
        $index = $this->loadIndex();
        foreach ($selectedMappings as $item) {
            if (!is_array($item) || empty($item['accepted'])) {
                continue;
            }
            $targetPath = trim((string) (isset($item['target_path']) ? $item['target_path'] : ''));
            if ($targetPath === '' || (isset($item['target_type']) ? $item['target_type'] : '') === 'skip') {
                $result['skipped'][] = $item;
                continue;
            }
            // 双重防护：禁止绝对路径 / 目录穿越 / 非 .md 目标
            if (preg_match('#(^/|\.\.|\\\\|\0)#', $targetPath) || !str_ends_with($targetPath, '.md')) {
                $result['failed'][] = $item + ['error' => '非法目标路径'];
                continue;
            }
            $exists = FileWriter::exists('content', $targetPath);
            $old = $exists ? FileWriter::read('content', $targetPath) : '';
            $markdown = $this->convertToFrontmatter($item, $targetPath);
            $name = date('Ymd_His') . '-' . substr(md5($targetPath . microtime(true)), 0, 8) . '.md';
            $rel = self::DRAFT_DIR . '/' . $name;
            try {
                FileWriter::write('temp', $rel, $markdown);
                $index[$name] = ['name' => $name, 'source_title' => (string) (isset($item['source_title']) ? $item['source_title'] : ''), 'source_url' => (string) (isset($item['source_url']) ? $item['source_url'] : ''), 'target_path' => $targetPath, 'target_type' => (string) (isset($item['target_type']) ? $item['target_type'] : 'page'), 'confidence' => (int) (isset($item['confidence']) ? $item['confidence'] : 0), 'exists' => $exists, 'needs_review' => $exists, 'diff' => $exists ? $this->diffPreview($old, $markdown) : '', 'created_at' => date('Y-m-d H:i:s'), 'status' => 'draft'];
                $entry = $index[$name];
                if ($exists) {
                    $result['skipped'][] = $entry;
                    // 需人工预览差异后决定
                } else {
                    $result['success'][] = $entry;
                }
            } catch (\Exception $ex) {
                $result['failed'][] = $item + ['error' => $ex->getMessage()];
            }
        }
        $this->saveIndex($index);
        return $result;
    }
    /**
     * AI 从零生成案例/文章草稿（不写入正式内容区）。
     * $kind: case=客户案例 / article=行业动态；$count: 篇数 1-10。
     * 生成结果走与旧站映射完全相同的草稿区与审核发布流程。
     */
    public function generateDrafts($kind, $count, $site)
    {
        $result = ['success' => [], 'skipped' => [], 'failed' => []];
        if ($this->ai === null || !$this->ai->enabled()) {
            $result['failed'][] = ['error' => 'AI 未配置或未启用'];
            return $result;
        }
        $count = max(1, min(10, $count));
        $kind = $kind === 'case' ? 'case' : 'article';
        $co = isset($site['company']) ? $site['company'] : [];
        $name = (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : '本公司'));
        $industry = (string) (isset($co['industry']) ? $co['industry'] : '');
        $desc = (string) (isset($co['description']) ? $co['description'] : '');
        $base = "公司名称：{$name}\n行业：{$industry}\n主营：{$desc}\n";
        if ($kind === 'case') {
            $task = "生成 {$count} 篇客户成功案例。每篇包含：客户背景、面临的挑战、我方解决方案、取得的成效。" . "标题具体、有行业质感，内容真实克制，不编造可核实的虚假数据与客户名称（客户可用「某制造企业」等泛称）。";
        } else {
            $task = "生成 {$count} 篇行业动态/资讯文章。围绕行业趋势、技术动态、企业观点等主题，" . "内容专业有观点，不编造可核实的虚假新闻事件或具体数字。";
        }
        $prompt = "你是企业网站内容编辑。{$task}\n{$base}" . "输出纯 JSON 数组，不要 markdown 代码块，每项格式：\n" . '[{"title":"标题","summary":"80字以内摘要","body":"正文，用两段以上，每段用 \n\n 分隔"}]' . "\n要求：只输出 JSON，标题与正文用中文，正文 200-400 字。";
        try {
            $text = $this->ai->generate($prompt);
        } catch (\Exception $ex) {
            $result['failed'][] = ['error' => 'AI 生成失败：' . $ex->getMessage()];
            return $result;
        }
        // 清洗 markdown 围栏与前后杂讯，提取 JSON 数组
        $text = trim((string) $text);
        $text = ($__cg56_2 = preg_replace('/^```(?:json)?\s*/i', '', $text)) !== null ? $__cg56_2 : $text;
        $text = ($__cg56_3 = preg_replace('/\s*```\s*$/', '', $text)) !== null ? $__cg56_3 : $text;
        $start = strpos($text, '[');
        $end = strrpos($text, ']');
        if ($start !== false && $end !== false && $end > $start) {
            $text = substr($text, $start, $end - $start + 1);
        }
        $items = json_decode($text, true);
        if (!is_array($items)) {
            $result['failed'][] = ['error' => 'AI 返回内容无法解析为 JSON，请重试'];
            return $result;
        }
        $prefix = date('ymd') . '-' . substr(md5((string) microtime(true)), 0, 4);
        $i = 0;
        $dir = $kind === 'case' ? 'cases' : 'articles';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string) (isset($item['title']) ? $item['title'] : ''));
            $body = trim((string) (isset($item['body']) ? $item['body'] : ''));
            if ($title === '' || $body === '') {
                continue;
            }
            $i++;
            $slug = ($kind === 'case' ? 'case-' : 'ai-news-') . $prefix . '-' . $i;
            $targetPath = $dir . '/' . $slug . '.md';
            $entry = ['accepted' => true, 'target_type' => $kind, 'target_path' => $targetPath, 'suggested_title' => $title, 'source_title' => $title, 'source_url' => '', 'extract_summary' => trim((string) (isset($item['summary']) ? $item['summary'] : '')), 'content' => $body, 'confidence' => 100];
            $r = $this->writeToDraft([$entry]);
            if ($r['success']) {
                $result['success'] = array_merge($result['success'], $r['success']);
            } elseif ($r['failed']) {
                $result['failed'] = array_merge($result['failed'], $r['failed']);
            } else {
                $result['skipped'] = array_merge($result['skipped'], $r['skipped']);
            }
        }
        return $result;
    }
    /** 草稿列表（内容管理「待审核」标签使用） */
    public function draftList()
    {
        $index = $this->loadIndex();
        $out = [];
        foreach ($index as $name => $meta) {
            if (!is_array($meta) || !FileWriter::exists('temp', self::DRAFT_DIR . '/' . $name)) {
                continue;
            }
            $out[] = $meta;
        }
        usort($out, static function ($a, $b) {
            return strcmp((string) (isset($b['created_at']) ? $b['created_at'] : ''), (string) (isset($a['created_at']) ? $a['created_at'] : ''));
        });
        return $out;
    }
    public function draftBody($name)
    {
        if (preg_match('#[^a-zA-Z0-9_\-.]#', $name)) {
            return '';
        }
        return FileWriter::read('temp', self::DRAFT_DIR . '/' . $name);
    }
    /** 人工确认发布：草稿 → 正式内容（目标已存在时必须显式确认覆盖） */
    public function publishDraft($name, $confirmOverwrite = false)
    {
        if (preg_match('#[^a-zA-Z0-9_\-.]#', $name)) {
            return ['ok' => false, 'error' => '非法草稿名'];
        }
        $index = $this->loadIndex();
        if (!isset($index[$name])) {
            return ['ok' => false, 'error' => '草稿不存在'];
        }
        $meta = $index[$name];
        $target = (string) (isset($meta['target_path']) ? $meta['target_path'] : '');
        if ($target === '' || preg_match('#(^/|\.\.|\\\\|\0)#', $target)) {
            return ['ok' => false, 'error' => '非法目标路径'];
        }
        $raw = $this->draftBody($name);
        if ($raw === '') {
            return ['ok' => false, 'error' => '草稿内容为空'];
        }
        if (FileWriter::exists('content', $target) && !$confirmOverwrite) {
            return ['ok' => false, 'error' => '目标已存在，请确认覆盖', 'needs_review' => true];
        }
        try {
            FileWriter::write('content', $target, $raw);
            FileWriter::delete('temp', self::DRAFT_DIR . '/' . $name);
            unset($index[$name]);
            $this->saveIndex($index);
            Cache::clear();
            return ['ok' => true, 'target' => $target];
        } catch (\Exception $ex) {
            return ['ok' => false, 'error' => $ex->getMessage()];
        }
    }
    /** 人工调整草稿内容（只写草稿区，不碰正式内容） */
    public function updateDraft($name, $body)
    {
        if (preg_match('#[^a-zA-Z0-9_\-.]#', $name) || trim($body) === '') {
            return false;
        }
        $index = $this->loadIndex();
        if (!isset($index[$name])) {
            return false;
        }
        FileWriter::write('temp', self::DRAFT_DIR . '/' . $name, $body);
        if (!empty($index[$name]['exists'])) {
            $old = FileWriter::read('content', (string) $index[$name]['target_path']);
            $index[$name]['diff'] = $this->diffPreview($old, $body);
            $this->saveIndex($index);
        }
        return true;
    }
    public function deleteDraft($name)
    {
        if (preg_match('#[^a-zA-Z0-9_\-.]#', $name)) {
            return false;
        }
        $index = $this->loadIndex();
        unset($index[$name]);
        $this->saveIndex($index);
        return FileWriter::delete('temp', self::DRAFT_DIR . '/' . $name);
    }
    /** 简单行级差异预览（只展示前 40 行，避免长文撑爆页面） */
    public function diffPreview($old, $new)
    {
        $a = preg_split('/\r?\n/', trim($old)) ? preg_split('/\r?\n/', trim($old)) : [];
        $b = preg_split('/\r?\n/', trim($new)) ? preg_split('/\r?\n/', trim($new)) : [];
        $lines = [];
        $lines[] = '--- 现有内容';
        foreach (array_slice($a, 0, 40) as $l) {
            $lines[] = '- ' . mb_substr($l, 0, 160);
        }
        $lines[] = '+++ AI 建议（草稿）';
        foreach (array_slice($b, 0, 40) as $l) {
            $lines[] = '+ ' . mb_substr($l, 0, 160);
        }
        return implode("\n", $lines);
    }
    private function convertToFrontmatter($item, $targetPath)
    {
        $title = trim((string) (isset($item['suggested_title']) ? $item['suggested_title'] : (isset($item['source_title']) ? $item['source_title'] : '')));
        $slug = pathinfo($targetPath, PATHINFO_FILENAME);
        $text = $this->pageText($item);
        $summary = trim((string) (isset($item['extract_summary']) ? $item['extract_summary'] : ''));
        if ($summary === '') {
            $summary = mb_substr($text, 0, 120);
        }
        $meta = ['title' => $title !== '' ? $title : $slug, 'slug' => $slug, 'type' => (string) (isset($item['target_type']) ? $item['target_type'] : 'article'), 'date' => date('Y-m-d'), 'summary' => $summary, 'image' => '', 'tags' => [], 'source_url' => (string) (isset($item['source_url']) ? $item['source_url'] : '')];
        $body = $this->toBodyHtml($title, $text);
        return MarkdownFrontmatter::build($meta, $body);
    }
    private function toBodyHtml($title, $text)
    {
        $parts = preg_split('/\n{2,}/', trim($text)) ? preg_split('/\n{2,}/', trim($text)) : [];
        $html = '<h2>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h2>';
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $html .= '<p>' . nl2br(htmlspecialchars($p, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        }
        // 溯源 URL 已存 frontmatter source_url，正文不再追加，避免前台对外暴露采集来源
        return $html;
    }
    private function pageText($page)
    {
        foreach (['content', 'body', 'html', 'text', 'summary'] as $k) {
            $v = trim(strip_tags((string) (isset($page[$k]) ? $page[$k] : '')));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }
    private function slugFrom($title, $url)
    {
        $seg = trim((string) (($__cg56_4 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_4 : ''), '/');
        $last = explode('/', $seg);
        $candidate = end($last) ? end($last) : '';
        $candidate = preg_replace('/[^a-zA-Z0-9\-]/i', '-', strtolower($candidate)) ? preg_replace('/[^a-zA-Z0-9\-]/i', '-', strtolower($candidate)) : '';
        $candidate = trim($candidate, '-');
        if ($candidate === '' || is_numeric($candidate)) {
            $candidate = preg_replace('/[^a-zA-Z0-9\-]/i', '-', strtolower($title)) ? preg_replace('/[^a-zA-Z0-9\-]/i', '-', strtolower($title)) : '';
            $candidate = trim($candidate, '-');
        }
        if ($candidate === '') {
            $candidate = 'migrated-' . substr(md5($url . $title), 0, 8);
        }
        return mb_substr($candidate, 0, 60);
    }
    private function loadIndex()
    {
        if (!FileWriter::exists('temp', self::DRAFT_INDEX)) {
            return [];
        }
        $d = json_decode(FileWriter::read('temp', self::DRAFT_INDEX), true);
        return is_array($d) ? $d : [];
    }
    private function saveIndex($index)
    {
        FileWriter::writeJson('temp', self::DRAFT_INDEX, $index);
    }
}