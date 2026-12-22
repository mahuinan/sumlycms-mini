<?php

/**
 * 后台唯一入口：控制台 / 内容管理 / AI生成 / SEO·GEO / 内容智能采集 / 旧站迁移 / 设置。
 * 所有动作在顶部 POST 分发，处理后重定向防重复提交；鉴权 30 天超时（滑动窗口）。
 * 渲染层使用 TailwindCSS（Play CDN，无构建工具）；PHP 逻辑与数据契约不变。
 */
require __DIR__ . '/../framework/VersionGuard.php';
mini_version_guard(__DIR__ . '/../storage/config/requirements.json');
require __DIR__ . '/../framework/Loader.php';
\Mini\Loader::register();
use Mini\AIClient;
use Mini\Auth;
use Mini\Cache;
use Mini\CollectService;
use Mini\Config;
use Mini\Content\ContentSync;
use Mini\Env;
use Mini\FileWriter;
use Mini\GeoAudit;
use Mini\GeoFaq;
use Mini\Sync\PromoClient;
use Mini\Guard;
use Mini\Knowledge;
use Mini\InternalLink;
use Mini\License\FeatureGate;
use Mini\License\LicenseManager;
use Mini\MarkdownFrontmatter;
use Mini\MediaOptimizer;
use Mini\Router;
use Mini\Runtime;
use Mini\SeoAdvisor;
use Mini\SeoAudit;
use Mini\Update\UpdateManager;
use Mini\WebFetcher;
// ---- 会话：30 天免登录（滑动窗口）----
// 应用超时用下方 SESSION_TTL；这里同步底层 cookie/session 生命周期，避免 PHP GC 与浏览器 cookie 提前踢人。
define('SESSION_TTL', 30 * 86400);
// 30 天
$__sessDir = dirname(__DIR__) . '/storage/sessions';
if (!is_dir($__sessDir)) {
    @mkdir($__sessDir, 0775, true);
}
if (is_dir($__sessDir) && is_writable($__sessDir)) {
    session_save_path($__sessDir);
    // 独立目录，避免被其他站点 GC 误删
}
ini_set('session.gc_maxlifetime', (string) SESSION_TTL);
ini_set('session.cookie_lifetime', (string) SESSION_TTL);
session_name('mini_admin_sid');
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params(['lifetime' => SESSION_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
} else {
    session_set_cookie_params(SESSION_TTL, '/', '', false, true);
}
session_start();
// 后台页面禁止浏览器缓存：避免旧版表单在升级后被仍打开的标签页或缓存复用，误把分批接口当普通表单提交
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
}
define('MINI_ADMIN_VIEW_ENTRY', true);
// ---- 安全守卫：敏感目录/文件禁止 web 访问（PHP 层兜底） ----
if (Guard::isBlocked(\Mini\Env::requestPath())) {
    \Mini\Env::status(404);
    echo '<!doctype html><meta charset="utf-8"><title>404</title><h1>404 Not Found</h1>';
    exit;
}
// ---- 鉴权：30 天超时（每次请求刷新 login_at，形成滑动窗口）----
if (empty($_SESSION['admin_ok'])) {
    Env::redirect('login.php', 302);
    exit;
}
if (isset($_SESSION['login_at']) && time() - (int) $_SESSION['login_at'] > SESSION_TTL) {
    session_destroy();
    Env::redirect('login.php?timeout=1', 302);
    exit;
}
$_SESSION['login_at'] = time();
$config = new Config();
$__me = (string) (isset($_SESSION['admin_user']) ? $_SESSION['admin_user'] : 'admin');
$site = $config->get('site');
$aiCfg = $config->get('ai');
$index = Cache::index();
// 周心跳：匿名安装统计上报（7 天一次，2 秒超时，失败静默不影响后台使用）
$__rt = json_decode((string) FileWriter::read('config', 'runtime.json'), true);
if (!is_array($__rt)) {
    $__rt = [];
}
if (time() - (int) (isset($__rt['stats_last_ping']) ? $__rt['stats_last_ping'] : 0) > 7 * 86400) {
    $__hbHost = strtolower(preg_replace('/[^a-z0-9.\-]/i', '', (string) (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '')));
    $__hbHost = preg_replace('/^www\./', '', $__hbHost);
    // 域名判定：8.x 用 filter_var；5.6 没有该过滤器，改用等价规则（不含连续点、不以点开头）
    $__hbOk = $__hbHost !== '' && (defined('FILTER_VALIDATE_DOMAIN') ? (bool) filter_var($__hbHost, FILTER_VALIDATE_DOMAIN) : strpos($__hbHost, '..') === false && substr($__hbHost, 0, 1) !== '.');
    if ($__hbOk) {
        $__rt['stats_last_ping'] = time();
        try {
            FileWriter::writeJson('config', 'runtime.json', $__rt);
        } catch (\Exception $t) {
        }
        $__hbCtx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 2.0, 'header' => "Content-Type: application/json\r\n", 'content' => json_encode(['event' => 'ping', 'domain' => $__hbHost, 'site_name' => mb_substr((string) (isset($site['company']['name']) ? $site['company']['name'] : (isset($site['name']) ? $site['name'] : '')), 0, 60), 'version' => (string) (isset($__rt['version']) ? $__rt['version'] : ''), 'php' => PHP_VERSION]), 'ignore_errors' => true]]);
        @file_get_contents('https://www.cms.wang/api/install-stats', false, $__hbCtx);
    }
}
$flash = '';
$ueEditor = false;
// ---- 辅助 ----
function e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function go($url)
{
    Env::redirect($url, 302);
    exit;
}
/** P2 展示层共用授权只读实例：一次请求只做一次验签（headerHtml / footerHtml / 价值卡通吃） */
function licenseUi()
{
    static $lm = null;
    if ($lm === null) {
        $lm = new LicenseManager();
    }
    return $lm;
}
/** 当前是否处于有效授权（含宽限期）；仅用于 UI 展示，拦截判定一律走 FeatureGate */
function licenseActive()
{
    return !empty(licenseUi()->status()['valid']);
}
/** AJAX JSON 输出（Unsplash 搜索/下载用，失败不中断编辑页） */
function jsonOut($data)
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
/** 文章图库：从前端 JSON 隐藏字段安全还原，过滤危险协议与相对路径逃逸 */
function galleryFromPost($raw)
{
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        return [];
    }
    $out = [];
    foreach ($d as $img) {
        if (!is_array($img)) {
            continue;
        }
        $url = trim((string) (isset($img['url']) ? $img['url'] : ''));
        if ($url === '' || preg_match('#^(javascript|data|vbscript):#i', $url)) {
            continue;
        }
        if (!preg_match('#^(/|\./|https?://)#i', $url) || str_contains($url, '..')) {
            continue;
        }
        $out[] = ['url' => $url, 'alt' => mb_substr(trim((string) (isset($img['alt']) ? $img['alt'] : '')), 0, 200), 'source' => mb_substr(trim((string) (isset($img['source']) ? $img['source'] : '')), 0, 40), 'source_id' => mb_substr(trim((string) (isset($img['source_id']) ? $img['source_id'] : '')), 0, 80), 'author' => mb_substr(trim((string) (isset($img['author']) ? $img['author'] : '')), 0, 120), 'author_url' => mb_substr(trim((string) (isset($img['author_url']) ? $img['author_url'] : '')), 0, 300)];
    }
    return array_slice($out, 0, 30);
}
function typeName($t)
{
    return ($__cg56_1 = ['home' => '首页', 'page' => '单页', 'product' => '产品', 'service' => '服务', 'case' => '案例', 'article' => '文章', 'faq' => 'FAQ']) !== null && isset($__cg56_1[$t]) ? $__cg56_1[$t] : $t;
}
function dirFor($t)
{
    return ($__cg56_2 = ['product' => 'products', 'service' => 'services', 'case' => 'cases', 'article' => 'articles', 'page' => 'pages']) !== null && isset($__cg56_2[$t]) ? $__cg56_2[$t] : '';
}
function manualFlags()
{
    $raw = FileWriter::read('temp', 'manual_edited.json');
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}
function markManual($file, $on = true)
{
    $f = manualFlags();
    if ($on) {
        $f[$file] = true;
    } else {
        unset($f[$file]);
    }
    FileWriter::writeJson('temp', 'manual_edited.json', $f);
}
function drafts()
{
    $d = json_decode(FileWriter::read('temp', 'ai_draft.json'), true);
    return is_array($d) ? $d : [];
}
function saveDrafts($d)
{
    FileWriter::writeJson('temp', 'ai_draft.json', $d);
}
function reviewState()
{
    $d = json_decode(FileWriter::read('temp', 'review_state.json'), true);
    return is_array($d) ? $d : [];
}
function saveReviewState($s)
{
    FileWriter::writeJson('temp', 'review_state.json', $s);
}
/** 记录一条生成内容为待审核；重复生成时保留最初的原文备份，便于驳回回到生成前。 */
function markReviewPending($file, $backup)
{
    $s = reviewState();
    $prev = isset($s[$file]) ? $s[$file] : [];
    $s[$file] = ['status' => 'pending', 'time' => date('Y-m-d H:i:s'), 'backup' => !empty($prev['backup']) ? $prev['backup'] : $backup];
    saveReviewState($s);
}
function markReviewApproved($file)
{
    $s = reviewState();
    if (isset($s[$file])) {
        $s[$file]['status'] = 'approved';
        saveReviewState($s);
    }
}
function findByFile($file)
{
    global $index;
    foreach ($index as $en) {
        if ($en['file'] === $file) {
            return $en;
        }
    }
    return null;
}
/** 通用图片字段：缩略预览 + 直接上传 + URL 兜底。所有图片表单统一用此组件，复用 UEditor 上传端点。
 *  $altName 非空时追加 Alt 文本输入框（可手动覆盖自动填充值）。 */
function imageFieldHtml($name, $value, $altName = '', $altValue = '')
{
    $html = '<div class="img-field" data-image-field>' . '<div class="flex items-start gap-3">' . '<div class="img-preview shrink-0"></div>' . '<div class="flex-1 min-w-0">' . '<div class="flex flex-wrap items-center gap-2 mb-2">' . '<button type="button" class="img-upload-btn ' . bc('sm') . '">⬆ 上传图片</button>' . '<button type="button" class="img-clear-btn ' . bc('sm-ghost') . '">清除</button>' . '<input type="file" class="img-file hidden" accept=".jpg,.jpeg,.png,.gif,.webp,.bmp">' . '</div>' . '<input name="' . e($name) . '" class="img-url ' . ic() . '" value="' . e($value) . '" placeholder="上传后自动填入，或手动粘贴图片 URL">' . '<p class="text-xs text-slate-400 mt-1">点「上传图片」直接上传到 storage/media/（jpg/png/gif/webp/bmp，≤5MB）；也可手动填写外部图片 URL。</p>';
    if ($altName !== '') {
        $html .= '<div class="mt-2">' . '<label class="block text-xs text-slate-500 mb-1">图片 Alt 文本（留空 = 自动使用页面标题）</label>' . '<input name="' . e($altName) . '" class="img-alt ' . ic() . '" value="' . e($altValue) . '" placeholder="如：设备车间实拍">' . '<p class="text-xs text-slate-400 mt-1">上传后自动填入页面标题，可随时手动覆盖；留空则前台按「页面标题 + 图片序号」自动补齐。</p>' . '</div>';
    }
    $html .= '</div></div></div>';
    return $html;
}
/** 编辑页「相关页面建议 + 反向内链」区块（固定在编辑表单底部）。
 *  建议项来自正文关键词匹配站内其它页面，可一键插入链接；反向内链列出已指向本页的来源页。
 *  纯展示 + 前端交互，所有数据由 internal_link 端点实时计算，本函数不写盘。 */
function ilPanelHtml($sug, $in, $file, $rel = [])
{
    global $index;
    // B10：已确认关联按「目标文件」建索引，供建议项标记「已确认」并禁止重复确认
    $confirmedTargets = [];
    foreach ($rel as $r) {
        $t = (string) (isset($r['target']) ? $r['target'] : '');
        if ($t !== '') {
            $confirmedTargets[$t] = true;
        }
    }
    $h = '<details open class="mt-4 border border-slate-200 rounded-lg p-3" id="il-panel" data-file="' . e($file) . '">' . '<summary class="cursor-pointer font-medium text-sm text-slate-700 flex items-center gap-2">' . '<span>▾ 内链建议与反向内链</span>' . '<span class="inline-block px-2 py-0.5 rounded-full text-xs bg-slate-100 text-slate-500">' . count($sug) . ' 条建议 · ' . count($in) . ' 条反向内链 · ' . count($rel) . ' 条已确认</span></summary>' . '<div class="mt-3">' . '<div class="flex items-start justify-between gap-3 mb-2">' . '<p class="text-xs text-slate-400 m-0">扫描正文关键词匹配站内其它页面；点击「插入链接」在正文中自动包裹 &lt;a&gt;（保留原文格式、不破坏段落，可撤销）。</p>' . '<button type="button" data-il-scan class="' . bc('sm-ghost') . '">重新扫描</button>' . '</div>' . '<div id="il-list" class="space-y-2">';
    if (!$sug) {
        $h .= '<p class="text-xs text-slate-400 m-0">暂无可匹配的相关页面（正文未出现其它页面的标题关键词，或站内暂无其它内容）。</p>';
    } else {
        foreach ($sug as $s) {
            $tgt = (string) $s['file'];
            $isConfirmed = isset($confirmedTargets[$tgt]);
            $h .= '<div class="flex items-start justify-between gap-3 rounded-lg border border-slate-200 px-3 py-2">' . '<div class="min-w-0">' . '<div class="text-sm text-slate-800 truncate">' . e((string) $s['title']) . '</div>' . '<div class="text-xs text-slate-500">关键词「' . e((string) $s['keyword']) . '」· 正文出现 ' . (int) $s['count'] . ' 次 · 路径 /' . e((string) $s['path']) . (!empty($s['linked']) ? ' · <span class="text-emerald-600">已建立链接</span>' : '') . ($isConfirmed ? ' · <span class="text-violet-600">已确认关联</span>' : '') . '</div></div>' . '<div class="flex items-center gap-2 shrink-0">' . ($isConfirmed ? '<button type="button" data-il-unconfirm data-target="' . e($tgt) . '" class="' . bc('sm-ghost') . '">撤销确认</button>' : '<button type="button" data-il-confirm data-target="' . e($tgt) . '" data-kw="' . e((string) $s['keyword']) . '" class="' . bc('sm-ghost') . '">确认关联</button>') . '<button type="button" data-il-insert data-target="' . e($tgt) . '" data-kw="' . e((string) $s['keyword']) . '" class="' . bc('sm') . '">插入链接</button>' . '</div></div>';
        }
    }
    $h .= '</div>' . '<div class="mt-4">' . '<div class="text-xs font-semibold text-slate-600 mb-1">反向内链（站内已指向本页）</div>' . '<div id="il-inbound">';
    if (!$in) {
        $h .= '<p class="text-xs text-slate-400 m-0">暂无其它页面链接到本页。</p>';
    } else {
        $h .= '<ul class="space-y-1">';
        foreach ($in as $r) {
            $h .= '<li class="text-xs text-slate-600">· <a href="index.php?a=edit&file=' . urlencode((string) $r['file']) . '" class="text-blue-600 hover:underline">' . e((string) $r['title']) . '</a>' . '<span class="text-slate-400"> · ' . (int) $r['count'] . ' 处</span></li>';
        }
        $h .= '</ul>';
    }
    $h .= '</div></div>';
    // B10：已确认关联列表（人工确认后才出现，支持撤销）
    $h .= '<div class="mt-4 pt-3 border-t border-slate-100">' . '<div class="text-xs font-semibold text-slate-600 mb-1">已确认关联（人工确认，跨类型亦可）</div>' . '<div id="il-rel-list">';
    if (!$rel) {
        $h .= '<p class="text-xs text-slate-400 m-0">尚未确认任何关联。点击上方「确认关联」可持久化记录页面间关系。</p>';
    } else {
        $h .= '<ul class="space-y-1">';
        foreach ($rel as $r) {
            $isOut = (string) (isset($r['source']) ? $r['source'] : '') === $file;
            $peer = $isOut ? (string) (isset($r['target']) ? $r['target'] : '') : (string) (isset($r['source']) ? $r['source'] : '');
            $peerTitle = e($peer);
            foreach ($index as $en) {
                if ((string) (isset($en['file']) ? $en['file'] : '') === $peer) {
                    $peerTitle = e((string) (isset($en['title']) ? $en['title'] : $peer));
                    break;
                }
            }
            $h .= '<li class="flex items-center justify-between gap-2 text-xs text-slate-600">' . '<span>' . ($isOut ? '→' : '←') . ' <a href="index.php?a=edit&file=' . urlencode($peer) . '" class="text-blue-600 hover:underline">' . $peerTitle . '</a>' . (!empty($r['cross_type']) ? ' <span class="text-violet-500">[跨类型]</span>' : '') . '<span class="text-slate-400"> · ' . e((string) (isset($r['keyword']) ? $r['keyword'] : '')) . '</span></span>' . '<button type="button" data-il-unconfirm data-target="' . e($peer) . '" class="' . bc('sm-ghost') . '">撤销</button>' . '</li>';
        }
        $h .= '</ul>';
    }
    $h .= '</div></div>' . '<div id="il-msg" class="mt-2 text-xs"></div>' . '</div></details>';
    return $h;
}
// ---- UEditorPlus 服务端协议端点（复用鉴权 + FileWriter，零数据库）----
function ueJson($data)
{
    Env::header('Content-Type', 'application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ueHandle($site)
{
    $action = (string) (isset($_GET['action']) ? $_GET['action'] : '');
    $base = rtrim((string) (isset($site['base_url']) ? $site['base_url'] : ''), '/');
    if ($action === 'config') {
        ueJson(['imageActionName' => 'uploadimage', 'imageFieldName' => 'upfile', 'imageMaxSize' => 5 * 1024 * 1024, 'imageAllowFiles' => ['.png', '.jpg', '.jpeg', '.gif', '.webp', '.bmp'], 'scrawlActionName' => 'uploadscrawl', 'scrawlFieldName' => 'upfile', 'scrawlMaxSize' => 5 * 1024 * 1024, 'videoActionName' => 'uploadvideo', 'videoFieldName' => 'upfile', 'videoMaxSize' => 50 * 1024 * 1024, 'videoAllowFiles' => ['.mp4', '.webm', '.ogg', '.mov', '.m4v'], 'fileActionName' => 'uploadfile', 'fileFieldName' => 'upfile', 'fileMaxSize' => 50 * 1024 * 1024, 'fileAllowFiles' => ['.pdf', '.doc', '.docx', '.xls', '.xlsx', '.ppt', '.pptx', '.zip', '.txt', '.csv'], 'catcherLocalDomain' => [], 'catcherActionName' => 'catchimage', 'imageUrlPrefix' => '', 'imagePathFormat' => '']);
    }
    if (!str_starts_with($action, 'upload')) {
        ueJson(['state' => '请求地址出错']);
    }
    $extMap = ['uploadimage' => ['ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], 'max' => 5 * 1024 * 1024], 'uploadscrawl' => ['ext' => ['png'], 'max' => 5 * 1024 * 1024], 'uploadvideo' => ['ext' => ['mp4', 'webm', 'ogg', 'mov', 'm4v'], 'max' => 50 * 1024 * 1024], 'uploadfile' => ['ext' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'txt', 'csv'], 'max' => 50 * 1024 * 1024]];
    $cfg = isset($extMap[$action]) ? $extMap[$action] : $extMap['uploadfile'];
    $src = '';
    $orig = 'file.' . $cfg['ext'][0];
    if ($action === 'uploadscrawl') {
        $raw = (string) (isset($_POST['upfile']) ? $_POST['upfile'] : '');
        $bin = base64_decode($raw, true);
        if ($bin !== false && strlen($bin) <= $cfg['max']) {
            $src = $bin;
        }
        $orig = 'scrawl.png';
    } else {
        $f = isset($_FILES['upfile']) ? $_FILES['upfile'] : null;
        if ($f && $f['error'] === UPLOAD_ERR_OK && $f['size'] <= $cfg['max']) {
            $src = (string) file_get_contents($f['tmp_name']);
            $orig = basename((string) $f['name']);
        }
    }
    if ($src === '') {
        ueJson(['state' => '上传失败：文件为空或超限']);
    }
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, $cfg['ext'], true)) {
        ueJson(['state' => '上传失败：文件类型不允许']);
    }
    if ($ext === 'jpeg') {
        $ext = 'jpg';
    }
    // 图片类上传走「上传即处理」：文件名清理（中文→拼音+短UUID）+ WebP 副本生成 + Alt 建议值
    // 视频/附件保持原有随机文件名逻辑（不受图片增强影响）
    if ($action === 'uploadimage' || $action === 'uploadscrawl') {
        $altHint = trim((string) (isset($_POST['page_title']) ? $_POST['page_title'] : ''));
        try {
            $opt = MediaOptimizer::optimize($orig, $src, $site, $altHint);
        } catch (\Exception $ex) {
            ueJson(['state' => '写入失败']);
        }
        ueJson(['state' => 'SUCCESS', 'url' => $base . '/storage/media/' . $opt['rel'], 'title' => $opt['name'], 'original' => $orig, 'type' => '.' . $ext, 'size' => strlen($src), 'webpUrl' => $opt['webpRel'] !== null ? $base . '/storage/media/' . $opt['webpRel'] : '', 'alt' => (string) $opt['alt']]);
    }
    $rel = date('Ym') . '/' . bin2hex(random_bytes(10)) . '.' . $ext;
    try {
        FileWriter::write('media', $rel, $src);
    } catch (\Exception $ex) {
        ueJson(['state' => '写入失败']);
    }
    $url = $base . '/storage/media/' . $rel;
    ueJson(['state' => 'SUCCESS', 'url' => $url, 'title' => basename($rel), 'original' => $orig, 'type' => '.' . $ext, 'size' => strlen($src)]);
}
// 独立端点：index.php?ue=1&action=config|uploadimage...
if (isset($_GET['ue'])) {
    ueHandle($site);
}
// 行业 GEO 问答导出（GET，供列表页「导出JSON」链接直连；与 POST case 共用同一 payload 结构）
if (isset($_GET['geofaq_export'])) {
    $__exCfg = GeoFaq::config($site);
    $__exPayload = json_encode(['exported_at' => date('c'), 'site' => (string) (isset($site['name']) ? $site['name'] : ''), 'industry_type' => (string) (isset($site['industry_type']) ? $site['industry_type'] : ''), 'items' => $__exCfg['items']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="geo-faq-' . date('Ymd') . '.json"');
    echo $__exPayload;
    exit;
}
// GEO 知识库 + 诊断报告导出（GET，供管理页「导出JSON」直连）
if (isset($_GET['knowledge_export'])) {
    $__kb = Knowledge::all();
    $__diag = GeoAudit::audit($site, $index, $__kb);
    $__payload = json_encode(['exported_at' => date('c'), 'site' => (string) (isset($site['name']) ? $site['name'] : ''), 'disclaimer' => GeoAudit::DISCLAIMER, 'knowledge' => $__kb, 'diagnosis' => $__diag], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="geo-knowledge-' . date('Ymd') . '.json"');
    echo $__payload;
    exit;
}
// B3：全站 AI 收录体检报告导出（GET，只读实时生成，零写盘、零 AI 依赖）
if (isset($_GET['aihealth_export'])) {
    $__ahReport = (new Router($config))->aiHealth();
    $__ahJson = json_encode($__ahReport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="ai-index-health-' . date('Ymd') . '.json"');
    echo $__ahJson;
    exit;
}
// ---- SEO 检测端点（实时体检，零落盘）：index.php?seo_audit=1 ----
/**
 * 编辑页「SEO检测」面板的实时体检接口。
 * 入参：title / summary / body / tags / geo_keywords（均为当前表单值）
 * 出参：{ok, score, items[], keywords[]}；空值不报错、不阻断保存。
 */
if (isset($_GET['seo_audit'])) {
    Env::header('Content-Type', 'application/json; charset=utf-8');
    $meta = ['title' => trim((string) (isset($_POST['title']) ? $_POST['title'] : '')), 'summary' => trim((string) (isset($_POST['summary']) ? $_POST['summary'] : '')), 'tags' => array_values(array_filter(array_map('trim', explode(',', (string) (isset($_POST['tags']) ? $_POST['tags'] : ''))), 'strlen')), 'geo_keywords' => trim((string) (isset($_POST['geo_keywords']) ? $_POST['geo_keywords'] : '')), 'geo_service_area' => trim((string) (isset($_POST['geo_service_area']) ? $_POST['geo_service_area'] : ''))];
    $body = (string) (isset($_POST['body']) ? $_POST['body'] : '');
    $report = SeoAudit::audit($meta, $body, $site);
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- SEO AI 优化建议端点（仅返回建议，绝不写盘）：index.php?seo_ai=1 ----
if (isset($_GET['seo_ai'])) {
    Env::header('Content-Type', 'application/json; charset=utf-8');
    $client = AIClient::fromConfig($config);
    $res = SeoAdvisor::suggest($client, trim((string) (isset($_POST['title']) ? $_POST['title'] : '')), trim((string) (isset($_POST['summary']) ? $_POST['summary'] : '')));
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- 内链建议端点（扫描 / 一键插入 / 撤销）：index.php?internal_link=1 ----
/**
 * 内链自动关联：实时扫描正文关键词匹配站内其它页面，并支持一键插入链接。
 * 入参：file（当前内容文件）/ body（当前正文）/ mode（scan|insert|remove）
 *       insert 额外需要 target（目标内容文件）与 keyword（待包裹关键词）
 *       remove 额外需要 href（要撤销的链接地址）
 * 出参：{ok, suggestions[], inbound[], body, count, href}
 * 本端点只读文件 + 返回 JSON，绝不写盘；空值不报错、不阻断保存。
 */
if (isset($_GET['internal_link'])) {
    Env::header('Content-Type', 'application/json; charset=utf-8');
    $ilMode = (string) (isset($_POST['mode']) ? $_POST['mode'] : 'scan');
    $ilFile = (string) (isset($_POST['file']) ? $_POST['file'] : '');
    $ilBody = (string) (isset($_POST['body']) ? $_POST['body'] : '');
    $ilBase = rtrim((string) (isset($site['base_url']) ? $site['base_url'] : ''), '/');
    if ($ilMode === 'insert') {
        $ilTarget = (string) (isset($_POST['target']) ? $_POST['target'] : '');
        $ilKw = trim((string) (isset($_POST['keyword']) ? $_POST['keyword'] : ''));
        $ilPath = '';
        foreach ($index as $en) {
            if ((string) (isset($en['file']) ? $en['file'] : '') === $ilTarget) {
                $ilPath = InternalLink::pathFor($en);
                break;
            }
        }
        if ($ilPath === '' || $ilKw === '') {
            echo json_encode(['ok' => false, 'message' => '参数不完整：未找到目标页面或关键词为空'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $ilHref = $ilBase . '/' . $ilPath;
        $ilRes = InternalLink::insert($ilBody, $ilKw, $ilHref);
        echo json_encode(['ok' => true, 'body' => $ilRes['body'], 'count' => $ilRes['count'], 'mode' => $ilRes['mode'], 'href' => $ilHref], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($ilMode === 'remove') {
        $ilHref = trim((string) (isset($_POST['href']) ? $_POST['href'] : ''));
        $ilRes = InternalLink::unwrap($ilBody, $ilHref);
        echo json_encode(['ok' => true, 'body' => $ilRes['body'], 'count' => $ilRes['count']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    // B10：人工确认关联（写 relations.json；幂等去重；支持跨类型）
    if ($ilMode === 'confirm') {
        $ilTgt = trim((string) (isset($_POST['target']) ? $_POST['target'] : ''));
        $ilKw = trim((string) (isset($_POST['keyword']) ? $_POST['keyword'] : ''));
        if ($ilFile === '' || $ilTgt === '' || $ilTgt === $ilFile) {
            echo json_encode(['ok' => false, 'message' => '参数不完整：缺少来源或目标页面'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $ok = InternalLink::confirmRelation($ilFile, $ilTgt, $ilKw, $index);
        echo json_encode(['ok' => $ok, 'relations' => InternalLink::relationsFor($ilFile)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($ilMode === 'unconfirm') {
        $ilTgt = trim((string) (isset($_POST['target']) ? $_POST['target'] : ''));
        $ok = InternalLink::removeRelation($ilFile, $ilTgt);
        echo json_encode(['ok' => $ok, 'relations' => InternalLink::relationsFor($ilFile)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    // scan（默认）：关键词建议 + 反向内链 + 已确认关联
    $ilSug = InternalLink::suggestions($ilBody, $index, $ilFile);
    $ilIn = InternalLink::inbound($ilFile, $index);
    $ilRel = InternalLink::relationsFor($ilFile);
    echo json_encode(['ok' => true, 'suggestions' => $ilSug, 'inbound' => $ilIn, 'relations' => $ilRel], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- v2.1 P1 · AI 一键完善（仅返回建议，绝不写盘）：index.php?ai_assist=1 ----
/**
 * 内置固定 Prompt，输出固定结构 JSON；用户勾选的子集才回传前端。
 * AI 未启用 / 调用失败 / 返回非 JSON 都返回 ok:false + 明确原因，不影响手动编辑。
 */
if (isset($_GET['ai_assist'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $client = AIClient::fromConfig($config);
        if (!$client->available()) {
            throw new \RuntimeException('AI 不可用：本地没配密钥，当前授权也没有平台 AI 额度');
        }
        $co = isset($site['company']) ? $site['company'] : [];
        // 行业提示词偏好：行业画像与 AI 提示词来自 storage/config/ai_industries.json（Rules 统一读取）
        $industryKey = \Mini\Rules::validIndustry((string) (isset($site['ai_industry']) ? $site['ai_industry'] : 'general'));
        $pTitle = trim((string) (isset($_POST['title']) ? $_POST['title'] : ''));
        $pSummary = trim((string) (isset($_POST['summary']) ? $_POST['summary'] : ''));
        $pType = trim((string) (isset($_POST['page_type']) ? $_POST['page_type'] : 'page'));
        $excerpt = mb_substr(trim(($__cg56_3 = preg_replace('/\s+/u', ' ', strip_tags((string) (isset($_POST['excerpt']) ? $_POST['excerpt'] : '')))) !== null ? $__cg56_3 : ''), 0, 400);
        $wanted = [];
        foreach (['title', 'description', 'keywords', 'region_tag', 'alt_suggestions'] as $k) {
            if (isset($_POST['opt_' . $k])) {
                $wanted[] = $k;
            }
        }
        if (!$wanted) {
            throw new \RuntimeException('请至少勾选一项需要完善的内容');
        }
        $prompt = "角色：本地企业SEO内容编辑助手\n" . "行业：" . (string) (isset($co['industry']) ? $co['industry'] : '') . "\n" . "内容优化偏好（行业侧重）：" . \Mini\Rules::industryHint($industryKey) . "\n" . "公司：" . (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : '')) . "\n" . "服务区域：" . (string) (isset($co['service_area']) ? $co['service_area'] : '') . "\n" . "页面类型：" . $pType . "\n" . "当前标题：" . $pTitle . "\n" . "正文摘要：" . ($pSummary !== '' ? $pSummary : $excerpt) . "\n\n" . "任务：基于以上信息，为本地企业官网生成 SEO/GEO 优化建议。\n" . "只输出一个 JSON 对象，不要任何解释文字、不要 Markdown 代码块，结构如下：\n" . '{"title":["备选1","备选2","备选3"],"description":"80-150字","keywords":["词1","词2","词3"],"region_tag":"一句话本地定位","alt_suggestions":["图片1描述"]}' . "\n" . "要求：\n" . "- title 给 3 个备选，各 20-50 字，含核心业务词与服务地区\n" . "- description 80-150 字，价值主张+服务范围+召唤行动，自然不夸大\n" . "- keywords 3-5 个，业务词与地区词组合\n" . "- region_tag 一句话本地定位，例如「上海本地 · 江浙沪次日上门」\n" . "- alt_suggestions 2-3 条图片描述，基于页面主题与地区\n" . "- 备选标题、描述与关键词的侧重点必须遵循上述「内容优化偏好」，贴合该行业客户的真实决策关注点\n" . "- 简洁专业、不堆砌关键词、不确定则返回空字符串或空数组\n";
        $prompt .= \Mini\Rules::globalPrompt();
        $raw = $client->generate($prompt);
        // 容错：剥离 Markdown 围栏后截取首尾花括号（模型常带解释性前后缀）
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $s = strpos($raw, '{');
        $e2 = strrpos($raw, '}');
        if ($s !== false && $e2 !== false && $e2 > $s) {
            $raw = substr($raw, $s, $e2 - $s + 1);
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) {
            throw new \RuntimeException('AI 返回内容不是有效 JSON，请重试');
        }
        $titles = isset($d['title']) ? $d['title'] : [];
        if (is_string($titles)) {
            $titles = [$titles];
        }
        $kws = isset($d['keywords']) ? $d['keywords'] : [];
        if (is_string($kws)) {
            $kws = array_map('trim', explode(',', $kws));
        }
        $alts = isset($d['alt_suggestions']) ? $d['alt_suggestions'] : [];
        if (is_string($alts)) {
            $alts = [$alts];
        }
        $data = ['title' => array_values(array_slice(array_filter(is_array($titles) ? $titles : [], 'is_string'), 0, 3)), 'description' => mb_substr(trim((string) (isset($d['description']) ? $d['description'] : '')), 0, 300), 'keywords' => array_values(array_slice(array_filter(is_array($kws) ? $kws : [], 'is_string'), 0, 5)), 'region_tag' => mb_substr(trim((string) (isset($d['region_tag']) ? $d['region_tag'] : '')), 0, 120), 'alt_suggestions' => array_values(array_slice(array_filter(is_array($alts) ? $alts : [], 'is_string'), 0, 6))];
        foreach (array_keys($data) as $k) {
            if (!in_array($k, $wanted, true)) {
                $data[$k] = is_array($data[$k]) ? [] : '';
            }
        }
        $res = ['ok' => true, 'data' => $data, 'via' => 'ai'];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- B11(裁剪) · AI GEO 知识提取（只出草稿，人工确认后才入库）：index.php?ai_kb_extract=1 ----
/**
 * 从一篇已有内容提取结构化知识实体草稿，供知识库页人工核对后采纳。
 * 硬约束：①走 AIClient + Rules::globalPrompt；②类型限定 Knowledge 白名单；
 *        ③只写 temp/geo_kb_extract.json（草稿缓存），绝不直接写 knowledge.json；
 *        ④AI 未启用/失败/返回非法 JSON 均返回 ok:false + 明确原因，不写盘。
 * 入参 POST：file（内容文件相对路径，来自索引）。
 */
if (isset($_GET['ai_kb_extract'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $client = AIClient::fromConfig($config);
        if (!$client->available()) {
            throw new \RuntimeException('AI 不可用：本地没配密钥，当前授权也没有平台 AI 额度');
        }
        $file = trim((string) (isset($_POST['file']) ? $_POST['file'] : ''));
        $doc = $file !== '' ? MarkdownFrontmatter::parse(FileWriter::read('content', $file)) : null;
        $meta = isset($doc['meta']) ? $doc['meta'] : [];
        $body = isset($doc['body']) ? $doc['body'] : '';
        if (!$doc || trim((string) (isset($meta['title']) ? $meta['title'] : '')) === '' && trim($body) === '') {
            throw new \RuntimeException('未找到可提取的内容（文件不存在或正文为空）');
        }
        $title = trim((string) (isset($meta['title']) ? $meta['title'] : ''));
        $excerpt = mb_substr(trim(($__cg56_4 = preg_replace('/\s+/u', ' ', strip_tags($body))) !== null ? $__cg56_4 : ''), 0, 1200);
        $co = isset($site['company']) ? $site['company'] : [];
        $industryKey = \Mini\Rules::validIndustry((string) (isset($site['ai_industry']) ? $site['ai_industry'] : 'general'));
        $types = Knowledge::types();
        $prompt = "角色：企业 GEO 结构化知识抽取助手\n" . "公司：" . (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : '')) . "\n" . "行业：" . (string) (isset($co['industry']) ? $co['industry'] : '') . "\n" . "内容优化偏好：" . \Mini\Rules::industryHint($industryKey) . "\n" . "来源页面标题：" . $title . "\n" . "来源页面正文摘要：" . $excerpt . "\n\n" . "任务：从上述内容中抽取可作为企业 GEO 结构化事实的实体草稿。\n" . "只输出一个 JSON 对象，不要解释文字、不要 Markdown 代码块，结构如下：\n" . '{"entities":[{"type":"产品","name":"实体名称","fields":{"字段名":"字段值"}}]}' . "\n" . "规则：\n" . "- type 只能是以下之一：" . implode(' / ', $types) . "\n" . "- 只抽取内容中明确出现、可核实的事实；不确定或正文没有的不要编造\n" . "- fields 为 1-5 个「字段名:字段值」的短字段，值不超过 120 字\n" . "- 最多抽取 6 条实体；没有可抽取的返回 {\"entities\":[]}\n" . "- 简洁专业、不夸大、不使用广告法绝对化用语\n";
        $prompt .= \Mini\Rules::globalPrompt();
        $raw = $client->generate($prompt);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $s = strpos($raw, '{');
        $e2 = strrpos($raw, '}');
        if ($s !== false && $e2 !== false && $e2 > $s) {
            $raw = substr($raw, $s, $e2 - $s + 1);
        }
        $d = json_decode($raw, true);
        if (!is_array($d) || !isset($d['entities']) || !is_array($d['entities'])) {
            throw new \RuntimeException('AI 返回内容不是有效 JSON（缺 entities），请重试');
        }
        // 类型名归一化：中文 label → 类型 key；白名单过滤；字段逐项清洗
        $labelMap = [];
        foreach ($types as $tp) {
            $labelMap[$tp] = $tp;
            $labelMap[(string) (($__cg56_5 = Knowledge::typeMeta($tp)) !== null && isset($__cg56_5['label']) ? $__cg56_5['label'] : '')] = $tp;
        }
        $entities = [];
        foreach ($d['entities'] as $en) {
            if (!is_array($en)) {
                continue;
            }
            $rawType = trim((string) (isset($en['type']) ? $en['type'] : ''));
            $tp = isset($labelMap[$rawType]) ? $labelMap[$rawType] : '';
            if (!in_array($tp, $types, true)) {
                continue;
            }
            $name = mb_substr(trim((string) (isset($en['name']) ? $en['name'] : '')), 0, 80);
            if ($name === '') {
                continue;
            }
            $fields = [];
            foreach ((array) (isset($en['fields']) ? $en['fields'] : []) as $fk => $fv) {
                $k = mb_substr(trim((string) $fk), 0, 30);
                $v = mb_substr(trim((string) (is_scalar($fv) ? $fv : '')), 0, 120);
                if ($k !== '' && $v !== '') {
                    $fields[$k] = $v;
                }
            }
            $entities[] = ['type' => $tp, 'name' => $name, 'fields' => $fields];
            if (count($entities) >= 6) {
                break;
            }
        }
        // 草稿缓存（仅 temp；人工采纳前不进知识库）
        $draft = ['generated_at' => date('Y-m-d H:i:s'), 'source_file' => $file, 'source_title' => $title, 'count' => count($entities), 'entities' => $entities];
        FileWriter::writeJson('temp', 'geo_kb_extract.json', $draft);
        $res = ['ok' => true, 'draft' => $draft, 'via' => 'ai'];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- AI SEO 自动修复（问题清单就地修复：单条/批量，只写 temp，人工采纳才写内容）：index.php?ai_seo_fix=1&idxs=0,2 ----
/**
 * 从全站 SEO 问题清单按指定 idx（逗号分隔）筛内容类问题，按文件聚合，调 AI 生成修复建议草稿。
 * 草稿按 issue_key(file|category) 与问题行一一对应，就地展示；合并写入，避免覆盖已生成条目。
 * 硬约束：①走 AIClient + Rules::globalPrompt；②只写 temp/seo_ai_fix.json；
 *        ③AI 关闭/失败/非法返回均返回 ok:false，不改任何内容文件；④人工采纳后才写回。
 */
if (isset($_GET['ai_seo_fix'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $client = AIClient::fromConfig($config);
        if (!$client->available()) {
            throw new \RuntimeException('AI 不可用：本地没配密钥，当前授权也没有平台 AI 额度');
        }
        $issues = seoLoadIssues();
        if ((int) (isset($issues['total']) ? $issues['total'] : 0) < 1) {
            throw new \RuntimeException('暂无体检问题。请先点击「一键全站体检」再生成修复建议。');
        }
        // 内容类可修复类别 → 对应写回字段；结构类（H1/图片Alt/重复Slug）不在此列
        $fixable = ['标题' => 'title', '重复标题' => 'title', 'Meta描述' => 'summary', '重复描述' => 'summary', '关键词密度' => 'body', '正文过短' => 'body'];
        // 指定问题下标（逗号分隔）；未指定则退回全部可修复项（兼容旧调用）
        $want = [];
        if (isset($_GET['idxs']) && trim((string) $_GET['idxs']) !== '') {
            foreach (explode(',', (string) $_GET['idxs']) as $n) {
                $n = trim($n);
                if ($n !== '' && ctype_digit($n)) {
                    $want[(int) $n] = true;
                }
            }
            if (!$want) {
                throw new \RuntimeException('未选择要修复的问题。');
            }
        }
        // 按文件聚合；同一文件同一字段只生成一条，记录对应的问题标识与原因
        $byFile = [];
        foreach (isset($issues['issues']) ? $issues['issues'] : [] as $i => $is) {
            if ($want && !isset($want[$i])) {
                continue;
            }
            $cat = trim((string) (isset($is['category']) ? $is['category'] : ''));
            $file = trim((string) (isset($is['file']) ? $is['file'] : ''));
            if ($file === '' || !isset($fixable[$cat])) {
                continue;
            }
            $field = $fixable[$cat];
            if (isset($byFile[$file]['fields'][$field])) {
                continue;
            }
            $byFile[$file]['fields'][$field] = ['category' => $cat, 'key' => $file . '|' . $cat, 'reason' => (string) (isset($is['reason']) ? $is['reason'] : '')];
            $byFile[$file]['problems'][] = $cat . '：' . (string) (isset($is['reason']) ? $is['reason'] : '');
        }
        if (!$byFile) {
            throw new \RuntimeException('所选问题均为结构类（H1/图片Alt/Slug 等），无需 AI 文案修复。');
        }
        $co = isset($site['company']) ? $site['company'] : [];
        $companyName = (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : ''));
        $draftItems = [];
        foreach ($byFile as $file => $info) {
            if (!FileWriter::exists('content', $file)) {
                continue;
            }
            $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
            $meta = isset($doc['meta']) ? $doc['meta'] : [];
            $body = (string) (isset($doc['body']) ? $doc['body'] : '');
            $title = trim((string) (isset($meta['title']) ? $meta['title'] : ''));
            $summary = trim((string) (isset($meta['summary']) ? $meta['summary'] : ''));
            $excerpt = mb_substr(trim(($__cg56_6 = preg_replace('/\s+/u', ' ', strip_tags($body))) !== null ? $__cg56_6 : ''), 0, 1800);
            $problems = implode("\n", $info['problems']);
            $prompt = "角色：企业网站 SEO 编辑助手\n" . "公司：" . $companyName . "\n" . "页面路径：" . $file . "\n" . "当前标题：" . $title . "\n" . "当前Meta描述：" . $summary . "\n" . "当前正文摘要：" . $excerpt . "\n\n" . "体检发现的问题：\n" . $problems . "\n\n" . "任务：针对上述问题给出修复建议，只输出一个 JSON 对象，不要解释文字、不要 Markdown 代码块：\n" . '{"title":"修复后标题","summary":"修复后描述","body":"修复后完整正文"}' . "\n" . "规则：\n" . "- 只输出需要修复的字段；不需要修复的字段不要输出\n" . "- title：20-60 字符，含页面核心关键词\n" . "- summary：60-160 字符，含核心关键词与召唤行动语\n" . "- body：仅在「关键词密度」或「正文过短」问题时输出；必须完整保留原文全部内容，再自然融入关键词或补充细节（不少于300字），严禁删减原文\n" . "- 使用简体中文，专业客观，严禁广告法绝对化用语（最大/第一/唯一/100%/最佳等）\n";
            $prompt .= \Mini\Rules::globalPrompt();
            $raw = $client->generate($prompt);
            if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
                $raw = trim($m[1]);
            }
            $s = strpos($raw, '{');
            $e2 = strrpos($raw, '}');
            if ($s !== false && $e2 !== false && $e2 > $s) {
                $raw = substr($raw, $s, $e2 - $s + 1);
            }
            $fix = json_decode($raw, true);
            if (!is_array($fix)) {
                continue;
            }
            // 单文件解析失败跳过，不影响其它文件
            foreach ($info['fields'] as $field => $q) {
                $newVal = trim((string) (isset($fix[$field]) ? $fix[$field] : ''));
                if ($newVal === '') {
                    continue;
                }
                $oldVal = $field === 'body' ? $body : trim((string) (isset($meta[$field]) ? $meta[$field] : ''));
                // body 防删减：新正文不得短于原文 90%
                if ($field === 'body' && $body !== '' && mb_strlen($newVal) < mb_strlen($body) * 0.9) {
                    continue;
                }
                $draftItems[] = ['issue_key' => $q['key'], 'file' => $file, 'field' => $field, 'category' => $q['category'], 'reason' => $q['reason'], 'old' => mb_substr($oldVal, 0, 500), 'new' => $newVal, 'status' => 'pending'];
            }
        }
        if (!$draftItems) {
            throw new \RuntimeException('AI 未返回可用的修复建议，请重试或检查 AI 配置。');
        }
        // 合并写入：按 issue_key 去重（新覆盖旧），保留此前生成的其它条目状态
        $merged = [];
        $oldDraft = json_decode(FileWriter::read('temp', 'seo_ai_fix.json'), true);
        foreach (isset($oldDraft['items']) ? $oldDraft['items'] : [] as $it) {
            $k = (string) (isset($it['issue_key']) ? $it['issue_key'] : (isset($it['file']) ? $it['file'] : '') . '|' . (isset($it['category']) ? $it['category'] : ''));
            if ($k !== '') {
                $merged[$k] = $it;
            }
        }
        foreach ($draftItems as $it) {
            $merged[$it['issue_key']] = $it;
        }
        $draft = ['generated_at' => date('Y-m-d H:i:s'), 'count' => count($merged), 'items' => array_values($merged)];
        FileWriter::writeJson('temp', 'seo_ai_fix.json', $draft);
        $res = ['ok' => true, 'added' => count($draftItems), 'draft' => $draft, 'via' => 'ai'];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- AI 收录体检 · 内容类问题自动修复（只写 temp草稿，人工采纳才写内容）：index.php?aihealth_fix=1 ----
/**
 * 从 AI 收录体检的内容一致性问题里，只对真实文案类问题（薄弱页面/重复标题/相似摘要）生成修复建议。
 * A 可访问性 / B 技术问题 / D 覆盖率是系统与代码层检查，AI 改文案无效，不在此列。
 * 硬约束：①走 AIClient + Rules::globalPrompt；②只写 temp/aihealth_fix.json；
 *        ③AI 关闭/失败/非法返回均返回 ok:false，不改任何内容文件；④人工采纳后才写回。
 */
if (isset($_GET['aihealth_fix'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $client = AIClient::fromConfig($config);
        if (!$client->available()) {
            throw new \RuntimeException('AI 不可用：本地没配密钥，当前授权也没有平台 AI 额度');
        }
        $report = (new Router($config))->aiHealth();
        // 仅内容一致性段；只处理可用文案修复的三类
        $fixable = ['薄弱页面' => 'body', '重复标题' => 'title', '相似摘要' => 'summary'];
        $consistency = [];
        foreach (isset($report['sections']) ? $report['sections'] : [] as $sec) {
            if ((isset($sec['label']) ? $sec['label'] : '') === '内容一致性') {
                $consistency = (array) (isset($sec['items']) ? $sec['items'] : []);
                break;
            }
        }
        if (!$consistency) {
            throw new \RuntimeException('体检未发现内容类问题，无需 AI 修复。');
        }
        // 体检 issue 的 detail 里带「页面：标题A、标题B」，需按标题/路径反查 Cache::index() 得到真实文件。
        // 与 B3 health() 的 pages 口径一致；反查不到则跳过，绝不猜测。
        $idx = Cache::index();
        $byTitle = [];
        $bySlug = [];
        $byFile = [];
        foreach ($idx as $ent) {
            $f = (string) (isset($ent['file']) ? $ent['file'] : '');
            if ($f === '') {
                continue;
            }
            $byFile[$f] = true;
            $t = trim((string) (isset($ent['title']) ? $ent['title'] : ''));
            if ($t !== '' && !isset($byTitle[$t])) {
                $byTitle[$t] = $f;
            }
            $sl = trim((string) (isset($ent['slug']) ? $ent['slug'] : ''));
            if ($sl !== '' && !isset($bySlug[$sl])) {
                $bySlug[$sl] = $f;
            }
        }
        $resolveFile = static function ($name) use ($byTitle, $bySlug, $byFile) {
            $name = trim($name);
            if ($name === '') {
                return '';
            }
            if (isset($byFile[$name])) {
                return $name;
            }
            if (isset($byTitle[$name])) {
                return $byTitle[$name];
            }
            if (isset($bySlug[$name])) {
                return $bySlug[$name];
            }
            // 兼容带路径标识：articles/xxx、slug 末段
            if (isset($byFile[$name])) {
                return $name;
            }
            if (preg_match('#/([^/]+)$#', $name, $m) && isset($bySlug[$m[1]])) {
                return $bySlug[$m[1]];
            }
            return '';
        };
        $co = isset($site['company']) ? $site['company'] : [];
        $companyName = (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : ''));
        $draftItems = [];
        foreach ($consistency as $it) {
            $label = trim((string) (isset($it['label']) ? $it['label'] : ''));
            if (!isset($fixable[$label])) {
                continue;
            }
            // 技术项/实体冲突/同产品多URL 跳过
            $field = $fixable[$label];
            $detail = (string) (isset($it['detail']) ? $it['detail'] : '');
            $reason = $detail;
            $pages = [];
            if (preg_match('/页面：(.+)$/u', $detail, $pm)) {
                $reason = trim(mb_substr($detail, 0, mb_strpos($detail, '｜页面：') ? mb_strpos($detail, '｜页面：') : mb_strlen($detail)));
                foreach (explode('、', $pm[1]) as $p) {
                    $pages[] = trim($p);
                }
            }
            // 薄弱页面取第一页；重复标题/相似摘要取第二页（保留第一页作为对照，改后者）
            $targetName = $pages ? $field === 'body' ? $pages[0] : end($pages) : '';
            $file = $resolveFile((string) $targetName);
            if ($file === '' || !FileWriter::exists('content', $file)) {
                continue;
            }
            $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
            $meta = isset($doc['meta']) ? $doc['meta'] : [];
            $body = (string) (isset($doc['body']) ? $doc['body'] : '');
            $title = trim((string) (isset($meta['title']) ? $meta['title'] : ''));
            $summary = trim((string) (isset($meta['summary']) ? $meta['summary'] : ''));
            $excerpt = mb_substr(trim(($__cg56_7 = preg_replace('/\s+/u', ' ', strip_tags($body))) !== null ? $__cg56_7 : ''), 0, 1200);
            $prompt = "角色：企业网站 AI 收录内容编辑助手\n" . "公司：" . $companyName . "\n" . "页面文件：" . $file . "\n" . "当前标题：" . $title . "\n" . "当前摘要：" . $summary . "\n" . "当前正文摘要：" . $excerpt . "\n\n" . "体检发现的问题：" . $label . "——" . $reason . "\n" . "建议方向：" . (string) (isset($it['suggest']) ? $it['suggest'] : '') . "\n\n" . "任务：针对上述问题给出修复建议，只输出一个 JSON 对象，不要解释文字、不要 Markdown 代码块：\n" . '{"' . $field . '":"修复后的' . ($field === 'body' ? '完整正文' : ($field === 'title' ? '标题' : '摘要')) . '"}' . "\n" . "规则：\n" . "- 只输出需要修复的字段；\n" . ($field === 'title' ? "- title：20-60 字符，紧扣本页主题，与站内其它页面差异化，简洁可引用\n" : ($field === 'summary' ? "- summary：60-160 字符，概括本页核心结论与适用场景，开头不要复用其它页面\n" : "- body：必须完整保留原文全部实质内容，在此基础上补充用途/特点/参数/适用场景等可引用细节，总字数不少于原文且不低于 300 字，严禁删减原文\n")) . "- 使用简体中文，专业客观，严禁广告法绝对化用语（最大/第一/唯一/100%/最佳等）\n";
            $prompt .= \Mini\Rules::globalPrompt();
            $raw = $client->generate($prompt);
            if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
                $raw = trim($m[1]);
            }
            $st = strpos($raw, '{');
            $en = strrpos($raw, '}');
            if ($st !== false && $en !== false && $en > $st) {
                $raw = substr($raw, $st, $en - $st + 1);
            }
            $fix = json_decode($raw, true);
            if (!is_array($fix)) {
                continue;
            }
            $newVal = trim((string) (isset($fix[$field]) ? $fix[$field] : ''));
            if ($newVal === '') {
                continue;
            }
            $oldVal = $field === 'body' ? $body : trim((string) (isset($meta[$field]) ? $meta[$field] : ''));
            // body 防删减：新正文不得短于原文 90%
            if ($field === 'body' && $body !== '' && mb_strlen($newVal) < mb_strlen($body) * 0.9) {
                continue;
            }
            $draftItems[] = ['issue_key' => $label . '|' . $file . '|' . $field, 'file' => $file, 'field' => $field, 'category' => $label, 'reason' => $reason, 'old' => mb_substr($oldVal, 0, 500), 'new' => $newVal, 'status' => 'pending'];
        }
        if (!$draftItems) {
            throw new \RuntimeException('未找到可定位到内容文件的问题，或 AI 未返回可用建议。技术问题需人工检查代码与配置。');
        }
        // 合并写入：按 issue_key 去重（新覆盖旧），保留此前生成的其它条目状态
        $merged = [];
        $oldDraft = json_decode(FileWriter::read('temp', 'aihealth_fix.json'), true);
        foreach (isset($oldDraft['items']) ? $oldDraft['items'] : [] as $it) {
            $k = (string) (isset($it['issue_key']) ? $it['issue_key'] : '');
            if ($k !== '') {
                $merged[$k] = $it;
            }
        }
        foreach ($draftItems as $it) {
            $merged[$it['issue_key']] = $it;
        }
        $draft = ['generated_at' => date('Y-m-d H:i:s'), 'count' => count($merged), 'items' => array_values($merged)];
        FileWriter::writeJson('temp', 'aihealth_fix.json', $draft);
        $res = ['ok' => true, 'added' => count($draftItems), 'draft' => $draft, 'via' => 'ai'];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- 发布前检查 · GEO 服务地区 AI 补全（仅返回建议，绝不写盘）：index.php?ai_area=1 ----
/**
 * 检查弹窗里「GEO 服务地区未设置」的 AI 入口。
 * 只上传页面标题、Meta 描述与最多 400 字正文摘要；返回地区串由前端回填表单，仍需用户确认保存。
 */
if (isset($_GET['ai_area'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $client = AIClient::fromConfig($config);
        if (!$client->available()) {
            throw new \RuntimeException('AI 不可用：本地没配密钥，当前授权也没有平台 AI 额度');
        }
        $co = isset($site['company']) ? $site['company'] : [];
        $pTitle = trim((string) (isset($_POST['title']) ? $_POST['title'] : ''));
        $pSummary = trim((string) (isset($_POST['summary']) ? $_POST['summary'] : ''));
        $excerpt = mb_substr(trim(($__cg56_8 = preg_replace('/\s+/u', ' ', strip_tags((string) (isset($_POST['excerpt']) ? $_POST['excerpt'] : '')))) !== null ? $__cg56_8 : ''), 0, 400);
        $baseArea = trim((string) (isset($co['service_area']) ? $co['service_area'] : ''));
        $prompt = "角色：本地企业站 GEO（生成式引擎优化）编辑助手\n" . "公司：" . (string) (isset($co['name']) ? $co['name'] : (isset($site['name']) ? $site['name'] : '')) . "\n" . "公司所在地：" . (string) (isset($co['address']) ? $co['address'] : '') . "\n" . "已知服务区域：" . ($baseArea !== '' ? $baseArea : '未填写') . "\n" . "页面标题：" . $pTitle . "\n" . "正文摘要：" . ($pSummary !== '' ? $pSummary : $excerpt) . "\n\n" . "任务：推断该页面面向的服务地区，用于 GEO 服务范围标注。\n" . "只输出一个 JSON 对象，不要解释文字、不要 Markdown 代码块：{\"area\":\"地区1,地区2\"}\n" . "要求：\n" . "- area 为中文地区名，英文逗号分隔 2-4 个，优先具体到省、市；若业务覆盖全国可含「全国」\n" . "- 优先依据已知服务区域与公司所在地，其次依据标题与摘要，不要凭空编造省份\n" . "- 信息不足时返回空字符串\n";
        $prompt .= \Mini\Rules::globalPrompt();
        $raw = $client->generate($prompt);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $s = strpos($raw, '{');
        $e2 = strrpos($raw, '}');
        if ($s !== false && $e2 !== false && $e2 > $s) {
            $raw = substr($raw, $s, $e2 - $s + 1);
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) {
            throw new \RuntimeException('AI 返回内容不是有效 JSON，请重试');
        }
        $area = mb_substr(trim((string) (isset($d['area']) ? $d['area'] : '')), 0, 120);
        if ($area === '') {
            throw new \RuntimeException('AI 未能推断服务地区，请手动填写');
        }
        $res = ['ok' => true, 'data' => ['area' => $area], 'via' => 'ai'];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- v2.1 P1 · 图片 Alt 建议（AI 优先，规则兜底）：index.php?ai_alt=1 ----
if (isset($_GET['ai_alt'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $pageTitle = trim((string) (isset($_POST['title']) ? $_POST['title'] : '')) ? trim((string) (isset($_POST['title']) ? $_POST['title'] : '')) : '页面配图';
        $rawItems = json_decode((string) (isset($_POST['items']) ? $_POST['items'] : '[]'), true);
        if (!is_array($rawItems)) {
            $rawItems = [];
        }
        $items = array_slice($rawItems, 0, 30);
        if (!$items) {
            throw new \RuntimeException('没有需要补全的图片');
        }
        $area = trim((string) (isset($_POST['area']) ? $_POST['area'] : ''));
        $alts = [];
        $via = 'rule';
        $client = AIClient::fromConfig($config);
        if ($client->available()) {
            $lines = [];
            foreach ($items as $i => $it) {
                $cur = is_array($it) ? (string) (isset($it['alt']) ? $it['alt'] : '') : '';
                $lines[] = $i + 1 . '. 第' . ($i + 1) . '张' . ($cur !== '' ? '，现有描述：' . $cur : '，暂无描述');
            }
            $prompt = "角色：企业网站图片无障碍编辑。\n页面主题：" . $pageTitle . "\n服务地区：" . $area . "\n" . "为下面每张图片生成简洁的中文 Alt 描述（15-40字，含页面主题或应用场景，不堆砌关键词）。\n" . implode("\n", $lines) . "\n" . "只输出 JSON 对象：{\"alts\":[\"第1张描述\",\"第2张描述\"]}，数量与上面一致，不要解释文字。\n";
            $prompt .= \Mini\Rules::globalPrompt();
            $raw = $client->generate($prompt);
            if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
                $raw = trim($m[1]);
            }
            $s = strpos($raw, '{');
            $e2 = strrpos($raw, '}');
            if ($s !== false && $e2 !== false && $e2 > $s) {
                $raw = substr($raw, $s, $e2 - $s + 1);
            }
            $d = json_decode($raw, true);
            if (is_array($d) && is_array(isset($d['alts']) ? $d['alts'] : null)) {
                foreach ($d['alts'] as $a) {
                    $alts[] = mb_substr(trim((string) $a), 0, 120);
                }
                $via = 'ai';
            }
        }
        // 规则兜底：AI 关闭 / 失败 / 条数不足时，离线也能产出可用 Alt
        for ($i = 0, $n = count($items); $i < $n; $i++) {
            if (!isset($alts[$i]) || trim((string) $alts[$i]) === '') {
                $alts[$i] = $pageTitle . ' — ' . ($area !== '' ? $area . ' · ' : '') . '第' . ($i + 1) . '张';
            }
        }
        $res = ['ok' => true, 'data' => ['alts' => array_slice($alts, 0, count($items))], 'via' => $via];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- 发布前检查 · 正文规范化（AI 优先，规则兜底）：index.php?ai_fixbody=1 ----
/**
 * 检测与修复均由 storage/config/rules.json 驱动：
 * - 检测 = Rules::bodyViolations()（forbidden_patterns 来自规则）；
 * - AI 提示词 = Rules::bodyFormatPrompt() + Rules::globalPrompt()（正文规范来自规则）；
 * - AI 未启用 / 失败 = Rules::normalizeBody() 纯格式规则兜底。
 * 只返回规范化后的 HTML，绝不写盘；前端回填编辑器后仍需用户确认保存。
 */
if (isset($_GET['ai_fixbody'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $body = (string) (isset($_POST['body']) ? $_POST['body'] : '');
        if (trim($body) === '') {
            throw new \RuntimeException('正文为空，无需规范化');
        }
        $hits = \Mini\Rules::bodyViolations($body);
        if (!$hits) {
            $res = ['ok' => true, 'data' => ['html' => $body, 'mode' => 'none', 'hits' => 0], 'via' => 'rule'];
        } else {
            $html = '';
            $via = 'rule';
            $client = AIClient::fromConfig($config);
            if ($client->available()) {
                $prompt = "角色：企业官网内容编辑。任务：把下面的页面正文按系统规则规范化为 HTML 片段。\n" . "要求：保留全部原有信息与语义，只修正排版格式；不新增、不删改事实内容；不输出 h1。\n\n" . \Mini\Rules::bodyFormatPrompt() . "\n\n待规范化正文：\n" . mb_substr($body, 0, 12000);
                $prompt .= \Mini\Rules::globalPrompt();
                $raw = trim((string) $client->generate($prompt));
                if (preg_match('/```(?:html)?\s*([\s\S]*?)```/u', $raw, $m)) {
                    $raw = trim($m[1]);
                }
                $raw = ($__cg56_9 = preg_replace('/^\s*(?:<!DOCTYPE[^>]*>|<html[^>]*>|<head[\s\S]*?<\/head>|<body[^>]*>|<\/body>|<\/html>)\s*/iu', '', $raw)) !== null ? $__cg56_9 : $raw;
                if ($raw !== '' && \Mini\Rules::bodyViolations($raw) === []) {
                    $html = $raw;
                    $via = 'ai';
                }
            }
            if ($html === '') {
                $html = \Mini\Rules::normalizeBody($body);
            }
            $res = ['ok' => true, 'data' => ['html' => $html, 'mode' => $via, 'hits' => count($hits)], 'via' => $via];
        }
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- 发布前检查 · 广告法合规改写（AI 优先，规则兜底）：index.php?ai_adlaw=1 ----
/**
 * 禁词表、正则、替换词、合规细则全部来自 rules.json 的 compliance 段。
 * 只返回改写后的标题/摘要/正文，绝不写盘；AI 结果仍含高风险词时自动降级到规则兜底。
 */
if (isset($_GET['ai_adlaw'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $title = (string) (isset($_POST['title']) ? $_POST['title'] : '');
        $summary = (string) (isset($_POST['summary']) ? $_POST['summary'] : '');
        $body = (string) (isset($_POST['body']) ? $_POST['body'] : '');
        $probe = $title . "\n" . $summary . "\n" . strip_tags($body);
        $hits = \Mini\Rules::complianceViolations($probe);
        if (!$hits) {
            $res = ['ok' => true, 'data' => ['title' => $title, 'summary' => $summary, 'html' => $body, 'mode' => 'none', 'hits' => 0, 'words' => []], 'via' => 'rule'];
        } else {
            $via = 'rule';
            $nt = $title;
            $ns = $summary;
            $nb = $body;
            $client = AIClient::fromConfig($config);
            if ($client->available()) {
                $prompt = "角色：企业官网内容合规编辑。任务：把标题、摘要、正文改写为符合《广告法》的表述。\n" . "要求：保留全部事实信息与语义，只替换违规或无法证实的表述；正文保持原有 HTML 结构，不新增内容。\n" . \Mini\Rules::compliancePrompt() . "\n【检测到的高风险词】" . implode('、', array_slice($hits, 0, 30)) . "\n" . "\n只输出一个 JSON 对象，不要解释、不要 Markdown 代码块：{\"title\":\"...\",\"summary\":\"...\",\"body\":\"...\"}\n" . "\n【标题】" . mb_substr($title, 0, 200) . "\n【摘要】" . mb_substr($summary, 0, 400) . "\n【正文 HTML】" . mb_substr($body, 0, 12000);
                $prompt .= \Mini\Rules::globalPrompt();
                $raw = trim((string) $client->generate($prompt));
                if (preg_match('/```(?:json)?\s*([\s\S]*?)```/u', $raw, $m)) {
                    $raw = trim($m[1]);
                }
                $st = strpos($raw, '{');
                $en = strrpos($raw, '}');
                if ($st !== false && $en !== false && $en > $st) {
                    $raw = substr($raw, $st, $en - $st + 1);
                }
                $d = json_decode($raw, true);
                if (is_array($d)) {
                    $ct = (string) (isset($d['title']) ? $d['title'] : $title);
                    $cs = (string) (isset($d['summary']) ? $d['summary'] : $summary);
                    $cb = (string) (isset($d['body']) ? $d['body'] : '');
                    if ($cb !== '' && \Mini\Rules::complianceViolations($ct . "\n" . $cs . "\n" . strip_tags($cb)) === []) {
                        $nt = $ct;
                        $ns = $cs;
                        $nb = $cb;
                        $via = 'ai';
                    }
                }
            }
            if ($via === 'rule') {
                $nt = \Mini\Rules::complianceFix($title);
                $ns = \Mini\Rules::complianceFix($summary);
                $nb = \Mini\Rules::complianceFix($body);
            }
            $res = ['ok' => true, 'data' => ['title' => $nt, 'summary' => $ns, 'html' => $nb, 'mode' => $via, 'hits' => count($hits), 'words' => array_slice($hits, 0, 10)], 'via' => $via];
        }
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- 按标题重新生成 slug（规则优先，中文标题走 AI）：index.php?ai_slug=1 ----
/**
 * ASCII 标题直接按 Rules::slugFromTitle 规范化（离线可用）；中文标题由 AI 依据
 * storage/config/slug_rules.json 的提示词生成英文 slug。只返回 slug，绝不写盘。
 */
if (isset($_GET['ai_slug'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $title = trim((string) (isset($_POST['title']) ? $_POST['title'] : ''));
        $type = trim((string) (isset($_POST['type']) ? $_POST['type'] : ''));
        $res = ['ok' => false, 'error' => '请先填写标题'];
        if ($title !== '') {
            $rule = \Mini\Rules::slugFromTitle($title);
            if ($rule !== '') {
                $res = ['ok' => true, 'data' => ['slug' => $rule], 'via' => 'rule'];
            } else {
                $client = AIClient::fromConfig($config);
                if (!$client->available()) {
                    $res = ['ok' => false, 'error' => \Mini\Rules::slugFallbackMessage()];
                } else {
                    $raw = trim((string) $client->generate(\Mini\Rules::slugPrompt($title, $type)));
                    $cand = '';
                    if (preg_match('/[a-z0-9][a-z0-9-]{2,59}/i', $raw, $m)) {
                        $cand = \Mini\Rules::slugFromTitle($m[0]);
                    }
                    $res = $cand !== '' ? ['ok' => true, 'data' => ['slug' => $cand], 'via' => 'ai'] : ['ok' => false, 'error' => 'AI 未返回可用的 slug，请手动填写'];
                }
            }
        }
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- v2.1 P1 · 自定义内容模板（storage/config/templates.json）：index.php?tpl=1 ----
/** 只保存结构（HTML），不落任何敏感信息；写盘仅发生在用户显式「保存模板」时。 */
if (isset($_GET['tpl'])) {
    ob_start();
    Env::header('Content-Type', 'application/json; charset=utf-8');
    try {
        $rel = 'templates.json';
        $data = \Mini\FileWriter::exists('config', $rel) ? json_decode(\Mini\FileWriter::read('config', $rel), true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        if (!isset($data['custom']) || !is_array($data['custom'])) {
            $data['custom'] = [];
        }
        $mode = (string) (isset($_POST['mode']) ? $_POST['mode'] : 'list');
        if ($mode === 'save') {
            $name = mb_substr(trim((string) (isset($_POST['name']) ? $_POST['name'] : '')), 0, 40);
            $html = trim((string) (isset($_POST['html']) ? $_POST['html'] : ''));
            if ($name === '') {
                throw new \RuntimeException('请填写模板名称');
            }
            if ($html === '' || strlen($html) > 60000) {
                throw new \RuntimeException('模板内容为空或过长');
            }
            $found = false;
            foreach ($data['custom'] as &$t) {
                if (is_array($t) && (isset($t['name']) ? $t['name'] : '') === $name) {
                    $t['html'] = $html;
                    $t['updated'] = date('Y-m-d H:i');
                    $found = true;
                    break;
                }
            }
            unset($t);
            if (!$found) {
                if (count($data['custom']) >= 30) {
                    throw new \RuntimeException('自定义模板最多 30 个');
                }
                $data['custom'][] = ['name' => $name, 'html' => $html, 'updated' => date('Y-m-d H:i')];
            }
            \Mini\FileWriter::writeJson('config', $rel, $data);
        } elseif ($mode === 'delete') {
            $name = trim((string) (isset($_POST['name']) ? $_POST['name'] : ''));
            $data['custom'] = array_values(array_filter($data['custom'], function ($t) use ($name) {
                return is_array($t) && (isset($t['name']) ? $t['name'] : '') !== $name;
            }));
            \Mini\FileWriter::writeJson('config', $rel, $data);
        }
        $res = ['ok' => true, 'templates' => array_values($data['custom'])];
    } catch (\Exception $ex) {
        $res = ['ok' => false, 'error' => $ex->getMessage()];
    }
    ob_end_clean();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
// ---- POST 动作分发 ----
if (Env::requestMethod() === 'POST') {
    $do = (string) (isset($_POST['do']) ? $_POST['do'] : '');
    // ---- 功能门禁：受限动作需商业授权，映射表见 Mini\License\FeatureGate（仅此一处钩子） ----
    \Mini\License\FeatureGate::enforce($do, new LicenseManager());
    switch ($do) {
        // ===== 商业授权：客户端激活 / 同步 / 状态 / 解绑 =====
        case 'license_request':
            $__lm = new LicenseManager();
            $__lr = $__lm->requestActivation((string) (isset($_POST['license_key']) ? $_POST['license_key'] : ''));
            go('index.php?a=license&' . (!empty($__lr['ok']) ? 'ok=license_requested' : 'err=' . urlencode((string) (isset($__lr['code']) ? $__lr['code'] : 'license_bad'))));
        case 'license_confirm':
            $__lm = new LicenseManager();
            $__lr = $__lm->confirmActivation();
            go('index.php?a=license&' . (!empty($__lr['ok']) ? 'ok=license_activated' : 'err=' . urlencode((string) (isset($__lr['code']) ? $__lr['code'] : 'license_bad'))));
        case 'license_sync':
            $__lm = new LicenseManager();
            $__lr = $__lm->sync();
            go('index.php?a=license&' . (!empty($__lr['ok']) ? 'ok=license_synced' : 'err=' . urlencode((string) (isset($__lr['code']) ? $__lr['code'] : 'license_bad'))));
        case 'license_status':
            $__lm = new LicenseManager();
            $__lr = $__lm->onlineStatus();
            go('index.php?a=license&' . (!empty($__lr['ok']) ? 'ok=license_verified' : 'err=' . urlencode((string) (isset($__lr['code']) ? $__lr['code'] : 'license_bad'))));
        case 'ai_quota_refresh':
            $__aiRefresh = AIClient::fromConfig($config);
            $__qr = method_exists($__aiRefresh, 'refreshQuota') ? $__aiRefresh->refreshQuota() : ['ok' => false, 'message' => '当前版本不支持刷新额度'];
            if ((isset($_POST['format']) ? $_POST['format'] : '') === 'json') {
                $__quota = is_array(isset($__qr['quota']) ? $__qr['quota'] : null) ? $__qr['quota'] : [];
                jsonOut(['ok' => !empty($__qr['ok']), 'message' => (string) (isset($__qr['message']) ? $__qr['message'] : ''), 'quota' => $__quota, 'remaining' => (int) (isset($__quota['remaining']) ? $__quota['remaining'] : 0), 'period' => (string) (isset($__quota['period']) ? $__quota['period'] : ''), 'exhausted' => class_exists('Mini\Ai\AiQuota') ? \Mini\Ai\AiQuota::exhausted($__quota) : false]);
            }
            go('index.php?a=settings&tab=ai&' . (!empty($__qr['ok']) ? 'ok=quota_refreshed' : 'err=quota_refresh&msg=' . urlencode((string) (isset($__qr['message']) ? $__qr['message'] : '刷新失败'))));
        // token 扫码加购：下单 / 查单走平台签名 API，返回 JSON 给弹窗轮询
        case 'token_order':
            if (class_exists('Mini\Ai\TokenOrder')) {
                $__tokOrder = new \Mini\Ai\TokenOrder();
                jsonOut($__tokOrder->order((string) (isset($_POST['pack']) ? $_POST['pack'] : '')));
            } else {
                jsonOut(['ok' => false, 'message' => '当前版本不支持在线加购']);
            }
        case 'token_status':
            if (class_exists('Mini\Ai\TokenOrder')) {
                $__tokStatus = new \Mini\Ai\TokenOrder();
                jsonOut($__tokStatus->status((string) (isset($_POST['order_no']) ? $_POST['order_no'] : '')));
            } else {
                jsonOut(['ok' => false, 'message' => '当前版本不支持在线加购']);
            }
        case 'promo_toggle':
            $__pc = new PromoClient($config);
            if (!$__pc->eligible()) {
                go('index.php?a=promo&err=license_required');
            }
            $__pc->saveSettings(['enabled' => !empty($_POST['enabled'])]);
            go('index.php?a=promo&ok=' . (!empty($_POST['enabled']) ? 'promo_on' : 'promo_off'));
        case 'promo_push':
            $__pc = new PromoClient($config);
            $__ps = $__pc->settings();
            if (!$__pc->eligible() || empty($__ps['enabled'])) {
                go('index.php?a=promo&err=promo_disabled');
            }
            $__pr = $__pc->push();
            if (empty($__pr['success'])) {
                go('index.php?a=promo&err=promo_failed&m=' . urlencode((string) (isset($__pr['code']) ? $__pr['code'] : 'failed')));
            }
            $__report = $__pc->report();
            if (!empty($__report['success'])) {
                FileWriter::writeJson('temp', 'promo_report.json', $__report);
            }
            go('index.php?a=promo&ok=promo_pushed&n=' . (int) (isset($__pr['accepted_pages']) ? $__pr['accepted_pages'] : 0));
        case 'promo_report':
            $__pc = new PromoClient($config);
            $__rr = $__pc->report();
            if (empty($__rr['success'])) {
                go('index.php?a=promo&err=promo_failed&m=' . urlencode((string) (isset($__rr['code']) ? $__rr['code'] : 'failed')));
            }
            FileWriter::writeJson('temp', 'promo_report.json', $__rr);
            go('index.php?a=promo&ok=promo_report');
        case 'license_clear_activation':
            (new LicenseManager())->storage()->clearActivation();
            go('index.php?a=license&ok=license_activation_cleared');
        case 'license_clear':
            if ((isset($_POST['confirm']) ? $_POST['confirm'] : '') !== '1') {
                go('index.php?a=license&err=license_confirm');
            }
            (new LicenseManager())->clearLicense();
            go('index.php?a=license&ok=license_cleared');
        case 'set_runtime_mode':
            // 运行模式切换：只写 runtime.json 的 mode，白名单校验；不触碰 site.json 与任何内容
            $__mode = (string) (isset($_POST['mode']) ? $_POST['mode'] : '');
            $__ok = Runtime::setMode($__mode);
            go('index.php?a=settings&tab=system&ok=' . ($__ok ? 'mode_ok' : 'mode_err'));
        case 'save_content':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            // 日期选择框可能提交空值：按「原文件日期 → 今天」兜底，绝不把发布时间写空
            $datePost = trim((string) (isset($_POST['date']) ? $_POST['date'] : ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datePost)) {
                $datePost = '';
                if (FileWriter::exists('content', $file)) {
                    $oldDoc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                    $datePost = trim((string) (isset($oldDoc['meta']['date']) ? $oldDoc['meta']['date'] : ''));
                }
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datePost)) {
                $datePost = date('Y-m-d');
            }
            $meta = [
                'title' => trim((string) (isset($_POST['title']) ? $_POST['title'] : '')),
                'slug' => trim((string) (isset($_POST['slug']) ? $_POST['slug'] : '')),
                'type' => (string) (isset($_POST['type']) ? $_POST['type'] : 'page'),
                'date' => $datePost,
                'summary' => trim((string) (isset($_POST['summary']) ? $_POST['summary'] : '')),
                'image' => trim((string) (isset($_POST['image']) ? $_POST['image'] : '')),
                // 清除封面图后不允许残留 image_alt：服务端二次兜底（前端清除按钮已同步清空）
                'image_alt' => trim((string) (isset($_POST['image']) ? $_POST['image'] : '')) === '' ? '' : trim((string) (isset($_POST['image_alt']) ? $_POST['image_alt'] : '')),
                'gallery' => galleryFromPost((string) (isset($_POST['gallery_json']) ? $_POST['gallery_json'] : '')),
                // Tom Select 提交仍是逗号串；统一中英文分隔符、去空去重，避免中文逗号粘连成一个标签
                'tags' => array_values(array_unique(array_filter(array_map('trim', explode(',', preg_replace('/[,，、;；]+/u', ',', (string) (isset($_POST['tags']) ? $_POST['tags'] : '')) ? preg_replace('/[,，、;；]+/u', ',', (string) (isset($_POST['tags']) ? $_POST['tags'] : '')) : '')), 'strlen'))),
                // GEO v1.1 页面级字段（编辑页同表单提交）
                'geo_service_area' => trim((string) (isset($_POST['geo_service_area']) ? $_POST['geo_service_area'] : '')),
                'geo_keywords' => trim((string) (isset($_POST['geo_keywords']) ? $_POST['geo_keywords'] : '')),
                'geo_region_tag' => trim((string) (isset($_POST['geo_region_tag']) ? $_POST['geo_region_tag'] : '')),
                'geo_hide_from_llms' => isset($_POST['geo_hide_from_llms']),
                // P1 高级设置（缺省值由 MarkdownFrontmatter::blankMeta 兜底，旧表单提交不受影响）
                'sort_weight' => (int) (isset($_POST['sort_weight']) ? $_POST['sort_weight'] : 0),
                'status' => in_array(isset($_POST['status']) ? $_POST['status'] : '', ['published', 'draft', 'hidden'], true) ? (string) $_POST['status'] : 'published',
                'hide_breadcrumb' => isset($_POST['hide_breadcrumb']),
                'hide_related' => isset($_POST['hide_related']),
            ];
            // source_url 是采集溯源元数据，不进编辑表单；保存时从原文件继承，避免被重建的 meta 抹掉
            if (FileWriter::exists('content', $file)) {
                $__srcDoc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                $meta['source_url'] = (string) (isset($__srcDoc['meta']['source_url']) ? $__srcDoc['meta']['source_url'] : '');
            }
            if ($meta['slug'] === '') {
                $meta['slug'] = pathinfo($file, PATHINFO_FILENAME);
            }
            // slug 唯一校验
            foreach ($index as $en) {
                if ($en['file'] !== $file && $en['slug'] === $meta['slug'] && $en['type'] === $meta['type']) {
                    go('index.php?a=edit&file=' . urlencode($file) . '&err=slug');
                }
            }
            FileWriter::write('content', $file, MarkdownFrontmatter::build($meta, (string) (isset($_POST['body']) ? $_POST['body'] : '')));
            markManual($file, true);
            markReviewApproved($file);
            Cache::clear();
            // 接受草稿后清除对应草稿
            $d = drafts();
            unset($d[$file]);
            saveDrafts($d);
            // 同步该页 SEO 评分到全站体检报告（供控制台概览展示）
            seoSaveScore($file, SeoAudit::audit($meta, (string) (isset($_POST['body']) ? $_POST['body'] : ''), $site));
            go('index.php?a=content&ok=saved');
        case 'new_content':
            $type = (string) (isset($_POST['type']) ? $_POST['type'] : 'article');
            $slug = trim((string) (isset($_POST['slug']) ? $_POST['slug'] : ''));
            $title = trim((string) (isset($_POST['title']) ? $_POST['title'] : '未命名'));
            // FAQ 是单页聚合模型：前台只读根级 faq.md 并输出 FAQPage JSON-LD。
            // 因此新增 FAQ 不建子目录文件，而是定位到 faq.md（不存在则带模板创建），由编辑页追加问答。
            if ($type === 'faq') {
                if (!FileWriter::exists('content', 'faq.md')) {
                    FileWriter::write('content', 'faq.md', MarkdownFrontmatter::build(['title' => '常见问题', 'slug' => 'faq', 'type' => 'faq', 'date' => date('Y-m-d'), 'summary' => '客户常问问题解答。', 'image' => '', 'tags' => []], "### 如何获取产品报价？\n请通过「联系我们」页面提交需求与规格说明，我们会尽快回复报价。\n"));
                    markManual('faq.md', true);
                    Cache::clear();
                }
                go('index.php?a=edit&file=' . urlencode('faq.md'));
            }
            $dir = dirFor($type);
            if ($dir === '') {
                go('index.php?a=content&err=bad');
            }
            // slug 留空时按时间戳自动生成，冲突则追加序号
            if ($slug === '') {
                $base = date('YmdHis');
                $slug = $base;
                $n = 2;
                while (true) {
                    $hit = false;
                    foreach ($index as $en) {
                        if ((isset($en['type']) ? $en['type'] : '') === $type && (isset($en['slug']) ? $en['slug'] : '') === $slug) {
                            $hit = true;
                            break;
                        }
                    }
                    if (!$hit) {
                        break;
                    }
                    $slug = $base . '-' . $n++;
                }
            }
            foreach ($index as $en) {
                if ($en['slug'] === $slug && $en['type'] === $type) {
                    go('index.php?a=content&err=slug');
                }
            }
            $file = $dir . '/' . preg_replace('/[^a-z0-9\-]/i', '-', strtolower($slug)) . '.md';
            if (FileWriter::exists('content', $file)) {
                go('index.php?a=content&err=exists');
            }
            FileWriter::write('content', $file, MarkdownFrontmatter::build(['title' => $title, 'slug' => $slug, 'type' => $type, 'date' => date('Y-m-d'), 'summary' => '', 'image' => '', 'tags' => []], "## " . $title . "\n\n请在此填写内容。"));
            markManual($file, true);
            Cache::clear();
            go('index.php?a=edit&file=' . urlencode($file));
        case 'delete_content':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            // 仅允许删除子目录内容，保护 home/about/contact/faq
            if (str_contains($file, '/')) {
                FileWriter::delete('content', $file);
                markManual($file, false);
                Cache::clear();
                go('index.php?a=content&ok=deleted');
            }
            go('index.php?a=content&err=protected');
        case 'upload':
            $file = isset($_FILES['image']) ? $_FILES['image'] : null;
            if ($file && $file['error'] === UPLOAD_ERR_OK && $file['size'] <= 5 * 1024 * 1024) {
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'], true)) {
                    // 上传即处理：文件名清理 + WebP 副本（原图保留）
                    try {
                        $opt = MediaOptimizer::optimize((string) $file['name'], (string) file_get_contents($file['tmp_name']), $site, trim((string) (isset($_POST['page_title']) ? $_POST['page_title'] : '')));
                    } catch (\Exception $ex) {
                        go('index.php?a=content&err=upload');
                    }
                    $upBase = rtrim((string) (isset($site['base_url']) ? $site['base_url'] : ''), '/');
                    go('index.php?a=content&ok=uploaded&img=' . urlencode($upBase . '/storage/media/' . $opt['rel']));
                }
            }
            go('index.php?a=content&err=upload');
        case 'save_rules':
            // 规则可视化编辑：白名单与字段类型均取自 Rules::all()（当前生效规则），
            // 不接受未知键；正则 / JSON 写坏时拒绝保存，避免污染规则单一真源。
            $__raw = json_decode((string) FileWriter::read('config', 'rules.json'), true);
            if (!is_array($__raw)) {
                $__raw = [];
            }
            $__all = \Mini\Rules::all();
            $__post = isset($_POST['r']) && is_array($_POST['r']) ? $_POST['r'] : [];
            $__types = isset($_POST['rt']) && is_array($_POST['rt']) ? $_POST['rt'] : [];
            $__bad = '';
            foreach ($__post as $__grp => $__fields) {
                $__grp = (string) $__grp;
                if (!isset($__all[$__grp]) || !is_array($__all[$__grp]) || !is_array($__fields)) {
                    continue;
                }
                foreach ($__fields as $__key => $__val) {
                    $__key = (string) $__key;
                    if (!array_key_exists($__key, $__all[$__grp])) {
                        continue;
                    }
                    $__orig = $__all[$__grp][$__key];
                    $__type = (string) (isset($__types[$__grp][$__key]) ? $__types[$__grp][$__key] : '');
                    if (is_bool($__orig)) {
                        $__raw[$__grp][$__key] = $__val === '1' || $__val === 1 || $__val === true;
                        continue;
                    }
                    if (is_array($__orig)) {
                        if ($__type === 'list') {
                            $__lines = preg_split('/\R/u', (string) $__val) ? preg_split('/\R/u', (string) $__val) : [];
                            $__clean = [];
                            foreach ($__lines as $__line) {
                                $__line = trim((string) $__line);
                                if ($__line !== '') {
                                    $__clean[] = $__line;
                                }
                            }
                            if ($__key === 'forbidden_patterns') {
                                foreach ($__clean as $__p) {
                                    if (@preg_match($__p, '') === false) {
                                        $__bad = '正则格式有误：' . $__p;
                                        break 2;
                                    }
                                }
                            }
                            $__raw[$__grp][$__key] = array_values($__clean);
                        } elseif ($__type === 'json') {
                            $__d = json_decode((string) $__val, true);
                            if (!is_array($__d)) {
                                $__bad = $__grp . '.' . $__key . ' 不是有效 JSON 对象/数组';
                                break 2;
                            }
                            $__raw[$__grp][$__key] = $__d;
                        } else {
                            if (!is_array($__val)) {
                                continue;
                            }
                            $__map = [];
                            foreach ($__val as $__mk => $__mv) {
                                if (array_key_exists($__mk, (array) $__orig)) {
                                    $__map[(string) $__mk] = trim((string) $__mv);
                                }
                            }
                            $__raw[$__grp][$__key] = $__map;
                        }
                        continue;
                    }
                    $__raw[$__grp][$__key] = trim((string) $__val);
                }
            }
            if ($__bad !== '') {
                go('index.php?a=settings&err=rules_bad&msg=' . rawurlencode($__bad));
            }
            if (!isset($__raw['version']) || $__raw['version'] === '') {
                $__raw['version'] = date('Y-m-d');
            }
            FileWriter::write('config', 'rules.json', json_encode($__raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            go('index.php?a=settings&ok=rules_saved');
        // ===== 行业 GEO 问答库端点（site.json → geo_faq）=====
        case 'geofaq_generate':
            // 从模板生成：先写入 $config，再重定向到「预览确认」页（预览态存 temp，不直接覆盖 items）
            $ind = trim((string) (isset($_POST['industry_type']) ? $_POST['industry_type'] : ''));
            if (!array_key_exists($ind, GeoFaq::industryOptions())) {
                go('index.php?a=geofaq&err=bad_ind');
            }
            $newSite = $site;
            $newSite['industry_type'] = $ind;
            $cv = [];
            foreach (GeoFaq::customFieldKeys() as $k) {
                $cv[$k] = trim((string) (isset($_POST['cv_' . $k]) ? $_POST['cv_' . $k] : ''));
            }
            $newSite['industry_custom_vars'] = $cv;
            $config->set('site', $newSite);
            // 生成预览草稿存 temp（确认才入库，AI/生成不直接覆盖人工内容）
            $preview = GeoFaq::preview($ind, $newSite, $cv);
            FileWriter::writeJson('temp', 'geo_faq_draft.json', $preview);
            go('index.php?a=geofaq&ok=generated&n=' . count($preview['questions']));
        case 'geofaq_confirm':
            // 确认入库：合并草稿 items 到 geo_faq.items（按 id 去重，模板项覆盖同 id 模板项，保留 manual 项）
            $draftRaw = FileWriter::read('temp', 'geo_faq_draft.json');
            $draft = json_decode($draftRaw, true);
            if (!is_array($draft) || empty($draft['questions'])) {
                go('index.php?a=geofaq&err=nodraft');
            }
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $items = $cfg['items'];
            $indexById = [];
            foreach ($items as $i => $it) {
                $indexById[(string) (isset($it['id']) ? $it['id'] : '')] = $i;
            }
            $added = 0;
            $updated = 0;
            $skipped = 0;
            $mode = (string) (isset($_POST['mode']) ? $_POST['mode'] : 'merge');
            // merge=保留manual | overwrite=全部覆盖
            foreach ($draft['questions'] as $q) {
                $id = (string) (isset($q['id']) ? $q['id'] : '');
                if ($id === '') {
                    $skipped++;
                    continue;
                }
                $entry = ['id' => $id, 'q' => (string) (isset($q['q']) ? $q['q'] : ''), 'a' => (string) (isset($q['a']) ? $q['a'] : ''), 'source' => 'template', 'custom' => false, 'enabled' => true];
                if (isset($indexById[$id])) {
                    $old = $items[$indexById[$id]];
                    // merge 模式：手动编辑过的项（custom=true）不覆盖
                    if ($mode === 'merge' && !empty($old['custom'])) {
                        $skipped++;
                        continue;
                    }
                    $entry['enabled'] = isset($old['enabled']) ? (bool) $old['enabled'] : true;
                    $items[$indexById[$id]] = $entry;
                    $updated++;
                } else {
                    $indexById[$id] = count($items);
                    $items[] = $entry;
                    $added++;
                }
            }
            $newSite['geo_faq'] = ['enabled' => $cfg['enabled'], 'auto_generate' => $cfg['auto_generate'], 'items' => array_values($items)];
            $config->set('site', $newSite);
            FileWriter::delete('temp', 'geo_faq_draft.json');
            go('index.php?a=geofaq&ok=confirmed&add=' . $added . '&upd=' . $updated . '&skip=' . $skipped);
        case 'geofaq_draft_clear':
            FileWriter::delete('temp', 'geo_faq_draft.json');
            go('index.php?a=geofaq&ok=draftcleared');
        case 'geofaq_save_item':
            // 手动添加 / 编辑单条问答
            $q = trim((string) (isset($_POST['q']) ? $_POST['q'] : ''));
            $a = trim((string) (isset($_POST['a']) ? $_POST['a'] : ''));
            if ($q === '' || $a === '') {
                go('index.php?a=geofaq&err=empty');
            }
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $items = $cfg['items'];
            $editId = trim((string) (isset($_POST['id']) ? $_POST['id'] : ''));
            $entry = ['q' => $q, 'a' => $a, 'source' => 'manual', 'custom' => true, 'enabled' => isset($_POST['enabled'])];
            $found = false;
            if ($editId !== '') {
                foreach ($items as $i => $it) {
                    if ((string) (isset($it['id']) ? $it['id'] : '') === $editId) {
                        $entry['id'] = $editId;
                        $items[$i] = $entry;
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found) {
                $entry['id'] = 'custom-' . date('ymdHis') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
                $items[] = $entry;
            }
            $newSite['geo_faq'] = ['enabled' => $cfg['enabled'], 'auto_generate' => $cfg['auto_generate'], 'items' => array_values($items)];
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=itemsaved');
        case 'geofaq_toggle':
            $tid = trim((string) (isset($_POST['id']) ? $_POST['id'] : ''));
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            foreach ($cfg['items'] as $i => $it) {
                if ((string) (isset($it['id']) ? $it['id'] : '') === $tid) {
                    $cfg['items'][$i]['enabled'] = empty($it['enabled']);
                    break;
                }
            }
            $newSite['geo_faq'] = $cfg;
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=toggled');
        case 'geofaq_delete':
            $did = trim((string) (isset($_POST['id']) ? $_POST['id'] : ''));
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $cfg['items'] = array_values(array_filter($cfg['items'], function ($it) use ($did) {
                return (string) (isset($it['id']) ? $it['id'] : '') !== $did;
            }));
            $newSite['geo_faq'] = $cfg;
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=deleted');
        case 'geofaq_clear':
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $cfg['items'] = [];
            $newSite['geo_faq'] = $cfg;
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=cleared');
        case 'geofaq_toggle_all':
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $on = (string) (isset($_POST['state']) ? $_POST['state'] : '1') === '1';
            foreach ($cfg['items'] as $i => $it) {
                $cfg['items'][$i]['enabled'] = $on;
            }
            $newSite['geo_faq'] = $cfg;
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=toggledall');
        case 'geofaq_settings':
            // 启用开关 + 自动生成的全局开关
            $newSite = $site;
            $cfg = GeoFaq::config($newSite);
            $cfg['enabled'] = isset($_POST['gf_enabled']);
            $cfg['auto_generate'] = isset($_POST['gf_auto']);
            $newSite['geo_faq'] = $cfg;
            $config->set('site', $newSite);
            go('index.php?a=geofaq&ok=settings');
        case 'geofaq_export':
            $cfg = GeoFaq::config($site);
            $payload = json_encode(['exported_at' => date('c'), 'site' => (string) (isset($site['name']) ? $site['name'] : ''), 'industry_type' => (string) (isset($site['industry_type']) ? $site['industry_type'] : ''), 'items' => $cfg['items']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="geo-faq-' . date('Ymd') . '.json"');
            echo $payload;
            exit;
        // ===== 阶段五：GEO 企业知识库（增量结构化事实层）=====
        case 'kb_save':
            // 新增/编辑实体（白名单类型 + 名称非空；fields 逐字段 trim）
            $__type = (string) (isset($_POST['type']) ? $_POST['type'] : '');
            $__name = trim((string) (isset($_POST['name']) ? $_POST['name'] : ''));
            $__id = Knowledge::upsert($__type, ['id' => (string) (isset($_POST['id']) ? $_POST['id'] : ''), 'name' => $__name, 'status' => (string) (isset($_POST['status']) ? $_POST['status'] : Knowledge::STATUS_PENDING), 'source' => (string) (isset($_POST['source']) ? $_POST['source'] : 'manual'), 'fields' => is_array(isset($_POST['fields']) ? $_POST['fields'] : null) ? $_POST['fields'] : []]);
            go('index.php?a=knowledge&type=' . urlencode($__type) . '&ok=' . ($__id ? 'saved' : 'bad') . ($__id ? '&edit=' . urlencode($__id) : ''));
        case 'kb_status':
            $__t = (string) (isset($_POST['type']) ? $_POST['type'] : '');
            $__i = (string) (isset($_POST['id']) ? $_POST['id'] : '');
            $__s = (string) (isset($_POST['status']) ? $_POST['status'] : Knowledge::STATUS_PENDING);
            Knowledge::setStatus($__t, $__i, $__s);
            go('index.php?a=knowledge&type=' . urlencode($__t) . '&ok=status');
        case 'kb_delete':
            // 删除实体需显式确认（安全规则：删除操作必须有确认步骤）
            $__t = (string) (isset($_POST['type']) ? $_POST['type'] : '');
            $__i = (string) (isset($_POST['id']) ? $_POST['id'] : '');
            if (($__confirm = trim((string) (isset($_POST['confirm']) ? $_POST['confirm'] : ''))) === $__i && $__i !== '') {
                Knowledge::remove($__t, $__i);
                go('index.php?a=knowledge&type=' . urlencode($__t) . '&ok=deleted');
            }
            go('index.php?a=knowledge&type=' . urlencode($__t) . '&err=confirm');
        case 'kb_diagnose':
            // 一键知识诊断：纯计算生成报告缓存（可复算），不改写任何真源数据
            $__report = GeoAudit::audit($site, $index, Knowledge::all());
            FileWriter::writeJson('temp', 'geo_knowledge_report.json', $__report);
            go('index.php?a=knowledge&ok=diagnosed');
        case 'kb_adopt':
            // B11(裁剪)：采纳 AI 提取草稿中的一条 → 以 pending + source=ai 入知识库，须人工再审核
            $__idx = (int) (isset($_POST['idx']) ? $_POST['idx'] : -1);
            $__draft = json_decode(FileWriter::read('temp', 'geo_kb_extract.json'), true);
            $__ent = is_array($__draft) ? isset($__draft['entities'][$__idx]) ? $__draft['entities'][$__idx] : null : null;
            $__newId = '';
            if (is_array($__ent)) {
                $__newId = Knowledge::upsert((string) (isset($__ent['type']) ? $__ent['type'] : ''), [
                    'name' => (string) (isset($__ent['name']) ? $__ent['name'] : ''),
                    'status' => Knowledge::STATUS_PENDING,
                    // 强制待审核：AI 草稿绝不自动采信
                    'source' => 'ai',
                    'fields' => is_array(isset($__ent['fields']) ? $__ent['fields'] : null) ? $__ent['fields'] : [],
                ]);
            }
            go('index.php?a=knowledge&ok=' . ($__newId ? 'adopted' : 'bad'));
        case 'seo_fix_adopt':
            // AI SEO 修复：采纳草稿一条 → 写回内容文件（人工确认后才写）
            $__idx = (int) (isset($_POST['idx']) ? $_POST['idx'] : -1);
            $__draft = json_decode(FileWriter::read('temp', 'seo_ai_fix.json'), true);
            $__item = is_array($__draft) ? isset($__draft['items'][$__idx]) ? $__draft['items'][$__idx] : null : null;
            $__done = false;
            if (is_array($__item) && (isset($__item['status']) ? $__item['status'] : '') === 'pending') {
                $__file = (string) (isset($__item['file']) ? $__item['file'] : '');
                $__field = (string) (isset($__item['field']) ? $__item['field'] : '');
                $__new = (string) (isset($__item['new']) ? $__item['new'] : '');
                if ($__file !== '' && $__new !== '' && in_array($__field, ['title', 'summary', 'body'], true) && FileWriter::exists('content', $__file)) {
                    $__doc = MarkdownFrontmatter::parse(FileWriter::read('content', $__file));
                    $__meta = isset($__doc['meta']) ? $__doc['meta'] : [];
                    $__body = (string) (isset($__doc['body']) ? $__doc['body'] : '');
                    // 规则兜底：AI 输出不自动采信，三个字段采纳时统一过广告法绝对化词过滤
                    if ($__field === 'body') {
                        $__body = \Mini\Rules::complianceFix($__new);
                    } else {
                        $__v = mb_substr(trim(\Mini\Rules::complianceFix($__new)), 0, 300);
                        $__meta[$__field] = $__v;
                    }
                    FileWriter::write('content', $__file, MarkdownFrontmatter::build($__meta, $__body));
                    markManual($__file, true);
                    Cache::clear();
                    // 刷新该页评分 + 全站问题清单
                    seoSaveScore($__file, SeoAudit::audit($__meta, $__body, $site));
                    seoRebuildIssues($site);
                    $__draft['items'][$__idx]['status'] = 'adopted';
                    FileWriter::writeJson('temp', 'seo_ai_fix.json', $__draft);
                    $__done = true;
                }
            }
            go('index.php?a=seo&ok=' . ($__done ? 'fix_adopted' : 'fix_bad'));
        case 'seo_fix_adopt_all':
            // SEO 修复建议：一键采纳全部待审草稿，逐条写回内容，非法项跳过，最后统一清缓存
            $__draft = json_decode(FileWriter::read('temp', 'seo_ai_fix.json'), true);
            $__okN = 0;
            $__failN = 0;
            if (is_array($__draft) && !empty($__draft['items'])) {
                foreach ($__draft['items'] as $__k => $__item) {
                    if (!is_array($__item) || (isset($__item['status']) ? $__item['status'] : '') !== 'pending') {
                        continue;
                    }
                    $__file = (string) (isset($__item['file']) ? $__item['file'] : '');
                    $__field = (string) (isset($__item['field']) ? $__item['field'] : '');
                    $__new = (string) (isset($__item['new']) ? $__item['new'] : '');
                    if ($__file === '' || $__new === '' || !in_array($__field, ['title', 'summary', 'body'], true) || !FileWriter::exists('content', $__file)) {
                        $__failN++;
                        continue;
                    }
                    $__doc = MarkdownFrontmatter::parse(FileWriter::read('content', $__file));
                    $__meta = isset($__doc['meta']) ? $__doc['meta'] : [];
                    $__body = (string) (isset($__doc['body']) ? $__doc['body'] : '');
                    if ($__field === 'body') {
                        $__body = \Mini\Rules::complianceFix($__new);
                    } else {
                        $__meta[$__field] = mb_substr(trim(\Mini\Rules::complianceFix($__new)), 0, 300);
                    }
                    FileWriter::write('content', $__file, MarkdownFrontmatter::build($__meta, $__body));
                    markManual($__file, true);
                    seoSaveScore($__file, SeoAudit::audit($__meta, $__body, $site));
                    $__draft['items'][$__k]['status'] = 'adopted';
                    $__okN++;
                }
                FileWriter::writeJson('temp', 'seo_ai_fix.json', $__draft);
                if ($__okN > 0) {
                    Cache::clear();
                    seoRebuildIssues($site);
                }
            }
            go('index.php?a=seo&ok=fix_adopt_all&n=' . $__okN . '&f=' . $__failN);
        case 'seo_fix_discard':
            // 忽略一条 AI 修复建议（仅改草稿状态，不写内容）
            $__idx = (int) (isset($_POST['idx']) ? $_POST['idx'] : -1);
            $__draft = json_decode(FileWriter::read('temp', 'seo_ai_fix.json'), true);
            if (is_array($__draft) && isset($__draft['items'][$__idx])) {
                $__draft['items'][$__idx]['status'] = 'discarded';
                FileWriter::writeJson('temp', 'seo_ai_fix.json', $__draft);
            }
            go('index.php?a=seo');
        case 'aihealth_fix_adopt':
            // AI 收录体检修复：采纳草稿一条 → 写回内容文件（人工确认后才写）
            $__idx = (int) (isset($_POST['idx']) ? $_POST['idx'] : -1);
            $__draft = json_decode(FileWriter::read('temp', 'aihealth_fix.json'), true);
            $__item = is_array($__draft) ? isset($__draft['items'][$__idx]) ? $__draft['items'][$__idx] : null : null;
            $__done = false;
            if (is_array($__item) && (isset($__item['status']) ? $__item['status'] : '') === 'pending') {
                $__file = (string) (isset($__item['file']) ? $__item['file'] : '');
                $__field = (string) (isset($__item['field']) ? $__item['field'] : '');
                $__new = (string) (isset($__item['new']) ? $__item['new'] : '');
                if ($__file !== '' && $__new !== '' && in_array($__field, ['title', 'summary', 'body'], true) && FileWriter::exists('content', $__file)) {
                    $__doc = MarkdownFrontmatter::parse(FileWriter::read('content', $__file));
                    $__meta = isset($__doc['meta']) ? $__doc['meta'] : [];
                    $__body = (string) (isset($__doc['body']) ? $__doc['body'] : '');
                    // 规则兜底：AI 输出不自动采信，采纳时统一过广告法绝对化词过滤
                    if ($__field === 'body') {
                        $__body = \Mini\Rules::complianceFix($__new);
                    } else {
                        $__meta[$__field] = mb_substr(trim(\Mini\Rules::complianceFix($__new)), 0, 300);
                    }
                    FileWriter::write('content', $__file, MarkdownFrontmatter::build($__meta, $__body));
                    markManual($__file, true);
                    Cache::clear();
                    seoSaveScore($__file, SeoAudit::audit($__meta, $__body, $site));
                    seoRebuildIssues($site);
                    $__draft['items'][$__idx]['status'] = 'adopted';
                    FileWriter::writeJson('temp', 'aihealth_fix.json', $__draft);
                    $__done = true;
                }
            }
            go('index.php?a=aihealth&ok=' . ($__done ? 'fix_adopted' : 'fix_bad'));
        case 'aihealth_fix_discard':
            // 忽略一条 AI 收录体检修复建议（仅改草稿状态，不写内容）
            $__idx = (int) (isset($_POST['idx']) ? $_POST['idx'] : -1);
            $__draft = json_decode(FileWriter::read('temp', 'aihealth_fix.json'), true);
            if (is_array($__draft) && isset($__draft['items'][$__idx])) {
                $__draft['items'][$__idx]['status'] = 'discarded';
                FileWriter::writeJson('temp', 'aihealth_fix.json', $__draft);
            }
            go('index.php?a=aihealth');
        case 'save_settings':
            $newSite = $site;
            $c = $newSite['company'];
            foreach (['name', 'description', 'address', 'phone', 'email', 'service_area'] as $k) {
                $c[$k] = trim((string) (isset($_POST['c_' . $k]) ? $_POST['c_' . $k] : ''));
            }
            // 行业：下拉选标准门类，或切「自定义」手动填写细分名称；其余入口的自由文本由规则归一
            $indPost = trim((string) (isset($_POST['c_industry']) ? $_POST['c_industry'] : ''));
            if ($indPost === '__custom__') {
                $indPost = trim((string) (isset($_POST['c_industry_text']) ? $_POST['c_industry_text'] : ''));
                if ($indPost === '') {
                    $indPost = (string) (isset($site['company']['industry']) ? $site['company']['industry'] : '');
                }
            } else {
                $indPost = \Mini\Rules::normalizeIndustry($indPost);
            }
            $c['industry'] = $indPost;
            // 城市统一在 GEO 基础信息的省市联动中选择，此处不单独接收 c_city
            // 备案信息
            foreach (['icp', 'police'] as $k) {
                $c[$k] = trim((string) (isset($_POST['c_' . $k]) ? $_POST['c_' . $k] : ''));
            }
            // GEO v1.1 新增字段
            foreach (['credit_code', 'province', 'postal_code', 'country'] as $k) {
                $c[$k] = trim((string) (isset($_POST['c_' . $k]) ? $_POST['c_' . $k] : ''));
            }
            if ($c['country'] === '') {
                $c['country'] = 'CN';
            }
            // 经纬度格式校验：非法值不写入（保留原值），避免破坏地图与 JSON-LD
            foreach (['lat', 'lng'] as $k) {
                $v = trim((string) (isset($_POST['geo_' . $k]) ? $_POST['geo_' . $k] : ''));
                if ($v === '' || preg_match('/^-?\d{1,3}\.\d{1,8}$/', $v)) {
                    $c['geo'][$k] = $v;
                }
            }
            foreach (['region', 'city'] as $k) {
                $c['geo'][$k] = trim((string) (isset($_POST['geo_' . $k]) ? $_POST['geo_' . $k] : ''));
            }
            // 地图外链（高德/百度分享链接）：仅接受 http(s)，空则留空
            $mapLink = trim((string) (isset($_POST['c_map_link']) ? $_POST['c_map_link'] : ''));
            $c['map_link'] = preg_match('#^https?://#i', $mapLink) ? $mapLink : '';
            $c['map_provider'] = in_array(isset($_POST['c_map_provider']) ? $_POST['c_map_provider'] : '', ['amap', 'baidu', 'other'], true) ? (string) $_POST['c_map_provider'] : 'amap';
            // 城市统一源：GEO 联动选择的城市回写到 company.city，供 JSON-LD / GEO 审计等旧引用使用
            $c['city'] = $c['geo']['city'];
            $newSite['company'] = $c;
            // 全局地区后缀（页面级 geo_region_tag 留空时继承）
            $newSite['defaults'] = ['region_suffix' => trim((string) (isset($_POST['default_region_suffix']) ? $_POST['default_region_suffix'] : ''))];
            $newSite['flags']['show_map_contact'] = isset($_POST['flag_show_map_contact']);
            $newSite['flags']['show_llms_footer'] = isset($_POST['flag_show_llms_footer']);
            // 图片 SEO 开关：默认勾选，取消勾选即退回旧版行为
            $newSite['flags']['optimize_images'] = isset($_POST['flag_optimize_images']);
            $newSite['flags']['generate_webp'] = isset($_POST['flag_generate_webp']);
            // 备份根目录：留空 = 回退到 web root 内 storage/（默认，自托管开箱即用）；
            // 填站点根之外的绝对路径（如 /www/backup/mini.cms.wang）= 备份彻底移出 web root。
            // 非法路径（相对路径含 ..、含控制字符）直接丢弃并回退为空，不阻断保存。
            $bkRoot = trim((string) (isset($_POST['backup_root']) ? $_POST['backup_root'] : ''));
            if ($bkRoot !== '') {
                if (str_contains($bkRoot, "\x00") || preg_match('#\.\.#', $bkRoot)) {
                    $bkRoot = '';
                } else {
                    $bkRoot = \Mini\Backup::sanitizeRootInput($bkRoot);
                }
            }
            $newSite['backup'] = ['root' => $bkRoot];
            // 营业时间（v1.2 标准 GEO 字段）：时段串与日期均做格式校验，非法值丢弃，不阻断保存
            $bhMode = (string) (isset($_POST['bh_mode']) ? $_POST['bh_mode'] : '');
            if (!in_array($bhMode, ['daily', 'weekly'], true)) {
                $bhMode = '';
            }
            $bhClean = static function ($v) {
                $out = [];
                foreach (explode(',', trim($v)) as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }
                    if (!preg_match('/^(\d{1,2}):(\d{2})\s*[-–—~至]\s*(\d{1,2}):(\d{2})$/u', $part, $m)) {
                        continue;
                    }
                    $oh = (int) $m[1];
                    $om = (int) $m[2];
                    $ch = (int) $m[3];
                    $cm = (int) $m[4];
                    if ($om > 59 || $cm > 59 || $oh > 24 || $ch > 24) {
                        continue;
                    }
                    $out[] = sprintf('%02d:%02d-%02d:%02d', $oh, $om, $ch, $cm);
                }
                return implode(',', $out);
            };
            $bhCleanDate = static function ($d) {
                $d = trim($d);
                if ($d === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
                    return '';
                }
                return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $d : '';
            };
            $prevWeekdays = is_array(isset($newSite['business_hours']['weekdays']) ? $newSite['business_hours']['weekdays'] : null) ? array_values($newSite['business_hours']['weekdays']) : [];
            $bhWeekdays = array_pad(array_slice($prevWeekdays, 0, 7), 7, '');
            if ($bhMode === 'daily') {
                $d = $bhClean((string) (isset($_POST['bh_daily']) ? $_POST['bh_daily'] : ''));
                $bhWeekdays = array_fill(0, 7, $d);
            } elseif ($bhMode === 'weekly') {
                $wd = $bhClean((string) (isset($_POST['bh_wd']) ? $_POST['bh_wd'] : ''));
                for ($i = 0; $i <= 4; $i++) {
                    $bhWeekdays[$i] = $wd;
                }
                $bhWeekdays[5] = $bhClean((string) (isset($_POST['bh_sat']) ? $_POST['bh_sat'] : ''));
                $bhWeekdays[6] = $bhClean((string) (isset($_POST['bh_sun']) ? $_POST['bh_sun'] : ''));
            }
            $newSite['business_hours'] = ['mode' => $bhMode, 'weekdays' => $bhWeekdays, 'holiday_note' => trim((string) (isset($_POST['bh_holiday_note']) ? $_POST['bh_holiday_note'] : '')), 'holiday_date' => [$bhCleanDate((string) (isset($_POST['bh_holiday_from']) ? $_POST['bh_holiday_from'] : '')), $bhCleanDate((string) (isset($_POST['bh_holiday_to']) ? $_POST['bh_holiday_to'] : ''))]];
            $newSite['name'] = trim((string) (isset($_POST['site_name']) ? $_POST['site_name'] : $newSite['name']));
            // 行业提示词偏好：白名单由 Rules 从配置文件生成，非法/留空回退默认行业
            $newSite['ai_industry'] = \Mini\Rules::validIndustry((string) (isset($_POST['ai_industry']) ? $_POST['ai_industry'] : 'general'));
            // 行业 GEO 问答：模板行业 key（白名单校验）+ 5 个自定义变量。
            // 仅当表单提交这些键时才覆盖（设置页无这些字段，避免 K8 全量覆盖把它清空）
            if (array_key_exists('industry_type', $_POST)) {
                $gfInd = (string) $_POST['industry_type'];
                $newSite['industry_type'] = array_key_exists($gfInd, GeoFaq::industryOptions()) ? $gfInd : '';
            }
            $gfCvKeys = GeoFaq::customFieldKeys();
            $gfCvTouched = false;
            foreach ($gfCvKeys as $gk) {
                if (array_key_exists('cv_' . $gk, $_POST)) {
                    $gfCvTouched = true;
                    break;
                }
            }
            if ($gfCvTouched) {
                $gfCv = is_array(isset($site['industry_custom_vars']) ? $site['industry_custom_vars'] : null) ? $site['industry_custom_vars'] : [];
                foreach ($gfCvKeys as $gk) {
                    if (array_key_exists('cv_' . $gk, $_POST)) {
                        $gfCv[$gk] = mb_substr(trim((string) $_POST['cv_' . $gk]), 0, 60);
                    }
                }
                $newSite['industry_custom_vars'] = $gfCv;
            }
            // base_url 由 Config::get('site') 按 SCRIPT_NAME 自动推导（web）或沿用存储值（CLI），不再接受手填
            $newSite['social']['weixin'] = trim((string) (isset($_POST['weixin']) ? $_POST['weixin'] : ''));
            // 微信二维码 + QQ/WhatsApp 等聊天方式
            foreach (['wechat_qr', 'qq', 'whatsapp'] as $k) {
                $newSite['social'][$k] = trim((string) (isset($_POST['social_' . $k]) ? $_POST['social_' . $k] : ''));
            }
            // Unsplash 图库：Key 留空自动禁用；压缩/宽度/每页数量做范围约束
            $uKey = trim((string) (isset($_POST['unsplash_key']) ? $_POST['unsplash_key'] : ''));
            $newSite['unsplash'] = ['access_key' => $uKey, 'enabled' => isset($_POST['unsplash_enabled']) && $uKey !== '', 'auto_compress' => isset($_POST['unsplash_auto_compress']), 'max_width' => max(320, min(2400, (int) (isset($_POST['unsplash_max_width']) ? $_POST['unsplash_max_width'] : 1200))), 'per_page' => max(1, min(30, (int) (isset($_POST['unsplash_per_page']) ? $_POST['unsplash_per_page'] : 6)))];
            // Logo：白名单扩展 + 2MB 限制，写入 storage/media/logo.<ext>；替换或恢复默认时清理旧文件
            $__oldLogo = trim((string) (isset($site['logo']) ? $site['logo'] : ''));
            $__logoRoot = rtrim(\Mini\Env::root(), '/');
            if (isset($_POST['logo_remove'])) {
                if ($__oldLogo !== '' && strpos($__oldLogo, 'storage/media/logo.') === 0) {
                    @unlink($__logoRoot . '/' . $__oldLogo);
                }
                $newSite['logo'] = '';
            } else {
                $__lf = isset($_FILES['logo_file']) ? $_FILES['logo_file'] : null;
                if ($__lf && (isset($__lf['error']) ? $__lf['error'] : UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && $__lf['size'] > 0 && $__lf['size'] <= 2 * 1024 * 1024) {
                    $__ext = strtolower(pathinfo((string) $__lf['name'], PATHINFO_EXTENSION));
                    if (in_array($__ext, ['png', 'jpg', 'jpeg', 'webp', 'svg', 'ico'], true)) {
                        $__rel = 'storage/media/logo.' . $__ext;
                        if (move_uploaded_file((string) $__lf['tmp_name'], $__logoRoot . '/' . $__rel)) {
                            if ($__oldLogo !== '' && $__oldLogo !== $__rel) {
                                @unlink($__logoRoot . '/' . $__oldLogo);
                            }
                            $newSite['logo'] = $__rel;
                        }
                    }
                } else {
                    $newSite['logo'] = $__oldLogo;
                }
            }
            $config->set('site', $newSite);
            $config->set('ai', ['provider' => (string) (isset($_POST['ai_provider']) ? $_POST['ai_provider'] : ''), 'api_key' => trim((string) (isset($_POST['ai_key']) ? $_POST['ai_key'] : '')), 'api_url' => trim((string) (isset($_POST['ai_url']) ? $_POST['ai_url'] : '')), 'model' => trim((string) (isset($_POST['ai_model']) ? $_POST['ai_model'] : '')), 'enabled' => isset($_POST['ai_enabled'])]);
            go('index.php?a=settings&ok=saved');
        case 'password':
            $old = (string) (isset($_POST['old']) ? $_POST['old'] : '');
            $new = (string) (isset($_POST['new']) ? $_POST['new'] : '');
            $cfm = (string) (isset($_POST['confirm']) ? $_POST['confirm'] : '');
            $__meNow = (string) (isset($_SESSION['admin_user']) ? $_SESSION['admin_user'] : 'admin');
            $__vr = Auth::verify($__meNow, $old);
            if (!$__vr['ok']) {
                go('index.php?a=settings&err=pwd');
            }
            if (strlen($new) < 6 || $new !== $cfm) {
                go('index.php?a=settings&err=pwd2');
            }
            $__cr = Auth::changePassword($__meNow, $new);
            go('index.php?a=settings&ok=' . ($__cr['ok'] ? 'pwd' : 'err'));
        case 'admin_add':
            $__u = (string) (isset($_POST['new_user']) ? $_POST['new_user'] : '');
            $__p = (string) (isset($_POST['new_pass']) ? $_POST['new_pass'] : '');
            $__r = Auth::add($__u, $__p);
            go('index.php?a=settings&tab=system&' . ($__r['ok'] ? 'ok=admin_added' : 'err=admin_bad&msg=' . urlencode($__r['error'])));
        case 'admin_change':
            $__u = (string) (isset($_POST['target_user']) ? $_POST['target_user'] : '');
            $__p = (string) (isset($_POST['target_pass']) ? $_POST['target_pass'] : '');
            $__r = Auth::changePassword($__u, $__p);
            go('index.php?a=settings&tab=system&' . ($__r['ok'] ? 'ok=admin_changed' : 'err=admin_bad&msg=' . urlencode($__r['error'])));
        case 'admin_remove':
            $__u = (string) (isset($_POST['target_user']) ? $_POST['target_user'] : '');
            $__r = Auth::remove($__u);
            go('index.php?a=settings&tab=system&' . ($__r['ok'] ? 'ok=admin_removed' : 'err=admin_bad&msg=' . urlencode($__r['error'])));
        case 'admin_toggle':
            $__u = (string) (isset($_POST['target_user']) ? $_POST['target_user'] : '');
            $__r = Auth::toggle($__u);
            go('index.php?a=settings&tab=system&' . ($__r['ok'] ? 'ok=admin_toggled' : 'err=admin_bad&msg=' . urlencode($__r['error'])));
        case 'clear_cache':
            Cache::clear();
            go('index.php?a=settings&ok=cache');
        // ===== 在线更新：检查免费；安装 / 回滚需商业授权 =====
        case 'update_check':
            (new UpdateManager())->check(true);
            go('index.php?a=update&ok=update_checked');
        case 'update_apply':
            if (!licenseActive()) {
                go('index.php?a=update&err=update_license_required');
            }
            if ((isset($_POST['confirm']) ? $_POST['confirm'] : '') !== '1') {
                go('index.php?a=update&err=update_confirm');
            }
            $__ur = (new UpdateManager())->apply();
            go('index.php?a=update&' . (!empty($__ur['ok']) ? 'ok=update_applied&m=' . urlencode('已更新到 v' . (string) (isset($__ur['to']) ? $__ur['to'] : '') . '，覆盖 ' . (int) (isset($__ur['files']) ? $__ur['files'] : 0) . ' 个文件') : 'err=update_failed&m=' . urlencode((string) (isset($__ur['error']) ? $__ur['error'] : '更新失败'))));
        case 'update_rollback':
            if (!licenseActive()) {
                go('index.php?a=update&err=update_license_required');
            }
            if ((isset($_POST['confirm']) ? $_POST['confirm'] : '') !== '1') {
                go('index.php?a=update&err=update_confirm');
            }
            $__rr = (new UpdateManager())->rollback((string) (isset($_POST['backup']) ? $_POST['backup'] : ''));
            go('index.php?a=update&' . (!empty($__rr['ok']) ? 'ok=update_rolled_back&m=' . urlencode('已恢复 ' . (int) (isset($__rr['files']) ? $__rr['files'] : 0) . ' 个程序文件') : 'err=update_failed&m=' . urlencode((string) (isset($__rr['error']) ? $__rr['error'] : '回滚失败'))));
        case 'update_source':
            $__sr = (new UpdateManager())->setSource((string) (isset($_POST['source_url']) ? $_POST['source_url'] : ''));
            go('index.php?a=update&' . (!empty($__sr['ok']) ? 'ok=update_source_saved' : 'err=update_source_bad'));
        // ===== 内容资产：检查 / 下载应用 / 人工合入 / 强制覆盖 =====
        case 'content_check':
            $__cs = (new ContentSync())->check(12);
            go('index.php?a=content_sync&' . (!empty($__cs['ok']) ? 'ok=content_checked' : 'err=content_failed&m=' . urlencode((string) (isset($__cs['error']) ? $__cs['error'] : '内容通道不可用'))));
        case 'content_apply':
            if (!licenseActive()) {
                go('index.php?a=content_sync&err=content_license_required');
            }
            $__ca = (new ContentSync())->apply(12);
            $__caMsg = '已更新 ' . count((array) (isset($__ca['applied']) ? $__ca['applied'] : [])) . ' 项' . (empty($__ca['pending']) ? '' : '，' . count((array) $__ca['pending']) . ' 项待人工合入');
            go('index.php?a=content_sync&' . (!empty($__ca['ok']) ? 'ok=content_applied&m=' . urlencode($__caMsg) : 'err=content_failed&m=' . urlencode((string) (isset($__ca['error']) ? $__ca['error'] : '内容下发未完成'))));
        case 'content_merge':
            if (!licenseActive()) {
                go('index.php?a=content_sync&err=content_license_required');
            }
            $__cm = (new ContentSync())->merge((string) (isset($_POST['key']) ? $_POST['key'] : ''));
            $__cmMsg = '已合入 ' . count((array) (isset($__cm['merged']) ? $__cm['merged'] : [])) . ' 个条目' . (empty($__cm['kept']) ? '' : '，保留本地 ' . count((array) $__cm['kept']) . ' 个');
            go('index.php?a=content_sync&' . (!empty($__cm['ok']) ? 'ok=content_merged&m=' . urlencode($__cmMsg) : 'err=content_failed&m=' . urlencode((string) (isset($__cm['error']) ? $__cm['error'] : '合入未完成'))));
        case 'content_force':
            if (!licenseActive()) {
                go('index.php?a=content_sync&err=content_license_required');
            }
            if ((isset($_POST['confirm']) ? $_POST['confirm'] : '') !== '1') {
                go('index.php?a=content_sync&err=content_confirm');
            }
            $__cf = (new ContentSync())->forceApply((string) (isset($_POST['key']) ? $_POST['key'] : ''));
            go('index.php?a=content_sync&' . (!empty($__cf['ok']) ? 'ok=content_applied&m=' . urlencode('已用总站版本覆盖本地') : 'err=content_failed&m=' . urlencode((string) (isset($__cf['error']) ? $__cf['error'] : '覆盖失败'))));
        case 'backup':
            $zipFile = \Mini\Loader::root() . '/storage/temp/backup-' . date('Ymd-His') . '.zip';
            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($zipFile, ZipArchive::CREATE) === true) {
                    $root = \Mini\Loader::root() . '/storage';
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
                    foreach ($it as $f) {
                        if ($f->isFile() && str_contains($f->getPathname(), '/temp/backup-')) {
                            continue;
                        }
                        $zip->addFile($f->getPathname(), 'storage/' . substr($f->getPathname(), strlen($root) + 1));
                    }
                    $zip->close();
                    go('index.php?a=settings&ok=backup&f=' . urlencode(basename($zipFile)));
                }
            }
            go('index.php?a=settings&err=zip');
        case 'restore':
            // 恢复：上传备份 ZIP，二次确认后覆盖 storage（简化：解压到 storage/）
            if (!empty($_POST['confirm_restore']) && !empty($_FILES['restore']['tmp_name'])) {
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    if ($zip->open($_FILES['restore']['tmp_name']) === true) {
                        $zip->extractTo(\Mini\Loader::root());
                        $zip->close();
                        Cache::clear();
                        go('index.php?a=settings&ok=restore');
                    }
                }
            }
            go('index.php?a=settings&err=restore');
        case 'ai_generate':
            $targets = is_array(isset($_POST['targets']) ? $_POST['targets'] : null) ? $_POST['targets'] : [];
            // file 列表
            $single = trim((string) (isset($_POST['single_target']) ? $_POST['single_target'] : ''));
            if ($single !== '') {
                $targets = [$single];
            }
            // 行内「单条生成」只处理这一条
            $force = !empty($_POST['force']) || $single !== '';
            // 单条生成是明确意图，忽略跳过保护
            $flags = manualFlags();
            $d = drafts();
            $client = AIClient::fromConfig($config);
            if (!$client->available()) {
                go('index.php?a=ai&err=ai_off');
            }
            $generated = 0;
            $skipped = 0;
            foreach ($targets as $file) {
                $en = findByFile((string) $file);
                if (!$en) {
                    continue;
                }
                if (!$force && !empty($flags[$file])) {
                    $skipped++;
                    continue;
                }
                $oldRaw = FileWriter::read('content', (string) $file);
                $doc = MarkdownFrontmatter::parse($oldRaw);
                try {
                    $prompt = aiPrompt((string) $en['type'], $site, $doc['meta']['title']);
                    $prompt .= \Mini\Rules::globalPrompt();
                    $text = $client->generate($prompt);
                    if ((string) $en['type'] === 'home') {
                        $text = parseHomeCopy($text);
                    }
                    $meta = $doc['meta'];
                    FileWriter::write('content', (string) $file, MarkdownFrontmatter::build($meta, $text));
                    markManual((string) $file, false);
                    markReviewPending((string) $file, $oldRaw);
                    Cache::clear();
                    unset($d[$file]);
                    $generated++;
                } catch (\Exception $ex) {
                    $d[$file] = ['error' => $ex->getMessage(), 'time' => date('Y-m-d H:i:s')];
                }
            }
            saveDrafts($d);
            if ((isset($_POST['format']) ? $_POST['format'] : '') === 'json') {
                jsonOut(['ok' => true, 'generated' => $generated, 'skipped' => $skipped, 'errors' => count($targets) - $generated - $skipped]);
            }
            go('index.php?a=ai&ok=gen&n=' . $generated . '&s=' . $skipped . '&tab=generate');
        case 'ai_accept':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            $d = drafts();
            if (isset($d[$file]) && !isset($d[$file]['error'])) {
                $en = findByFile($file);
                $old = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                $meta = $old['meta'];
                $meta['title'] = $d[$file]['title'] ? $d[$file]['title'] : $meta['title'];
                $meta['summary'] = $d[$file]['summary'] ? $d[$file]['summary'] : $meta['summary'];
                FileWriter::write('content', $file, MarkdownFrontmatter::build($meta, $d[$file]['body']));
                markManual($file, true);
                Cache::clear();
                unset($d[$file]);
                saveDrafts($d);
                go('index.php?a=ai&ok=accept');
            }
            go('index.php?a=ai&err=accept');
        case 'ai_accept_all':
            // 一键采纳全部草稿：逐条按单条采纳规则写入，跳过失败/非法草稿，最后统一清缓存
            $d = drafts();
            $okN = 0;
            $failN = 0;
            foreach ($d as $file => $dr) {
                if (isset($dr['error'])) {
                    $failN++;
                    continue;
                }
                if (!FileWriter::exists('content', $file)) {
                    $failN++;
                    continue;
                }
                $en = findByFile($file);
                $old = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                $meta = $old['meta'];
                $meta['title'] = $dr['title'] ? $dr['title'] : $meta['title'];
                $meta['summary'] = $dr['summary'] ? $dr['summary'] : $meta['summary'];
                FileWriter::write('content', $file, MarkdownFrontmatter::build($meta, $dr['body']));
                markManual($file, true);
                unset($d[$file]);
                $okN++;
            }
            saveDrafts($d);
            Cache::clear();
            go('index.php?a=ai&ok=acceptall&n=' . $okN . '&f=' . $failN . '&tab=drafts');
        case 'ai_reject':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            $d = drafts();
            unset($d[$file]);
            saveDrafts($d);
            go('index.php?a=ai&ok=reject');
        case 'review_approve':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            markReviewApproved($file);
            go('index.php?a=content&ok=approved');
        case 'review_reject':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            $s = reviewState();
            if (isset($s[$file]) && !empty($s[$file]['backup']) && FileWriter::exists('content', $file)) {
                FileWriter::write('content', $file, (string) $s[$file]['backup']);
                unset($s[$file]);
                saveReviewState($s);
                Cache::clear();
                go('index.php?a=content&ok=reverted');
            }
            go('index.php?a=content&err=review_revert');
        // ===== GEO 增强 v1.1 =====
        case 'geo_health_check':
            $report = geoHealth($site);
            FileWriter::writeJson('temp', 'geo_health.json', $report);
            go('index.php?a=dashboard&ok=geo_checked');
        // ===== P1 任务1：全站页面 SEO 体检 =====
        case 'seo_scan_all':
            $sum = seoScanAll($index, $site);
            $__scanBack = (string) (isset($_POST['scan_back']) ? $_POST['scan_back'] : '');
            if ($__scanBack === 'seo') {
                go('index.php?a=seo&ok=scanned');
            }
            go('index.php?a=dashboard&ok=seo_scanned&n=' . (int) $sum['total'] . '&avg=' . (int) $sum['avg']);
        case 'seo_export':
            // 导出纯文本体检报告（原生 header，规避 Env::header 静态锁）
            $sumExp = seoScoreSummary(seoLoadScores());
            $lines = ['SumlyCMS Mini · SEO/GEO 全站体检报告', '生成时间：' . date('Y-m-d H:i:s'), '站点：' . (isset($site['name']) ? $site['name'] : ''), str_repeat('=', 48), '总页面：' . $sumExp['total'] . '  平均分：' . $sumExp['avg'] . '/100', '达标：' . $sumExp['good'] . '  待优化：' . $sumExp['warn'] . '  需完善：' . $sumExp['bad'], str_repeat('-', 48)];
            foreach ($sumExp['rows'] as $f => $r) {
                $lines[] = sprintf('%-3s  %-5s  %s', (int) (isset($r['score']) ? $r['score'] : 0), '', (string) (isset($r['title']) ? $r['title'] : $f));
                $lines[] = '      文件：' . $f;
                foreach (isset($r['items']) ? $r['items'] : [] as $it) {
                    $lines[] = '      [' . ((isset($it['status']) ? $it['status'] : '') === 'pass' ? '✓' : ((isset($it['status']) ? $it['status'] : '') === 'warn' ? '⚠' : '✗')) . '] ' . (string) (isset($it['label']) ? $it['label'] : '') . '：' . (string) (isset($it['message']) ? $it['message'] : '');
                }
            }
            // B9：追加全站问题清单（完整，不受页面展示 20 条限制）
            $issuesRep = seoLoadIssues();
            if (!empty($issuesRep['total'])) {
                $lines[] = str_repeat('=', 48);
                $lines[] = '全站问题清单：❌ ' . (int) $issuesRep['errors'] . ' 项需完善 / ⚠️ ' . (int) $issuesRep['warns'] . ' 项建议';
                $lines[] = str_repeat('-', 48);
                $n = 0;
                foreach (isset($issuesRep['issues']) ? $issuesRep['issues'] : [] as $is) {
                    $n++;
                    $lines[] = sprintf('%02d. [%s] %s', $n, (isset($is['severity']) ? $is['severity'] : '') === 'error' ? '需完善' : '建议', (string) (isset($is['category']) ? $is['category'] : ''));
                    $lines[] = '    页面：' . (string) (isset($is['title']) ? $is['title'] : '') . '（' . (string) (isset($is['file']) ? $is['file'] : '') . '）';
                    $lines[] = '    原因：' . (string) (isset($is['reason']) ? $is['reason'] : '');
                    $lines[] = '    建议：' . (string) (isset($is['suggest']) ? $is['suggest'] : '');
                }
            }
            $reportText = implode("\n", $lines) . "\n";
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=utf-8');
                header('Content-Disposition: attachment; filename="seo-report-' . date('Ymd') . '.txt"');
            }
            echo $reportText;
            exit;
        case 'save_page_geo_fields':
            $file = (string) (isset($_POST['file']) ? $_POST['file'] : '');
            if ($file !== '' && FileWriter::exists('content', $file)) {
                $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
                $meta = $doc['meta'];
                $meta['geo_service_area'] = trim((string) (isset($_POST['geo_service_area']) ? $_POST['geo_service_area'] : ''));
                $meta['geo_keywords'] = trim((string) (isset($_POST['geo_keywords']) ? $_POST['geo_keywords'] : ''));
                $meta['geo_region_tag'] = trim((string) (isset($_POST['geo_region_tag']) ? $_POST['geo_region_tag'] : ''));
                $meta['geo_hide_from_llms'] = isset($_POST['geo_hide_from_llms']);
                FileWriter::write('content', $file, MarkdownFrontmatter::build($meta, $doc['body']));
                Cache::clear();
                go('index.php?a=edit&file=' . urlencode($file) . '&ok=geo_saved');
            }
            go('index.php?a=content&err=geo');
        case 'ai_geo_suggest':
            $opts = isset($_POST['geo_opts']) ? $_POST['geo_opts'] : [];
            $opts = is_array($opts) ? array_map('strval', $opts) : [];
            $client = AIClient::fromConfig($config);
            if (!$client->available()) {
                go('index.php?a=ai&err=ai_off');
            }
            $draft = ['time' => date('Y-m-d H:i:s'), 'opts' => $opts, 'error' => null, 'data' => null];
            try {
                $text = $client->generate(geoOptimizePrompt($site, $opts));
                $parsed = extractJsonObject($text);
                if ($parsed) {
                    $draft['data'] = $parsed;
                    $draft['raw'] = $text;
                } else {
                    $draft['error'] = 'AI 返回格式无法解析，请重试';
                    $draft['raw'] = $text;
                }
            } catch (\Exception $ex) {
                $draft['error'] = $ex->getMessage();
            }
            saveGeoDraft($draft);
            go('index.php?a=ai&ok=geo_suggest&tab=geo');
        case 'ai_geo_accept':
            $d = geoDraft();
            $accepted = 0;
            if (!empty($d['data']) && is_array($d['data'])) {
                // 采纳全局 site 字段更新（白名单，仅 GEO 字段）
                if (!empty($d['data']['site']) && is_array($d['data']['site'])) {
                    $newSite = $site;
                    $co = $newSite['company'];
                    $su = $d['data']['site'];
                    foreach (['credit_code', 'province', 'postal_code', 'country', 'service_area'] as $k) {
                        if (isset($su[$k]) && trim((string) $su[$k]) !== '') {
                            $co[$k] = trim((string) $su[$k]);
                        }
                    }
                    // 自由文本行业名按规则归入 GB/T 4754 标准门类，避免与下拉选项错位
                    if (isset($su['industry']) && trim((string) $su['industry']) !== '') {
                        $co['industry'] = \Mini\Rules::normalizeIndustry(trim((string) $su['industry']));
                    }
                    if (!empty($su['geo']) && is_array($su['geo'])) {
                        foreach (['lat', 'lng'] as $k) {
                            if (isset($su['geo'][$k]) && preg_match('/^-?\d{1,3}\.\d{1,8}$/', trim((string) $su['geo'][$k]))) {
                                $co['geo'][$k] = trim((string) $su['geo'][$k]);
                            }
                        }
                    }
                    $newSite['company'] = $co;
                    $config->set('site', $newSite);
                    $site = $newSite;
                    $accepted++;
                }
                // 采纳单页字段更新（白名单，仅 3 个 geo_* 文本字段）
                if (!empty($d['data']['pages']) && is_array($d['data']['pages'])) {
                    foreach ($d['data']['pages'] as $pu) {
                        $slug = (string) (isset($pu['slug']) ? $pu['slug'] : '');
                        if ($slug === '' || empty($pu['updates']) || !is_array($pu['updates'])) {
                            continue;
                        }
                        $target = null;
                        foreach ($index as $en) {
                            if ((isset($en['slug']) ? $en['slug'] : '') === $slug) {
                                $target = $en['file'];
                                break;
                            }
                        }
                        if (!$target) {
                            continue;
                        }
                        $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $target));
                        $meta = $doc['meta'];
                        foreach (['geo_service_area', 'geo_keywords', 'geo_region_tag'] as $k) {
                            if (isset($pu['updates'][$k]) && trim((string) $pu['updates'][$k]) !== '') {
                                $meta[$k] = trim((string) $pu['updates'][$k]);
                            }
                        }
                        FileWriter::write('content', $target, MarkdownFrontmatter::build($meta, $doc['body']));
                        $accepted++;
                    }
                }
                Cache::clear();
                saveGeoDraft([]);
                go('index.php?a=ai&ok=geo_accept&n=' . $accepted);
            }
            go('index.php?a=ai&err=geo_accept');
        case 'geo_draft_clear':
            saveGeoDraft([]);
            go('index.php?a=ai&ok=geo_reject');
        case 'scan':
            // 分批扫描接口只允许页面内 AJAX 调用；旧版缓存页面直接原生 POST 时不允许吐裸 JSON
            if (strtolower((string) (isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '')) !== 'xmlhttprequest') {
                go('index.php?a=migrate&err=stale_page');
            }
            $url = trim((string) (isset($_POST['url']) ? $_POST['url'] : ''));
            $maxPages = max(1, min(100, (int) (isset($_POST['max_pages']) ? $_POST['max_pages'] : 30)));
            $depth = max(0, min(5, (int) (isset($_POST['depth']) ? $_POST['depth'] : 3)));
            $speed = in_array(isset($_POST['speed']) ? $_POST['speed'] : 'normal', ['normal', 'slow', 'slower'], true) ? (string) $_POST['speed'] : 'normal';
            $respectRobots = !empty($_POST['respect_robots']);
            $scanMode = in_array(isset($_POST['scan_mode']) ? $_POST['scan_mode'] : 'crawl', ['crawl', 'sitemap'], true) ? (string) $_POST['scan_mode'] : 'crawl';
            $init = scanFetcherInit($url, $maxPages, $depth, $speed, $respectRobots, $scanMode);
            if (!$init['ok']) {
                jsonOut(['ok' => false, 'error' => $init['error']]);
            }
            $fetcher = $init['fetcher'];
            $fetcher->config['timeout_connect'] = 6;
            $fetcher->config['timeout_total'] = 10;
            $fetcher->config['max_retries'] = 1;
            FileWriter::writeJson('temp', 'scan_state.json', ['state' => $fetcher->exportState(), 'url' => $url, 'mode' => $scanMode, 'speed' => $speed, 'discover_links' => $scanMode !== 'sitemap', 'per_step' => $speed === 'slower' ? 1 : ($speed === 'slow' ? 2 : 3), 'started_at' => date('Y-m-d H:i:s')]);
            jsonOut(['ok' => true, 'done' => false, 'fetched' => 0, 'total' => $maxPages]);
        case 'scan_step':
            if (strtolower((string) (isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '')) !== 'xmlhttprequest') {
                go('index.php?a=migrate&err=stale_page');
            }
            $saved = json_decode(FileWriter::read('temp', 'scan_state.json'), true);
            if (!is_array($saved) || !is_array(isset($saved['state']) ? $saved['state'] : null)) {
                jsonOut(['ok' => false, 'error' => '没有进行中的扫描任务，请重新开始扫描']);
            }
            $fetcher = new WebFetcher();
            $fetcher->importState($saved['state']);
            $perStep = max(1, min(5, (int) (isset($saved['per_step']) ? $saved['per_step'] : 2)));
            $fetchReport = $fetcher->run(!empty($saved['discover_links']), 6.0, $perStep);
            $total = (int) $fetcher->config['max_pages'];
            $done = !empty($fetchReport['completed']) || empty($fetcher->queue) || $fetcher->pageCount >= $total;
            if (!$done) {
                $saved['state'] = $fetcher->exportState();
                FileWriter::writeJson('temp', 'scan_state.json', $saved);
                jsonOut(['ok' => true, 'done' => false, 'fetched' => $fetcher->pageCount, 'total' => $total, 'queue' => count($fetcher->queue)]);
            }
            $res = finalizeScan($fetchReport, (string) (isset($saved['url']) ? $saved['url'] : ''), (string) (isset($saved['mode']) ? $saved['mode'] : 'crawl'), (string) (isset($saved['speed']) ? $saved['speed'] : 'normal'));
            FileWriter::writeJson('scan', 'extracted.json', $res['extracted']);
            FileWriter::writeJson('scan', 'report.json', $res['report']);
            FileWriter::delete('temp', 'scan_state.json');
            jsonOut(['ok' => true, 'done' => true, 'fetched' => $res['report']['pages_extracted'], 'total' => $total, 'redirect' => 'index.php?a=migrate&ok=scan&n=' . $res['report']['pages_extracted']]);
        case 'migrate_import':
            // 服务端护栏：绕过前端 JS 直接 POST 也必须带覆盖确认，防止误清空内容库
            if (empty($_POST['confirm_overwrite'])) {
                go('index.php?a=migrate&err=confirm');
            }
            $imp = importScannedContent(!empty($_POST['keep_existing']));
            if (empty($imp['ok'])) {
                go('index.php?a=migrate&err=import');
            }
            $built = buildStaticSite($site);
            go('index.php?a=migrate&ok=import&n=' . (int) $imp['count'] . '&b=' . urlencode((string) $imp['backup']) . '&p=' . (int) $built);
        case 'migrate_build':
            $built = buildStaticSite($site);
            go('index.php?a=migrate&ok=build&n=' . $built);
        // ===== Unsplash 图库（AJAX，失败只返回错误 JSON，不中断编辑） =====
        case 'unsplash_search':
            $uClient = \Mini\UnsplashClient::fromConfig($config);
            jsonOut($uClient->search((string) (isset($_POST['keyword']) ? $_POST['keyword'] : ''), (int) (isset($_POST['page']) ? $_POST['page'] : 1)));
            break;
        case 'unsplash_download':
            $uClient = \Mini\UnsplashClient::fromConfig($config);
            if (!$uClient->enabled()) {
                jsonOut(['ok' => false, 'error' => 'Unsplash 未配置或未启用']);
            }
            $raw = trim((string) (isset($_POST['raw']) ? $_POST['raw'] : ''));
            // 只接受 Unsplash 官方图片 CDN，杜绝 SSRF / 任意 URL 下载
            if (!preg_match('#^https://images\.unsplash\.com/#i', $raw)) {
                jsonOut(['ok' => false, 'error' => '非法图片地址']);
            }
            $photo = ['id' => trim((string) (isset($_POST['id']) ? $_POST['id'] : '')), 'raw' => $raw, 'alt' => (string) (isset($_POST['alt']) ? $_POST['alt'] : ''), 'author' => (string) (isset($_POST['author']) ? $_POST['author'] : ''), 'author_url' => (string) (isset($_POST['author_url']) ? $_POST['author_url'] : '')];
            $entry = $uClient->downloadAndSave($photo, (string) (isset($_POST['keyword']) ? $_POST['keyword'] : ''), $site);
            jsonOut($entry ? ['ok' => true, 'item' => $entry] : ['ok' => false, 'error' => '图片下载失败，请稍后重试']);
            break;
        // ===== 旧站内容映射 → 草稿 → 人工发布 =====
        case 'map_analyze':
            $ext = json_decode(FileWriter::read('scan', 'extracted.json'), true) ? json_decode(FileWriter::read('scan', 'extracted.json'), true) : [];
            $mapper = \Mini\ContentMapper::fromConfig($config);
            $mapped = $mapper->analyzeAndMap(is_array(isset($ext['pages']) ? $ext['pages'] : null) ? $ext['pages'] : []);
            FileWriter::writeJson('temp', 'mapping.json', $mapped);
            go('index.php?a=migrate&ok=map&n=' . count($mapped));
        case 'map_write_draft':
            $mapped = json_decode(FileWriter::read('temp', 'mapping.json'), true) ? json_decode(FileWriter::read('temp', 'mapping.json'), true) : [];
            $sel = array_map('intval', (array) (isset($_POST['selected']) ? $_POST['selected'] : []));
            $items = [];
            foreach ($sel as $i) {
                if (is_array($mapped) && isset($mapped[$i]) && is_array($mapped[$i])) {
                    $mapped[$i]['accepted'] = true;
                    $items[] = $mapped[$i];
                }
            }
            if (!$items) {
                go('index.php?a=migrate&err=nosel');
            }
            $r = \Mini\ContentMapper::fromConfig($config)->writeToDraft($items);
            go('index.php?a=migrate&ok=draft&s=' . count($r['success']) . '&k=' . count($r['skipped']) . '&f=' . count($r['failed']));
        // ===== AI 从零生成案例/动态 → 草稿（人工审核后发布）=====
        case 'ai_gen_draft':
            $gKind = (string) (isset($_POST['kind']) ? $_POST['kind'] : 'article');
            $gCount = (int) (isset($_POST['count']) ? $_POST['count'] : 3);
            $gMapper = \Mini\ContentMapper::fromConfig($config);
            if (!$gMapper) {
                go('index.php?a=content&tab=drafts&err=aigen');
            }
            $gRes = $gMapper->generateDrafts($gKind, $gCount, $site);
            $gOk = count($gRes['success']);
            $gFail = count($gRes['failed']);
            if ($gOk === 0) {
                go('index.php?a=content&tab=drafts&err=aigen&m=' . urlencode(isset($gRes['failed'][0]['error']) ? $gRes['failed'][0]['error'] : '未生成任何内容'));
            }
            go('index.php?a=content&tab=drafts&ok=aigen&n=' . $gOk . ($gFail ? '&f=' . $gFail : ''));
        case 'draft_publish':
            $r = \Mini\ContentMapper::fromConfig($config)->publishDraft((string) (isset($_POST['name']) ? $_POST['name'] : ''), !empty($_POST['confirm_overwrite']));
            if ($r['ok']) {
                go('index.php?a=content&tab=drafts&ok=published');
            }
            go('index.php?a=content&tab=drafts&err=' . (!empty($r['needs_review']) ? 'review' : 'publish'));
        case 'draft_save':
            $mapper = \Mini\ContentMapper::fromConfig($config);
            $okSave = $mapper->updateDraft((string) (isset($_POST['name']) ? $_POST['name'] : ''), (string) (isset($_POST['body']) ? $_POST['body'] : ''));
            go('index.php?a=content&tab=drafts&' . ($okSave ? 'ok=draftsaved' : 'err=draftsave'));
        case 'draft_delete':
            \Mini\ContentMapper::fromConfig($config)->deleteDraft((string) (isset($_POST['name']) ? $_POST['name'] : ''));
            go('index.php?a=content&tab=drafts&ok=draftdeleted');
        // ===== 内容智能采集（AJAX，JSON 响应） =====
        case 'collect_start':
            $cs = new CollectService($config);
            jsonOut($cs->start((string) (isset($_POST['url']) ? $_POST['url'] : ''), $_POST));
            break;
        case 'collect_step':
            $cs = new CollectService($config);
            jsonOut($cs->step((int) (isset($_POST['batch']) ? $_POST['batch'] : 3)));
            break;
        case 'collect_status':
            $cs = new CollectService($config);
            $j = $cs->job();
            jsonOut(['ok' => true, 'status' => $j['status'], 'progress' => $j['progress'], 'summary' => $j['summary'], 'items' => $j['items'], 'source_url' => $j['source_url'], 'site_name' => isset($j['site_name']) ? $j['site_name'] : '', 'geo_info' => isset($j['geo_info']) ? $j['geo_info'] : [], 'geo_applied' => isset($j['geo_applied']) ? $j['geo_applied'] : []]);
            break;
        case 'collect_confirm':
            // 吞掉底层写入可能抛出的意外 Warning，保证响应是纯 JSON（否则前端 r.json() 解析失败）
            ob_start();
            $cs = new CollectService($config);
            $mode = (isset($_POST['publish_mode']) ? $_POST['publish_mode'] : 'publish') === 'draft' ? 'draft' : 'publish';
            $__confirmResult = $cs->confirm($mode);
            ob_end_clean();
            jsonOut($__confirmResult);
            break;
        case 'collect_manual':
            $cs = new CollectService($config);
            jsonOut($cs->addManual((string) (isset($_POST['url']) ? $_POST['url'] : ''), (string) (isset($_POST['title']) ? $_POST['title'] : ''), (string) (isset($_POST['body']) ? $_POST['body'] : ''), (string) (isset($_POST['type']) ? $_POST['type'] : 'page')));
            break;
        case 'collect_item_delete':
            $cs = new CollectService($config);
            $cs->deleteItem((int) (isset($_POST['idx']) ? $_POST['idx'] : -1));
            jsonOut(['ok' => true]);
            break;
        case 'collect_item_update':
            $cs = new CollectService($config);
            $cs->updateItem((int) (isset($_POST['idx']) ? $_POST['idx'] : -1), $_POST);
            jsonOut(['ok' => true]);
            break;
        case 'collect_reset':
            $cs = new CollectService($config);
            $cs->reset();
            jsonOut(['ok' => true]);
            break;
        case 'logout':
            session_destroy();
            go('login.php');
    }
}
// 首页文案按字段输出，解析成正常 markdown 正文，避免把字段名写进页面
function parseHomeCopy($text)
{
    $lines = preg_split('/\r?\n/', (string) $text);
    $f = ['hero_headline' => '', 'hero_subtitle' => '', 'about_title' => '', 'about_content' => '', 'faq_list' => ''];
    $key = '';
    foreach ($lines as $line) {
        if (preg_match('/^\s*(hero_headline|hero_subtitle|about_title|about_content|faq_list)\s*:\s*(.*)$/i', $line, $m)) {
            $key = strtolower($m[1]);
            $f[$key] = trim($m[2]);
        } elseif ($key !== '') {
            $f[$key] .= "\n" . trim($line);
        }
    }
    // 没有任何字段标记，说明本来就是普通正文，原样返回
    if (implode('', $f) === '') {
        return trim((string) $text);
    }
    $out = [];
    if ($f['about_title'] !== '') {
        $out[] = '## ' . $f['about_title'];
    }
    if ($f['about_content'] !== '') {
        $out[] = $f['about_content'];
    }
    if ($f['faq_list'] !== '') {
        $faq = $f['faq_list'];
        if (substr($faq, 0, 1) === '<') {
            $out[] = $faq;
        } else {
            $items = [];
            foreach (preg_split('/\r?\n/', $faq) as $fl) {
                $fl = trim($fl);
                if ($fl === '') {
                    continue;
                }
                if (preg_match('/^(?:[-*]\s*)?Q\s*:\s*(.+?)\s*A\s*:\s*(.+)$/i', $fl, $m)) {
                    $items[] = '- **问：' . trim($m[1]) . '** 答：' . trim($m[2]);
                } else {
                    $items[] = $fl;
                }
            }
            if ($items) {
                $out[] = implode("\n", $items);
            }
        }
    }
    return implode("\n\n", $out);
}
// ---- 内置 Prompt（后台不可编辑）----
function aiPrompt($type, $site, $title)
{
    $co = $site['company'];
    $base = "公司名称：{$co['name']}\n行业：{$co['industry']}\n主营：{$co['description']}\n联系方式：{$co['phone']} {$co['address']}\n";
    if ($type === 'home') {
        return "你是网站文案专家。根据以下信息，生成企业网站首页文案：\n{$base}\n输出格式：\nhero_headline: 主标题\nhero_subtitle: 副标题\nabout_title: 关于我们标题\nabout_content: 关于我们正文（3-5行）\nfaq_list: 3-5个常见问题，每行 Q: xxx A: xxx\n语言简洁专业，避免夸大。正文格式严格遵守下方系统规则。";
    }
    if ($type === 'faq') {
        return "为以下企业生成 5 个常见问答：\n{$base}\n每行严格按 Q: 问题 与 A: 回答 的格式输出。";
    }
    if ($type === 'product' || $type === 'service') {
        return "为产品/服务「{$title}」生成详情页文案：\n{$base}\n输出正文：产品概述、核心特点（列表）、应用场景，用 h2 分段。简洁专业，不夸大。";
    }
    return "为页面「{$title}」生成网站正文文案：\n{$base}\n输出规范 HTML 片段，包含 h2 小标题与要点列表，简洁专业，不夸大。";
}
// ====================== 页面 SEO 健康度（P1）辅助函数 ======================
/** 全站页面评分表：file => ['score'=>int, 'items'=>[...], 'time'=>string] */
function seoLoadScores()
{
    $d = json_decode(FileWriter::read('temp', 'seo_scores.json'), true);
    return is_array($d) ? $d : [];
}
/** 保存单页评分（仅更新该项，不影响其它页面） */
function seoSaveScore($file, $report)
{
    $all = seoLoadScores();
    $all[$file] = ['score' => (int) (isset($report['score']) ? $report['score'] : 0), 'items' => isset($report['items']) ? $report['items'] : [], 'time' => date('Y-m-d H:i:s')];
    FileWriter::writeJson('temp', 'seo_scores.json', $all);
}
/**
 * 扫描全部内容页并重算评分（控制台「一键全站体检」用）
 * 返回 ['total'=>int, 'scanned'=>int, 'avg'=>int, 'items'=>[...]]
 */
function seoScanAll($index, $site)
{
    $all = [];
    foreach ($index as $en) {
        $file = (string) (isset($en['file']) ? $en['file'] : '');
        if ($file === '') {
            continue;
        }
        $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
        $report = SeoAudit::audit($doc['meta'], $doc['body'], $site);
        $all[$file] = ['score' => (int) $report['score'], 'items' => $report['items'], 'title' => (string) (isset($doc['meta']['title']) ? $doc['meta']['title'] : ''), 'type' => (string) (isset($doc['meta']['type']) ? $doc['meta']['type'] : 'page'), 'time' => date('Y-m-d H:i:s')];
    }
    FileWriter::writeJson('temp', 'seo_scores.json', $all);
    // B9：顺带生成全站问题清单
    seoRebuildIssues($site);
    return seoScoreSummary($all);
}
/**
 * B9：从内容索引重建全站 SEO 问题清单，存 temp/seo_issues.json。
 * 单独成函数，便于单页保存后也能增量刷新。
 */
function seoRebuildIssues($site)
{
    $index = Cache::index();
    $pages = [];
    foreach ($index as $en) {
        $file = (string) (isset($en['file']) ? $en['file'] : '');
        if ($file === '') {
            continue;
        }
        $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
        $pages[] = ['file' => $file, 'meta' => $doc['meta'], 'body' => $doc['body']];
    }
    $result = \Mini\SeoAudit::siteIssues($pages, $site);
    FileWriter::writeJson('temp', 'seo_issues.json', $result);
    return $result;
}
/** 汇总评分表：平均分 / 分布 / 待优化页面 */
function seoScoreSummary($all)
{
    $scores = array_map(static function ($r) {
        return (int) (isset($r['score']) ? $r['score'] : 0);
    }, $all);
    $total = count($scores);
    $avg = $total > 0 ? (int) round(array_sum($scores) / $total) : 0;
    $good = 0;
    $warn = 0;
    $bad = 0;
    foreach ($scores as $s) {
        if ($s >= 80) {
            $good++;
        } elseif ($s >= 60) {
            $warn++;
        } else {
            $bad++;
        }
    }
    // 分数低的排前面，便于逐条优化
    $rows = $all;
    uasort($rows, static function ($a, $b) {
        return ($__sp56_a_10 = isset($a['score']) ? $a['score'] : 0) === ($__sp56_b_11 = isset($b['score']) ? $b['score'] : 0) ? 0 : ($__sp56_a_10 < $__sp56_b_11 ? -1 : 1);
    });
    return ['total' => $total, 'avg' => $avg, 'good' => $good, 'warn' => $warn, 'bad' => $bad, 'rows' => $rows];
}
/** B9：加载全站 SEO 问题清单 */
function seoLoadIssues()
{
    $d = json_decode(FileWriter::read('temp', 'seo_issues.json'), true);
    return is_array($d) ? $d : ['issues' => [], 'total' => 0, 'errors' => 0, 'warns' => 0, 'pages' => 0];
}
/** 问题文案里的设置入口转为链接 */
function issueTextWithLinks($text)
{
    $text = e($text);
    $label = '设置 → GEO 基础信息';
    if (strpos($text, $label) === false) {
        return $text;
    }
    $link = '<a class="text-blue-600 hover:underline" href="index.php?a=settings&amp;tab=geo">' . $label . '</a>';
    return str_replace($label, $link, $text);
}
/** GEO 草稿读写（storage/temp/geo_ai_draft.json） */
function geoDraft()
{
    $raw = FileWriter::read('temp', 'geo_ai_draft.json');
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}
function saveGeoDraft($d)
{
    FileWriter::writeJson('temp', 'geo_ai_draft.json', $d);
}
/** GEO 体检：按 site.json 计算 8 项状态与分数（纯本地，无需 AI） */
function geoHealth($site)
{
    $co = isset($site['company']) ? $site['company'] : [];
    $geo = isset($co['geo']) ? $co['geo'] : [];
    $defs = ['company_name' => ['公司名称', isset($co['name']) ? $co['name'] : ''], 'credit_code' => ['统一社会信用代码', isset($co['credit_code']) ? $co['credit_code'] : ''], 'address' => ['详细地址', isset($co['address']) ? $co['address'] : ''], 'city' => ['所在城市', isset($co['city']) ? $co['city'] : ''], 'postal_code' => ['邮编', isset($co['postal_code']) ? $co['postal_code'] : ''], 'phone' => ['联系电话', isset($co['phone']) ? $co['phone'] : ''], 'geo_coords' => ['经纬度', (isset($geo['lat']) ? $geo['lat'] : '') !== '' && (isset($geo['lng']) ? $geo['lng'] : '') !== '' ? 'set' : ''], 'service_area' => ['服务区域', isset($co['service_area']) ? $co['service_area'] : '']];
    $items = [];
    $issues = [];
    $suggestions = [];
    $score = 0;
    foreach ($defs as $key => list($label, $value)) {
        $val = trim((string) $value);
        // 经纬度格式可疑 → warning
        $status = $val !== '' ? 'ok' : 'missing';
        if ($key === 'geo_coords' && $val !== '') {
            $lat = (string) (isset($geo['lat']) ? $geo['lat'] : '');
            $lng = (string) (isset($geo['lng']) ? $geo['lng'] : '');
            if (!preg_match('/^-?\d{1,3}\.\d{1,8}$/', $lat) || !preg_match('/^-?\d{1,3}\.\d{1,8}$/', $lng)) {
                $status = 'warning';
            }
        }
        $items[] = ['key' => $key, 'label' => $label, 'value' => $val === 'set' ? (isset($geo['lat']) ? $geo['lat'] : '') . ', ' . (isset($geo['lng']) ? $geo['lng'] : '') : $val, 'status' => $status];
        if ($status === 'ok') {
            $score += 100;
        }
        if ($status === 'warning') {
            $score += 50;
            $issues[] = $label . '格式可疑，请核对';
        }
        if ($status === 'missing') {
            $issues[] = $label . '缺失';
            $suggestions[$key] = geoMissingSuggestion($key, $site);
        }
    }
    $score = (int) round($score / count($defs));
    return ['generated_at' => date('Y-m-d H:i:s'), 'score' => $score, 'items' => $items, 'issues' => $issues, 'suggestions' => $suggestions];
}
/** 缺失项的补全建议（不编造隐私信息，只给方向） */
function geoMissingSuggestion($key, $site)
{
    $co = isset($site['company']) ? $site['company'] : [];
    switch ($key) {
        case 'credit_code':
            return '如有营业执照，请填写18位统一社会信用代码（可选，用于企业结构化标识）';
        case 'postal_code':
            return '请填写2位或6位邮政编码（如 200000）';
        case 'geo_coords':
            return '请在地图（如高德/百度）查询 ' . ((isset($co['city']) ? $co['city'] : '') ? isset($co['city']) ? $co['city'] : '' : '公司所在城市') . ' 的坐标后填写（WGS84），标注值需人工核对';
        case 'address':
            return '建议按「省-市-区-街道门牌」补全详细地址';
        case 'service_area':
            return '建议按实际业务覆盖填写，如「华东,华南,全国」，逗号分隔';
        default:
            return '请补全「' . $key . '」信息';
    }
}
/** GEO 体检分析 Prompt（固定，后台不可编辑） */
function geoAuditPrompt($site)
{
    $co = isset($site['company']) ? $site['company'] : [];
    $geo = isset($co['geo']) ? $co['geo'] : [];
    return "你是本地SEO与GEO结构化信息审计助手。请检查以下站点信息，评估完整性并给出补全建议：\n\n" . "【当前信息】\n公司名称：" . (isset($co['name']) ? $co['name'] : '') . "\n统一社会信用代码：" . (isset($co['credit_code']) ? $co['credit_code'] : '') . "\n地址：" . (isset($co['address']) ? $co['address'] : '') . "\n城市：" . (isset($co['city']) ? $co['city'] : '') . "\n邮编：" . (isset($co['postal_code']) ? $co['postal_code'] : '') . "\n电话：" . (isset($co['phone']) ? $co['phone'] : '') . "\n邮箱：" . (isset($co['email']) ? $co['email'] : '') . "\n行业：" . (isset($co['industry']) ? $co['industry'] : '') . "\n服务区域：" . (isset($co['service_area']) ? $co['service_area'] : '') . "\n经纬度：" . (isset($geo['lat']) ? $geo['lat'] : '') . ',' . (isset($geo['lng']) ? $geo['lng'] : '') . "\n\n" . "【输出要求】\n- 逐项标注：完整/缺失/格式可疑\n- 仅基于已有信息推断，不编造虚假内容\n" . "- 地址不完整时给出\"省-市-区-街道\"补全建议\n- 经纬度缺失时根据城市给出建议坐标（标注为\"建议值，请人工核对\"）\n" . "- 服务区域过窄时建议扩展至周边城市\n- 输出JSON：{\"score\":整数,\"issues\":[{\"field,status,message,suggestion}]}";
}
/** GEO 专项优化 Prompt（固定，后台不可编辑） */
function geoOptimizePrompt($site, $opts)
{
    global $index;
    $co = isset($site['company']) ? $site['company'] : [];
    $pages = [];
    foreach ($index as $en) {
        $pages[] = (isset($en['title']) ? $en['title'] : (isset($en['slug']) ? $en['slug'] : '')) . '(' . (isset($en['type']) ? $en['type'] : '') . ')';
    }
    $taskMap = ['contact' => '1. 补全规范：地址格式、邮编、经纬度（城市匹配）', 'service_area' => '2. 细化服务区域：基于业务合理扩展周边，不过度夸大', 'llms' => '4. 优化llms.txt描述：简洁包含地区+主营+服务范围', 'jsonld' => '5. 增强JSON-LD：补充serviceArea/areaServed/geo坐标字段', 'keywords' => '3. 生成行业关键词：结合业务+城市，如"上海食品机械、江苏包装设备"', 'region_tag' => '6. 页面地区标签：统一风格，如"上海·江苏 上门服务"'];
    $tasks = [];
    foreach ($taskMap as $k => $line) {
        if (in_array($k, $opts, true)) {
            $tasks[] = $line;
        }
    }
    if (!$tasks) {
        $tasks = array_values($taskMap);
    }
    return "你是企业本地信息优化助手。基于以下现有内容，补全并规范GEO相关字段，保持真实可信，不确定标注\"建议核对\"：\n\n" . "【站点基础】\n公司：" . (isset($co['name']) ? $co['name'] : '') . "\n行业：" . (isset($co['industry']) ? $co['industry'] : '') . "\n地址：" . (isset($co['address']) ? $co['address'] : '') . "\n电话：" . (isset($co['phone']) ? $co['phone'] : '') . "\n当前服务区域：" . (isset($co['service_area']) ? $co['service_area'] : '') . "\n\n" . "【各页面现有内容摘要】\n" . implode('、', $pages) . "\n\n" . "【优化任务】\n" . implode("\n", $tasks) . "\n\n" . "【输出格式】\n{\"site\":{全局GEO字段更新},\"pages\":[{\"slug\":\"xxx\",\"updates\":{\"geo_service_area\":\"\",\"geo_keywords\":\"\",\"geo_region_tag\":\"\"},\"note\":\"需人工核对/已确认\"}],\"llms_updated\":\"新描述文本\",\"notes\":[\"不确定项请人工核对\"]}\n\n" . \Mini\Rules::industryPrompt() . "\n" . "【重要约束】\n- 绝不编造公司全称、电话、详细地址等真实隐私信息\n- 仅建议，不直接修改；所有更新显示差异等待人工确认\n- 原有已填写值不建议覆盖，除非明显格式错误";
}
/** 从 AI 返回文本中提取第一个 JSON 对象（容容错：去 ```json 包裹） */
function extractJsonObject($text)
{
    $text = ($__cg56_12 = preg_replace('/```(?:json)?/i', '', $text)) !== null ? $__cg56_12 : $text;
    if (preg_match('/\{.*\}/s', $text, $m)) {
        $d = json_decode($m[0], true);
        return is_array($d) ? $d : null;
    }
    return null;
}
/** 旧站扫描 GEO 增强 Prompt（迁移报告用） */
function geoScanPrompt()
{
    return "从以下旧站提取内容中，识别并结构化GEO信息：\n- 公司全称、统一社会信用代码（如有）\n- 省、市、区、街道完整地址\n" . "- 联系电话、邮箱\n- 服务地区/覆盖范围\n- 地理位置描述，推断经纬度（标注\"建议核对\"）\n\n输出JSON：提取值+置信度+缺失项清单+补全建议";
}
// ---- 旧站扫描：WebFetcher 抓取 + 本地 DOM 解析（只读 HTTP）----
/**
 * 用 WebFetcher 抓取公开 HTML（UA轮换/robots/退避重试/链接发现），
 * 再用 DOMDocument 把每个成功页面解析为 pages + contacts。
 * 保持 extracted/report 既有字段契约不变，下游 buildStaticSite/UI 无需改动。
 */
/** 初始化旧站扫描器；分批执行与一次性调用共用 */
function scanFetcherInit($url, $maxPages, $depth, $speed, $respectRobots, $mode)
{
    $emptyReport = function ($issues) use ($url, $mode) {
        return ['source_url' => $url, 'scan_time' => date('Y-m-d H:i:s'), 'pages_found' => 0, 'pages_extracted' => 0, 'issues' => $issues, 'recommendations' => [], 'geo_complete' => false, 'missing_fields' => [], 'success' => 0, 'failed' => 0, 'skipped' => 0, 'failed_list' => [], 'skipped_list' => [], 'base_host' => '', 'speed_mode' => 'normal', 'scan_mode' => $mode, 'sitemap_url' => '', 'sitemap_urls_found' => 0];
    };
    if (!preg_match('#^https?://#i', $url)) {
        return ['ok' => false, 'fetcher' => null, 'error' => 'URL 必须以 http/https 开头', 'empty_report' => $emptyReport(['URL 必须以 http/https 开头'])];
    }
    $fetcher = new WebFetcher();
    $fetcher->config['max_pages'] = $maxPages;
    $fetcher->config['max_depth'] = $depth;
    $fetcher->config['respect_robots'] = $respectRobots;
    $fetcher->scanMode = $mode;
    $fetcher->setSpeedMode($speed);
    if (!$fetcher->init($url)) {
        return ['ok' => false, 'fetcher' => null, 'error' => 'URL 格式无效，无法解析主机', 'empty_report' => $emptyReport(['URL 格式无效，无法解析主机'])];
    }
    if ($mode === 'sitemap') {
        // 起始 URL 本身是 sitemap 文件时，不当页面抓
        $startPath = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('/\.(xml|gz)(\?|$)/i', $startPath)) {
            $fetcher->queue = [];
        }
        $sitemapUrls = $fetcher->loadSitemapUrls($url);
        if (empty($sitemapUrls)) {
            $msg = '未找到可用 sitemap：已尝试 robots.txt 声明与 /sitemap.xml 等常见路径';
            return ['ok' => false, 'fetcher' => null, 'error' => $msg, 'empty_report' => $emptyReport([$msg])];
        }
        $fetcher->enqueueUrls($sitemapUrls);
    }
    return ['ok' => true, 'fetcher' => $fetcher, 'error' => '', 'empty_report' => null];
}
function scanSite($url, $maxPages, $depth, $speed = 'normal', $respectRobots = true, $mode = 'crawl')
{
    $init = scanFetcherInit($url, $maxPages, $depth, $speed, $respectRobots, $mode);
    if (!$init['ok']) {
        return ['extracted' => ['pages' => [], 'contacts' => ['phone' => '', 'email' => '', 'address' => ''], 'structure' => []], 'report' => $init['empty_report']];
    }
    // sitemap 模式关闭链接发现，只抓清单 URL；crawl 模式维持原行为
    $fetchReport = $init['fetcher']->run($mode !== 'sitemap');
    return finalizeScan($fetchReport, $url, $mode, $speed);
}
function finalizeScan($fetchReport, $url, $mode, $speed)
{
    $out = ['pages' => [], 'contacts' => ['phone' => '', 'email' => '', 'address' => ''], 'structure' => []];
    $rawDir = \Mini\Loader::root() . '/storage/scan/raw';
    if (!is_dir($rawDir)) {
        mkdir($rawDir, 0775, true);
    }
    // 逐页解析 WebFetcher 抓回的 HTML（内容提取逻辑与原版一致）
    foreach ($fetchReport['results'] as $r) {
        $cur = (string) (isset($r['url']) ? $r['url'] : '');
        $html = (string) (isset($r['content']) ? $r['content'] : '');
        if ($cur === '' || $html === '') {
            continue;
        }
        FileWriter::write('scan', 'raw/' . md5($cur) . '.html', $html);
        $dom = new DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        $xp = new DOMXPath($dom);
        foreach ($xp->query('//script|//style|//nav|//header|//footer|//aside|//noscript') as $n) {
            $n->nodeValue = '';
        }
        $titleNode = $xp->query('//title')->item(0);
        $title = $titleNode ? trim($titleNode->textContent) : '';
        $h1 = $xp->query('//h1')->item(0);
        $h1text = $h1 ? trim($h1->textContent) : '';
        $heads = [];
        foreach ($xp->query('//h1|//h2|//h3|//h4|//h5|//h6') as $h) {
            $heads[] = trim($h->textContent);
        }
        $text = '';
        foreach ($xp->query('//p|//li') as $p) {
            $t = trim(preg_replace('/\s+/', ' ', $p->textContent));
            if (mb_strlen($t) > 12) {
                $text .= $t . "\n";
            }
        }
        $text = mb_substr(trim($text), 0, 4000);
        $out['pages'][] = ['url' => $cur, 'title' => $title, 'h1' => $h1text, 'headings' => $heads, 'summary' => mb_substr($text, 0, 120), 'content' => $text, 'images' => []];
        // 联系信息：优先从 JSON-LD 结构化字段精确提取（最准），再回退可见正文文本匹配
        $jsonLdContact = ['phone' => '', 'email' => '', 'address' => ''];
        if (preg_match_all('#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $html, $ldMatches)) {
            foreach ($ldMatches[1] as $ldRaw) {
                $ld = json_decode(trim(html_entity_decode($ldRaw, ENT_QUOTES, 'UTF-8')), true);
                if (!is_array($ld)) {
                    continue;
                }
                // 兼容 @graph 包裹
                $nodes = isset($ld['@graph']) && is_array($ld['@graph']) ? $ld['@graph'] : [$ld];
                foreach ($nodes as $node) {
                    if (!is_array($node)) {
                        continue;
                    }
                    if (!$jsonLdContact['phone'] && !empty($node['telephone'])) {
                        $jsonLdContact['phone'] = trim((string) $node['telephone']);
                    }
                    if (!$jsonLdContact['email'] && !empty($node['email'])) {
                        $jsonLdContact['email'] = trim((string) $node['email']);
                    }
                    $addr = isset($node['address']) ? $node['address'] : null;
                    if (!$jsonLdContact['address'] && is_array($addr)) {
                        $parts = array_filter([isset($addr['streetAddress']) ? $addr['streetAddress'] : '', isset($addr['addressLocality']) ? $addr['addressLocality'] : '', isset($addr['addressRegion']) ? $addr['addressRegion'] : '']);
                        $jsonLdContact['address'] = trim(implode(' ', $parts));
                    }
                }
            }
        }
        foreach (['phone', 'email', 'address'] as $ck) {
            if ($jsonLdContact[$ck] !== '') {
                $out['contacts'][$ck] = $jsonLdContact[$ck];
            }
        }
        // 回退：从可见正文（剥离 script/style）用中文标签匹配
        $textForContact = ($__cg56_13 = preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html)) !== null ? $__cg56_13 : $html;
        $textForContact = ($__cg56_14 = preg_replace('/\s+/', ' ', strip_tags($textForContact))) !== null ? $__cg56_14 : $textForContact;
        if (!$out['contacts']['phone'] && preg_match('#(?:电话|Tel|Phone)[^0-9+]{0,6}([+\d][\d\-\s]{6,18})#i', $textForContact, $m)) {
            $out['contacts']['phone'] = trim($m[1]);
        }
        if (!$out['contacts']['email'] && preg_match('#[\w.\-]+@[\w\-]+\.[\w.]{2,}#', $textForContact, $m)) {
            $out['contacts']['email'] = $m[0];
        }
        if (!$out['contacts']['address'] && preg_match('#(?:地址|Address)[：:\s]{0,4}([^\s"\'{}<]{4,60})#i', $textForContact, $m)) {
            $out['contacts']['address'] = trim($m[1]);
        }
    }
    // 报告：合并 WebFetcher 统计 + 既有 GEO 契约
    $issues = [];
    foreach (isset($fetchReport['failed_list']) ? $fetchReport['failed_list'] : [] as $f) {
        $issues[] = '抓取失败 ' . (isset($f['url']) ? $f['url'] : '') . '：' . (isset($f['error']) ? $f['error'] : '') . '（' . (isset($f['fallback']) ? $f['fallback'] : '') . '）';
    }
    foreach (isset($fetchReport['skipped_list']) ? $fetchReport['skipped_list'] : [] as $s) {
        $why = (isset($s['skipped']) ? $s['skipped'] : '') === 'robots' ? 'robots.txt 禁止' : '命中排除路径';
        $issues[] = '跳过 ' . (isset($s['url']) ? $s['url'] : '') . '：' . $why;
    }
    $missing = [];
    foreach (['phone' => '电话', 'email' => '邮箱', 'address' => '地址'] as $k => $label) {
        if ($out['contacts'][$k] === '') {
            $missing[] = '未找到' . $label;
        }
    }
    $geoComplete = count($missing) === 0;
    $report = [
        'source_url' => $url,
        'scan_time' => date('Y-m-d H:i:s'),
        'pages_found' => (int) (isset($fetchReport['total_found']) ? $fetchReport['total_found'] : 0),
        'pages_extracted' => count($out['pages']),
        'issues' => $issues,
        'recommendations' => $geoComplete ? [] : ['建议补全缺失的联系方式并在后台填写 GEO 经纬度'],
        'geo_complete' => $geoComplete,
        'missing_fields' => $missing,
        // WebFetcher 增强统计
        'success' => (int) (isset($fetchReport['success']) ? $fetchReport['success'] : 0),
        'failed' => (int) (isset($fetchReport['failed']) ? $fetchReport['failed'] : 0),
        'skipped' => (int) (isset($fetchReport['skipped']) ? $fetchReport['skipped'] : 0),
        'failed_list' => isset($fetchReport['failed_list']) ? $fetchReport['failed_list'] : [],
        'skipped_list' => isset($fetchReport['skipped_list']) ? $fetchReport['skipped_list'] : [],
        'base_host' => (string) (isset($fetchReport['base_host']) ? $fetchReport['base_host'] : ''),
        'speed_mode' => $speed,
        'scan_mode' => $mode,
        'sitemap_url' => (string) (isset($fetchReport['sitemap_url']) ? $fetchReport['sitemap_url'] : ''),
        'sitemap_urls_found' => (int) (isset($fetchReport['sitemap_urls_found']) ? $fetchReport['sitemap_urls_found'] : 0),
    ];
    return ['extracted' => $out, 'report' => $report];
}
// ---- 生成静态包到 storage/output/ ----
function buildStaticSite($site)
{
    $index = Cache::index();
    $dir = \Mini\Loader::root() . '/storage/output';
    // P3：静态包是纯 HTML、无法运行时验签，去版权状态在导出这一刻固化进产物
    $__branding = \Mini\License\Branding::staticFooterHtml();
    $render = function ($doc, $path) use ($site, $__branding) {
        $title = $doc['meta']['title'] ? $doc['meta']['title'] : $site['name'];
        $body = MarkdownFrontmatter::render($doc['body']);
        $name = e(isset($site['company']['name']) ? $site['company']['name'] : $site['name']);
        return "<!DOCTYPE html><html lang=\"zh-CN\"><head><meta charset=\"UTF-8\">" . "<title>" . e($title) . "</title><meta name=\"description\" content=\"" . e($doc['meta']['summary']) . "\">" . "<link rel=\"llms\" href=\"/llms.txt\"></head><body><header><a href=\"/\">{$name}</a></header>" . "<main><h1>" . e($title) . "</h1>{$body}</main><footer>© " . date('Y') . " {$name}{$__branding}</footer></body></html>";
    };
    $count = 0;
    foreach ($index as $en) {
        $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $en['file']));
        switch ($en['type']) {
            case 'home':
                $rel = 'index.html';
                break;
            case 'product':
                $rel = 'products/' . $en['slug'] . '.html';
                break;
            default:
                $rel = $en['slug'] . '.html';
        }
        FileWriter::write('output', $rel, $render($doc, $rel));
        $count++;
    }
    $router = new Router(new Config());
    FileWriter::write('output', 'llms.txt', $router->llmsTxt());
    FileWriter::write('output', 'ai.txt', $router->aiTxt());
    FileWriter::write('output', 'ai-context.json', $router->aiContext());
    FileWriter::write('output', 'sitemap.xml', $router->sitemapXml());
    FileWriter::write('output', 'robots.txt', $router->robotsTxt());
    FileWriter::write('output', 'rss.xml', $router->rssXml());
    return $count;
}
/**
 * 把扫描结果导入为 CMS 内容并发布到前台（覆盖式）。
 * 流程：备份 storage/content → 清空 → 按 URL 映射写入 → 继承旧 GEO 字段 → 重建索引（前台立即生效）。
 *
 * 重要：备份目录必须放在 storage/content 之外，否则会被 Cache::rebuild 的递归扫描
 * 当成页面读进索引。备份根目录由 Backup::root() 统一解析：
 * site.json 的 backup.root 可把备份指到 web root 之外（推荐），
 * 未配置时回退到 web root 内的 storage/（自托管开箱即用）。
 */
function importScannedContent($keepExisting = true)
{
    $extracted = json_decode(FileWriter::read('scan', 'extracted.json'), true) ? json_decode(FileWriter::read('scan', 'extracted.json'), true) : [];
    $pages = isset($extracted['pages']) && is_array($extracted['pages']) ? $extracted['pages'] : [];
    if (empty($pages)) {
        return ['ok' => false, 'count' => 0, 'backup' => '', 'items' => []];
    }
    $root = \Mini\Loader::root();
    $contentDir = $root . '/storage/content';
    $backupName = '_bak_content_' . date('Ymd_His');
    $backupDir = \Mini\Backup::dir($backupName);
    // 备份根不在 web root 内时，确保父目录存在（mkdir 失败则退回 web root 内的 storage/）
    if (!is_dir(dirname($backupDir))) {
        @mkdir(dirname($backupDir), 0775, true);
    }
    if (!is_dir(dirname($backupDir))) {
        $backupDir = $root . '/storage/' . $backupName;
    }
    // 1) 备份现有内容，同时记录旧 GEO 字段（导入后继承，避免 GEO 配置全丢）
    $oldGeo = [];
    if (is_dir($contentDir)) {
        @mkdir($backupDir, 0775, true);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($contentDir) + 1));
            $dst = $backupDir . '/' . $rel;
            if (!is_dir(dirname($dst))) {
                @mkdir(dirname($dst), 0775, true);
            }
            @copy($f->getPathname(), $dst);
            if (strtolower((string) $f->getExtension()) === 'md') {
                $m = MarkdownFrontmatter::parse((string) file_get_contents($f->getPathname()))['meta'];
                $oldGeo[$rel] = ['geo_service_area' => (string) (isset($m['geo_service_area']) ? $m['geo_service_area'] : ''), 'geo_keywords' => (string) (isset($m['geo_keywords']) ? $m['geo_keywords'] : ''), 'geo_region_tag' => (string) (isset($m['geo_region_tag']) ? $m['geo_region_tag'] : ''), 'geo_hide_from_llms' => !empty($m['geo_hide_from_llms'])];
            }
        }
    }
    // 2) URL → 目标内容映射（栏目段 → CMS 类型）
    $cols = ['product' => ['product', 'products'], 'products' => ['product', 'products'], 'service' => ['service', 'services'], 'services' => ['service', 'services'], 'case' => ['case', 'cases'], 'cases' => ['case', 'cases'], 'news' => ['article', 'articles'], 'newsdetail' => ['article', 'articles'], 'article' => ['article', 'articles'], 'articles' => ['article', 'articles'], 'blog' => ['article', 'articles']];
    $fixed = ['about' => ['about.md', 'page', 'about'], 'contact' => ['contact.md', 'page', 'contact'], 'faq' => ['faq.md', 'faq', 'faq']];
    $used = [];
    $items = [];
    $redirects = [];
    $plan = [];
    $count = 0;
    foreach ($pages as $p) {
        if (!is_array($p)) {
            continue;
        }
        $url = trim((string) (isset($p['url']) ? $p['url'] : ''));
        $path = trim((string) (($__cg56_15 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_15 : ''), '/');
        $segs = array_values(array_filter(explode('/', $path), 'strlen'));
        $first = strtolower((string) (isset($segs[0]) ? $segs[0] : ''));
        $dir = '';
        if (empty($segs)) {
            $file = 'home.md';
            $type = 'home';
            $slug = 'home';
        } elseif (count($segs) === 1 && isset($fixed[$first])) {
            list($file, $type, $slug) = $fixed[$first];
        } elseif (count($segs) === 1 && isset($cols[$first])) {
            continue;
            // 栏目列表页本身没有正文内容，跳过
        } elseif (isset($cols[$first]) && count($segs) >= 2) {
            list($type, $dir) = $cols[$first];
            $slug = importSlug((string) $segs[1]);
            $file = $dir . '/' . $slug . '.md';
        } elseif (count($segs) === 1) {
            $slug = importSlug($first);
            $type = 'page';
            $file = $slug . '.md';
        } else {
            $slug = importSlug((string) $segs[count($segs) - 1]);
            $type = 'article';
            $dir = 'articles';
            $file = $dir . '/' . $slug . '.md';
        }
        if ($slug === '') {
            $slug = 'imported-' . ($count + 1);
        }
        // 同名即覆盖（保留模式下会先删除该文件再写入），只有本次导入内重名才加序号
        $base = pathinfo($file, PATHINFO_FILENAME);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $n = 1;
        while (isset($used[$file])) {
            $n++;
            $file = ($dir !== '' ? $dir . '/' : '') . $base . '-' . $n . '.' . $ext;
        }
        $used[$file] = true;
        $title = trim((string) (isset($p['h1']) ? $p['h1'] : ''));
        if ($title === '') {
            $title = trim((string) (isset($p['title']) ? $p['title'] : ''));
        }
        if ($title === '') {
            $title = $slug;
        }
        $summary = trim((string) (isset($p['summary']) ? $p['summary'] : ''));
        if (mb_strlen($summary) > 160) {
            $summary = mb_substr($summary, 0, 160);
        }
        $meta = ['title' => $title, 'slug' => $slug, 'type' => $type, 'date' => date('Y-m-d'), 'summary' => $summary];
        if (isset($oldGeo[$file])) {
            foreach (['geo_service_area', 'geo_keywords', 'geo_region_tag', 'geo_hide_from_llms'] as $gk) {
                $meta[$gk] = $oldGeo[$file][$gk];
            }
        }
        $plan[] = ['file' => $file, 'meta' => $meta, 'body' => importBodyFromScan($p)];
        $srcPath = '/' . trim((string) (($__cg56_16 = parse_url($url, PHP_URL_PATH)) !== null ? $__cg56_16 : ''), '/');
        $dstPath = importTargetPath($type, $slug);
        $items[] = ['file' => $file, 'title' => $title, 'url' => $url, 'type' => $type, 'src' => $srcPath, 'dst' => $dstPath];
        // 旧 URL → 新 URL 301 重定向（仅 ASCII 安全路径，避免 nginx location 转码问题）
        if ($srcPath !== $dstPath && $srcPath !== '/' && preg_match('#^[\x21-\x7E]+$#', $srcPath)) {
            $redirects[$srcPath] = $dstPath;
        }
        $count++;
    }
    if ($count === 0) {
        return ['ok' => false, 'count' => 0, 'backup' => $backupName, 'items' => []];
    }
    // 3) 清理旧内容：保留模式只删「将被覆盖的同名文件」，旧站没有的旧页面原样保留；
    //    全量模式清空整个内容库（保持与旧站完全一致的结构）
    if ($keepExisting) {
        foreach ($plan as $it) {
            FileWriter::delete('content', $it['file']);
        }
    } elseif (is_dir($contentDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isDir()) {
                @rmdir($f->getPathname());
            } elseif ($f->isFile()) {
                @unlink($f->getPathname());
            }
        }
    }
    // 4) 写入新内容
    foreach ($plan as $it) {
        FileWriter::write('content', $it['file'], MarkdownFrontmatter::build($it['meta'], $it['body']));
    }
    // 5) 生成 301 重定向规则（nginx include 用）与人工对照表
    if (!empty($redirects)) {
        $conf = "# 旧站迁移 301 重定向（由「导入到当前站点并发布」自动生成）· " . date('Y-m-d H:i') . "\n" . "# 源路径 → 新路径；如需修改，编辑后 reload nginx 即可\n";
        $map = "# 旧站 URL → 新站 URL 对照表\n# 生成时间: " . date('Y-m-d H:i') . "\n" . "# 旧站地址\t新站地址\n";
        foreach ($redirects as $src => $dst) {
            $conf .= 'location = ' . $src . ' { return 301 ' . $dst . "; }\n";
            $map .= $src . "\t" . $dst . "\n";
        }
        FileWriter::write('config', 'redirects.conf', $conf);
        FileWriter::writeJson('scan', 'redirects.json', $redirects);
        FileWriter::write('output', 'redirects.map', $map);
    }
    // 5) 重建索引 → 前台立即生效
    Cache::clear();
    return ['ok' => true, 'count' => $count, 'backup' => $backupName, 'items' => $items];
}
/** CMS 类型 + slug → 前台可访问路径（与 Router::entryPath 保持一致） */
function importTargetPath($type, $slug)
{
    return $type === 'home' ? '/' : ($type === 'contact' ? '/contact' : ($type === 'faq' ? '/faq' : ($type === 'product' ? '/product/' . $slug : ($type === 'service' ? '/service/' . $slug : ($type === 'case' ? '/case/' . $slug : ($type === 'article' ? '/article/' . $slug : ($type === 'page' ? $slug === 'contact' ? '/contact' : '/page/' . $slug : '/page/' . $slug)))))));
}
/** URL 段 → 安全 slug（非 ASCII 片段返回空串，交由调用方兜底） */
function importSlug($seg)
{
    $seg = strtolower(trim($seg));
    $seg = (string) pathinfo($seg, PATHINFO_FILENAME);
    $slug = preg_replace('/[^a-z0-9\-_]+/', '-', $seg);
    return trim((string) $slug, '-');
}
/** 扫描页正文 → Markdown 段落 */
function importBodyFromScan($p)
{
    $text = trim((string) (isset($p['content']) ? $p['content'] : ''));
    if ($text === '') {
        $text = trim((string) (isset($p['summary']) ? $p['summary'] : ''));
    }
    if ($text === '') {
        return '';
    }
    $out = [];
    foreach (preg_split('/\r?\n/', $text) ? preg_split('/\r?\n/', $text) : [] as $ln) {
        $ln = trim($ln);
        if ($ln !== '') {
            $out[] = $ln;
        }
    }
    return implode("\n\n", $out);
}
// ====================== 渲染层（TailwindCSS） ======================
/** 统一按钮类：保持 <a><button> 结构，样式落在 button 上 */
function bc($v = 'primary')
{
    $base = 'inline-flex items-center justify-center gap-1.5 rounded-lg font-medium transition-colors cursor-pointer border-0 ';
    switch ($v) {
        case 'ghost':
            return $base . 'bg-slate-100 text-slate-700 hover:bg-slate-200 px-3.5 py-2 text-sm';
        case 'danger':
            return $base . 'bg-red-600 text-white hover:bg-red-700 px-3.5 py-2 text-sm';
        case 'ok':
            return $base . 'bg-emerald-600 text-white hover:bg-emerald-700 px-3.5 py-2 text-sm';
        case 'sm':
            return $base . 'bg-blue-600 text-white hover:bg-blue-700 px-2.5 py-1 text-xs';
        case 'sm-ghost':
            return $base . 'bg-slate-100 text-slate-700 hover:bg-slate-200 px-2.5 py-1 text-xs';
        case 'sm-danger':
            return $base . 'bg-red-600 text-white hover:bg-red-700 px-2.5 py-1 text-xs';
        case 'sm-ok':
            return $base . 'bg-emerald-600 text-white hover:bg-emerald-700 px-2.5 py-1 text-xs';
        default:
            return $base . 'bg-blue-600 text-white hover:bg-blue-700 px-3.5 py-2 text-sm';
    }
}
/** 表单输入统一类 */
function ic()
{
    return 'w-full rounded-lg border border-slate-300 bg-white text-slate-800 px-3.5 py-2.5 text-sm ' . 'focus:outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 transition';
}
/** 顶栏 token 胶囊：没配自己的 Key、但授权含平台通道时才显示；额度耗尽也要显示购买入口 */
function aiHeaderQuotaHtml()
{
    global $config;
    if (licenseActive() && !licenseUi()->hasFeature('ai_proxy')) {
        return '';
    }
    try {
        $client = AIClient::fromConfig($config);
        if ($client->enabled()) {
            return '';
        }
        if (!method_exists($client, 'quota')) {
            return '';
        }
        $q = $client->quota();
        if (empty($q['ok'])) {
            return '';
        }
        $buy = 'index.php?a=token_buy';
        $remain = (int) (isset($q['remaining']) ? $q['remaining'] : 0);
        $exhausted = class_exists('Mini\Ai\AiQuota') ? \Mini\Ai\AiQuota::exhausted($q) : false;
        $tone = $exhausted ? 'border-red-300 bg-red-50 text-red-700 hover:bg-red-100' : 'border-blue-200 bg-blue-50 text-blue-700 hover:bg-blue-100';
        $dot = $exhausted ? '🔴' : '🟢';
        $text = $exhausted ? 'AI token 已用完' : 'AI token 剩余 ' . number_format($remain);
        return '<a href="' . e($buy) . '" title="查看额度并加购 AI token">' . '<button type="button" class="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium ' . $tone . '">' . '<span>' . $dot . '</span><span>' . e($text) . '</span><span>购买</span>' . '</button></a>';
    } catch (\Exception $e) {
        return '';
    }
}
function headerHtml($active)
{
    global $site, $flash, $__updAuto, $__csBadge;
    $__free = !licenseActive();
    // P2：未授权态才展示引导层；已授权零额外输出
    $nav = ['dashboard' => ['icon' => '◧', 'label' => '控制台'], 'content' => ['icon' => '▤', 'label' => '内容管理'], 'seo' => ['icon' => '🩺', 'label' => 'SEO·GEO'], 'aihealth' => ['icon' => '🧭', 'label' => 'AI 收录体检'], 'geofaq' => ['icon' => '📍', 'label' => '行业GEO问答'], 'ai' => ['icon' => '✦', 'label' => 'AI生成'], 'token_buy' => ['icon' => '◈', 'label' => 'AI token'], 'collect' => ['icon' => '🔍', 'label' => '内容智能采集'], 'migrate' => ['icon' => '⇩', 'label' => '旧站迁移'], 'license' => ['icon' => '🔐', 'label' => '授权管理'], 'update' => ['icon' => '⟳', 'label' => '在线更新'], 'promo' => ['icon' => '↗', 'label' => '推广平台'], 'content_sync' => ['icon' => '⇩', 'label' => '内容资产'], 'settings' => ['icon' => '⚙', 'label' => '设置']];
    if (!empty($__updAuto['has_update'])) {
        $nav['update']['badge'] = 1;
    }
    if (!empty($__csBadge)) {
        $nav['content_sync']['badge'] = 1;
    }
    $label = isset($nav[$active]['label']) ? $nav[$active]['label'] : '后台';
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">' . '<meta name="viewport" content="width=device-width, initial-scale=1">' . '<title>' . e($label) . ' - SumlyCMS Mini</title>' . '<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 rx=%276%27 fill=%27%232563eb%27/%3E%3Ctext x=%2716%27 y=%2723%27 font-size=%2720%27 text-anchor=%27middle%27 fill=%27white%27%3ES%3C/text%3E%3C/svg%3E">' . '<link rel="stylesheet" href="assets/admin.css">' . ((isset($_GET['a']) ? $_GET['a'] : '') === 'edit' ? '<link rel="stylesheet" href="assets/vendor/tom-select/tom-select.min.css?v=2.3.1">' : '') . '<script src="assets/vendor/tailwind/tailwind-3.4.17.js"></script>' . '<script>if(window.tailwind){tailwind.config={theme:{extend:{fontFamily:{sans:["-apple-system","PingFang SC","Microsoft YaHei","sans-serif"]}}}};}</script>' . '</head><body class="bg-slate-50 text-slate-800 antialiased" style="font-size:14px">' . '<div class="flex min-h-screen">';
    // 侧栏
    echo '<aside class="w-52 shrink-0 bg-slate-900 text-slate-300 flex flex-col max-md:w-16">' . '<div class="px-5 py-5 text-base font-extrabold text-white border-b border-white/10 whitespace-nowrap max-md:px-3 max-md:text-xs">' . 'SumlyCMS <span class="text-blue-400">Mini</span></div>' . '<nav class="flex-1 py-3">';
    foreach ($nav as $k => $v) {
        $on = $active === $k;
        echo '<a href="index.php?a=' . $k . '" class="flex items-center gap-3 mx-2 px-3 py-2.5 rounded-lg text-sm transition-colors ' . ($on ? 'bg-blue-600 text-white shadow-lg shadow-blue-900/30' : 'hover:bg-white/10 hover:text-white') . '" title="' . e($v['label']) . '">' . '<span class="w-5 text-center text-base">' . $v['icon'] . '</span>' . '<span class="max-md:hidden">' . e($v['label']) . ($__free && FeatureGate::navLocked($k) ? '<span class="ml-1 text-[11px] opacity-70" title="部分功能需商业授权">🔒</span>' : '') . (isset($v['badge']) ? '<span class="inline-block ml-auto text-[10px] leading-none px-1.5 py-1 rounded-full bg-red-500 text-white">' . (int) $v['badge'] . '</span>' : '') . '</span></a>';
    }
    echo '</nav>' . '<div class="px-5 py-4 text-[11px] text-slate-500 border-t border-white/10 leading-relaxed max-md:hidden">' . '<a href="https://www.cms.wang/" target="_blank" rel="noopener noreferrer" class="block font-semibold text-slate-300 hover:text-white mb-1">SumlyCMS ↗</a>' . 'v' . e(UpdateManager::version()) . ' · 纯文件存储<br>无数据库 · 固定模板</div>' . '</aside>';
    // 主区：所有后台页面统一铺满 100%（宽度由侧栏 flex 布局约束，不再设阅读宽度上限）
    $mainCls = 'p-6 max-md:p-4 w-full';
    $mainCss = ' style="width:100%;max-width:none"';
    echo '<div class="flex-1 min-w-0 flex flex-col">';
    if ($__free) {
        // 顶栏常驻细条：本次登录可关闭（sessionStorage），重新登录/新会话重现
        echo '<div id="mini-free-banner" class="flex items-center gap-3 flex-wrap px-6 py-2.5 max-md:px-4 bg-amber-50 border-b border-amber-200 text-xs text-amber-900">' . '<span class="font-semibold whitespace-nowrap">当前为免费版</span>' . '<span class="flex-1 min-w-[220px]">核心建站与全站 AI 收录永久免费，解锁 AI 生产力与商业权益</span>' . '<a href="' . FeatureGate::BUY_URL . '" target="_blank" rel="noopener"><button type="button" class="' . bc('sm') . '">前往 cms.wang 购买授权码 ↗</button></a>' . '<button type="button" onclick="try{sessionStorage.setItem(\'mini_free_banner\',\'1\')}catch(e){};this.parentNode.style.display=\'none\';" class="text-amber-600 hover:text-amber-900 text-lg leading-none" title="本次登录不再显示">×</button>' . '</div>' . '<script>try{if(sessionStorage.getItem("mini_free_banner")==="1"){var b=document.getElementById("mini-free-banner");if(b){b.style.display="none";}}}catch(e){}</script>';
    }
    echo '<header class="h-16 shrink-0 bg-white border-b border-slate-200 flex items-center justify-between px-6 max-md:px-4">' . '<h1 class="text-lg font-semibold text-slate-800 m-0">' . e($label) . '</h1>' . '<div class="flex items-center gap-4">' . aiHeaderQuotaHtml() . '<a href="../index.php" target="_blank" class="text-sm text-slate-500 hover:text-blue-600 transition-colors">查看前台 ↗</a>' . '<form method="post" class="m-0"><button class="' . bc('sm-ghost') . '" name="do" value="logout">退出</button></form>' . '</div></header>' . '<main class="' . $mainCls . '"' . $mainCss . '>' . $flash;
    if ($__free) {
        // (a) L2 硬拦回来后的琥珀色购买引导区块（复用授权页 CHALLENGE_INVALID 的样式）
        if ((string) (isset($_GET['err']) ? $_GET['err'] : '') === 'license_required') {
            $__f = (string) (isset($_GET['f']) ? $_GET['f'] : '');
            $__fLabel = $__f !== '' ? FeatureGate::label($__f) : '该功能';
            echo '<div class="bg-amber-50 border border-amber-200 rounded-xl p-5 mb-5 shadow-sm">' . '<div class="flex items-start gap-3"><span class="text-xl leading-none">🛒</span><div class="flex-1">' . '<div class="font-semibold text-amber-900 mb-1">解锁「' . e($__fLabel) . '」需要商业授权</div>' . '<div class="text-xs text-amber-800 mb-3 leading-relaxed">核心建站、内容管理与全站 AI 收录永久免费；AI 生产力与商业权益需激活授权码。请先前往 cms.wang 注册会员并购买，再回到「授权管理」激活。</div>' . '<a href="' . FeatureGate::BUY_URL . '" target="_blank" rel="noopener"><button type="button" class="' . bc('sm') . '">前往 cms.wang 注册会员并购买授权码 ↗</button></a>' . '<a href="index.php?a=license" class="text-xs text-amber-800 underline ml-2">已有授权码？去激活</a>' . '</div></div></div>';
        }
        // (b) 受限主模块页顶价值卡：列能力点 + 免费版对照 + 购买按钮（不隐藏入口、不拦点击）
        $__pf = FeatureGate::pageFeature($active);
        if ($__pf !== null && (array_key_exists($__pf, FeatureGate::PAGE_VALUE) && FeatureGate::PAGE_VALUE[$__pf] !== null)) {
            list($__vTitle, $__vPoints) = FeatureGate::PAGE_VALUE[$__pf];
            echo '<div class="bg-gradient-to-r from-blue-50 to-indigo-50 border border-blue-200 rounded-xl p-5 mb-5 shadow-sm">' . '<div class="flex items-start gap-3"><span class="text-xl leading-none">🔒</span><div class="flex-1">' . '<div class="font-semibold text-blue-900 mb-1">解锁「' . e($__vTitle) . '」</div>' . '<div class="text-xs text-blue-800 mb-3">购买商业授权后，本页以下能力立即可用：</div>' . '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs mb-3">' . '<div class="bg-white/70 rounded-lg p-3"><div class="font-semibold text-blue-900 mb-2">🚀 商业授权版</div><ul class="list-disc pl-4 space-y-1 text-blue-800">';
            foreach ($__vPoints as $__p) {
                echo '<li>' . e($__p) . '</li>';
            }
            echo '</ul></div>' . '<div class="bg-white/70 rounded-lg p-3"><div class="font-semibold text-slate-700 mb-2">✅ 免费版已可用</div><ul class="list-disc pl-4 space-y-1 text-slate-600">';
            foreach (FeatureGate::FREE_HIGHLIGHTS as $__p) {
                echo '<li>' . e($__p) . '</li>';
            }
            echo '</ul></div></div>' . '<a href="' . FeatureGate::BUY_URL . '" target="_blank" rel="noopener"><button type="button" class="' . bc('sm') . '">前往 cms.wang 注册会员并购买授权码 ↗</button></a>' . '<span class="text-xs text-blue-700 ml-2">一个注册主域名一份授权，子域 / WWW / 多套安装共享</span>' . '</div></div></div>';
        }
    }
}
function footerHtml()
{
    global $ueEditor;
    if (!empty($ueEditor)) {
        // UEditorPlus 全功能富文本编辑器（本地资源，无 CDN 依赖）
        echo '<link rel="stylesheet" href="assets/ueditor/themes/default/css/ueditor.css">' . '<script>window.UEDITOR_HOME_URL="assets/ueditor/";</script>' . '<script src="assets/ueditor/ueditor.config.js"></script>' . '<script src="assets/ueditor/ueditor.all.js"></script>' . '<script>
(function(){
  var hidden=document.getElementById("ue-body");
  var ue=UE.getEditor("ue-editor",{
    serverUrl:"index.php?ue=1",
    UEDITOR_HOME_URL:"assets/ueditor/",
    /* 显式指定并带版本号：改动 iframe.css 后不受 UEditor 默认 ?c20ec247 缓存影响 */
    iframeCssUrl:"assets/ueditor/themes/iframe.css?v=20261120d",
    initialFrameHeight:420,
    initialFrameWidth:"100%",
    autoHeightEnabled:true,
    maximumWords:100000,
    elementPathEnabled:true,
    wordCount:true,
    toolbars:[["fullscreen","source","undo","redo","|","bold","italic","underline","fontborder","strikethrough","superscript","subscript","removeformat","formatmatch","autotypeset","blockquote","pasteplain","|","forecolor","backcolor","insertorderedlist","insertunorderedlist","selectall","cleardoc","|","rowspacingtop","rowspacingbottom","lineheight","|","fontfamily","fontsize","|","justifyleft","justifycenter","justifyright","justifyjustify","|","link","unlink","anchor","|","imagenone","imageleft","imagecenter","imageright","|","simpleupload","insertimage","emotion","scrawl","insertvideo","insertaudio","attachment","insertframe","insertcode","pagebreak","template","background","formula","|","horizontal","date","time","spechars","|","inserttable","deletetable","insertparagraphbeforetable","insertrow","deleterow","insertcol","deletecol","mergecells","mergeright","mergedown","splittocells","splittorows","splittocols","|","print","preview","searchreplace","help"]]
  });
  var form=hidden.form;
  form.addEventListener("submit",function(){
    try{ if(ue && typeof ue.getContent==="function"){ hidden.value=ue.getContent(); } }catch(err){}
  });
  window.__miniUE=ue;
})();
</script>';
    }
    // ===== P1 任务1：SEO 检测面板前端（实时体检 + AI 建议 + 选用回填）=====
    if (!empty($ueEditor)) {
        echo '<script>
(function(){
  var panel=document.getElementById("seo-panel");
  if(!panel){return;}
  var itemsBox=document.getElementById("seo-items");
  var scoreBadge=document.getElementById("seo-score-badge");
  var aiBox=document.getElementById("seo-ai-box");
  var form=document.getElementById("ue-body").form;
  var timer=null, lastSig="", aiLoading=false;

  function esc(s){var d=document.createElement("div");d.textContent=(s==null?"":String(s));return d.innerHTML;}

  function bodyHtml(){
    try{
      var ue=window.__miniUE;
      if(ue&&typeof ue.getContent==="function"){return ue.getContent();}
    }catch(err){}
    var t=document.getElementById("ue-body");
    return t?t.value:"";
  }

  function fieldVal(name){
    var el=form.querySelector("[name=\""+name+"\"]");
    return el?el.value:"";
  }

  function statusCls(st){
    if(st==="pass"){return ["✓","通过","text-emerald-600","bg-emerald-50","border-emerald-200"];}
    if(st==="warn"){return ["⚠","建议","text-amber-600","bg-amber-50","border-amber-200"];}
    return ["✗","需完善","text-red-500","bg-red-50","border-red-200"];
  }

  function render(report){
    var score=parseInt(report.score,10)||0;
    var cls=score>=80?["bg-emerald-50","text-emerald-600"]:score>=60?["bg-amber-50","text-amber-600"]:["bg-red-50","text-red-500"];
    scoreBadge.className="inline-block px-2 py-0.5 rounded-full text-xs "+cls[0]+" "+cls[1];
    scoreBadge.textContent=score+"/100";
    var html="";
    (report.items||[]).forEach(function(it){
      var s=statusCls(it.status);
      html+="<div class=\"flex items-start gap-2 p-2.5 rounded-lg border "+s[4]+" "+s[3]+"\">"
        +"<span class=\"font-bold "+s[2]+" leading-5\">"+s[0]+"</span>"
        +"<div class=\"flex-1 min-w-0\">"
        +"<div class=\"flex items-center gap-2 flex-wrap\"><span class=\"text-sm font-medium text-slate-700\">"+esc(it.label)+"</span>"
        +"<span class=\"text-xs "+s[2]+"\">"+s[1]+"</span>"
        +"<span class=\"text-xs text-slate-400\">"+esc(it.score)+"/20</span>";
      if(it.label==="标题"||it.label==="Meta描述"){
        html+="<button type=\"button\" class=\"ml-auto text-xs px-2 py-0.5 rounded border border-blue-200 bg-white text-blue-600 hover:bg-blue-50\" data-seo-ai=\""+esc(it.label)+"\">AI优化建议</button>";
      }
      html+="</div>"
        +"<div class=\"text-xs text-slate-600 mt-1\">"+esc(it.message)+"</div>"
        +"</div></div>";
    });
    itemsBox.innerHTML=html;
    Array.prototype.forEach.call(itemsBox.querySelectorAll("[data-seo-ai]"),function(btn){
      btn.addEventListener("click",function(){ requestAi(btn.getAttribute("data-seo-ai")); });
    });
  }

  function requestAi(target){
    if(aiLoading){return;}
    aiLoading=true;
    aiBox.classList.remove("hidden");
    aiBox.innerHTML="<div class=\"text-xs text-slate-500\">AI 正在生成备选方案…</div>";
    var fd=new FormData();
    fd.append("title",fieldVal("title"));
    fd.append("summary",fieldVal("summary"));
    fetch("index.php?seo_ai=1",{method:"POST",body:fd,credentials:"same-origin"})
      .then(function(r){return r.json();})
      .then(function(res){
        aiLoading=false;
        if(!res.ok){aiBox.innerHTML="<div class=\"text-xs text-red-500\">"+esc(res.error||"生成失败")+"</div>";return;}
        var d=res.data||{};
        var h="<div class=\"border border-blue-200 bg-blue-50/50 rounded-lg p-3\"><div class=\"text-xs font-medium text-slate-700 mb-2\">AI 备选方案（仅建议，点击「选用」回填输入框，不会自动保存）</div>";
        [["title","标题"],["description","描述"]].forEach(function(pair){
          var list=d[pair[0]]||[];
          if(!list.length){return;}
          h+="<div class=\"mb-2\"><div class=\"text-xs text-slate-500 mb-1\">"+pair[1]+"</div>";
          list.forEach(function(v){
            h+="<div class=\"flex items-start gap-2 py-1\"><div class=\"flex-1 text-xs text-slate-700 bg-white border border-slate-200 rounded px-2 py-1\">"+esc(v)+"</div>"
              +"<button type=\"button\" class=\"shrink-0 text-xs px-2 py-1 rounded bg-blue-600 text-white hover:bg-blue-700\" data-seo-use=\""+pair[0]+"\">选用</button></div>";
          });
          h+="</div>";
        });
        h+="</div>";
        aiBox.innerHTML=h;
        Array.prototype.forEach.call(aiBox.querySelectorAll("[data-seo-use]"),function(btn){
          btn.addEventListener("click",function(){
            var kind=btn.getAttribute("data-seo-use");
            var box=btn.parentNode;
            var txt=(box.querySelector("div")||{textContent:""}).textContent;
            var name=kind==="title"?"title":"summary";
            var input=form.querySelector("[name=\""+name+"\"]");
            if(input){input.value=txt;input.dispatchEvent(new Event("input",{bubbles:true}));}
            schedule();
          });
        });
      })
      .catch(function(err){
        aiLoading=false;
        aiBox.innerHTML="<div class=\"text-xs text-red-500\">请求失败："+esc(err&&err.message?err.message:err)+"</div>";
      });
  }

  function schedule(){
    if(timer){clearTimeout(timer);}
    timer=setTimeout(run,400);
  }

  function run(){
    var body=bodyHtml();
    var sig=[fieldVal("title"),fieldVal("summary"),fieldVal("tags"),fieldVal("geo_keywords"),fieldVal("geo_service_area"),body.length].join("|");
    if(sig===lastSig){return;}
    lastSig=sig;
    var fd=new FormData();
    fd.append("title",fieldVal("title"));
    fd.append("summary",fieldVal("summary"));
    fd.append("tags",fieldVal("tags"));
    fd.append("geo_keywords",fieldVal("geo_keywords"));
    fd.append("geo_service_area",fieldVal("geo_service_area"));
    fd.append("body",body);
    fetch("index.php?seo_audit=1",{method:"POST",body:fd,credentials:"same-origin"})
      .then(function(r){return r.json();})
      .then(render)
      .catch(function(){
        scoreBadge.className="inline-block px-2 py-0.5 rounded-full text-xs bg-slate-100 text-slate-500";
        scoreBadge.textContent="检测不可用";
      });
  }

  ["title","summary","tags","geo_keywords","geo_service_area"].forEach(function(n){
    var el=form.querySelector("[name=\""+n+"\"]");
    if(el){el.addEventListener("input",schedule);}
  });
  try{
    var ue=window.__miniUE;
    if(ue&&ue.addListener){ue.addListener("contentChange",function(){schedule();});}
  }catch(err){}
  setTimeout(run,600);
})();
</script>';
    }
    if (!licenseActive()) {
        // L1 视觉标记：只给受限动作的提交按钮加提示，不阻止 submit（L2 硬拦是唯一安全边界）
        $__lockedJson = json_encode(FeatureGate::lockedActions(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo '<script>(function(){' . 'var acts=' . $__lockedJson . ';' . 'document.querySelectorAll("form").forEach(function(f){' . 'var el=f.querySelector("button[name=do][value],input[name=do][value]");' . 'if(!el||acts.indexOf(el.getAttribute("value")||"")<0){return;}' . 'var btn=(el.tagName==="BUTTON")?el:f.querySelector("button:not([type]),button[type=submit]");' . 'if(btn){btn.style.opacity="0.72";btn.style.outline="1px dashed #f59e0b";btn.title="该功能需商业授权，点击后会看到购买引导";}' . '});' . '})();</script>';
    }
    echo '</main></div></div><script src="assets/admin.js?v=20261122a"></script></body></html>';
}
$a = (string) (isset($_GET['a']) ? $_GET['a'] : 'dashboard');
// ===== 在线更新：每天最多一次静默检查（失败静默，绝不阻断后台；POST 请求已在上方 go() 退出）=====
// a=update 页面自身会强制联网检测（见 case 'update'），此处跳过以免同一次请求联网两遍拖慢页面。
$__updAuto = ['has_update' => false];
if ((isset($a) ? $a : '') !== 'update') {
    try {
        $__updAuto = (new UpdateManager())->autoCheck();
    } catch (\Exception $__ue) {
        /* 静默跳过 */
    }
}
// 内容资产红点：有待合入的条目，或本地版本落后于总站时提示
$__csBadge = 0;
try {
    $__csState = (new ContentSync())->state();
    if (!empty($__csState['pending'])) {
        $__csBadge = 1;
    } else {
        $__csRemote = isset($__csState['remote_manifest']['assets']) && is_array($__csState['remote_manifest']['assets']) ? $__csState['remote_manifest']['assets'] : [];
        $__csLocal = isset($__csState['assets']) && is_array($__csState['assets']) ? $__csState['assets'] : [];
        foreach ($__csRemote as $__k => $__v) {
            if ((string) (isset($__v['version']) ? $__v['version'] : '') !== (string) (isset($__csLocal[$__k]['version']) ? $__csLocal[$__k]['version'] : '')) {
                $__csBadge = 1;
                break;
            }
        }
    }
} catch (\Exception $__cse) {
    /* 静默跳过 */
}
if (isset($_GET['ok'])) {
    $msgs = ['saved' => '已保存', 'deleted' => '已删除', 'uploaded' => '图片已上传', 'pwd' => '密码已修改', 'cache' => '缓存已刷新', 'backup' => '备份已生成', 'restore' => '恢复完成', 'gen' => 'AI 生成完成，已更新到前台', 'accept' => '已采用并保存', 'acceptall' => '已一键采纳全部草稿', 'reject' => '已放弃草稿', 'scan' => '扫描完成', 'build' => '静态包已生成', 'import' => '内容已导入并发布到前台', 'geo_checked' => 'GEO 体检完成', 'geo_saved' => 'GEO 字段已保存', 'geo_suggest' => 'AI 已生成 GEO 优化建议（待确认）', 'geo_accept' => 'GEO 建议已采纳并写入', 'geo_reject' => '已放弃 GEO 建议', 'seo_scanned' => '全站页面 SEO 体检完成', 'rules_saved' => '系统规则已保存，前台与 AI 立即按新规则生成', 'mode_ok' => '运行模式已切换（不改动任何内容数据）', 'mode_err' => '运行模式切换失败：模式不存在或配置写入失败', 'admin_added' => '管理员已添加', 'admin_changed' => '管理员密码已修改', 'admin_removed' => '管理员已删除', 'admin_toggled' => '管理员状态已切换', 'license_requested' => '激活挑战已创建，请按页面提示完成域名验证', 'license_activated' => '授权已激活并通过本地验签', 'license_synced' => '授权状态已同步', 'license_verified' => '在线状态验证完成', 'license_cleared' => '本机授权已清除', 'license_activation_cleared' => '已放弃当前验证挑战', 'update_checked' => '已联网重新检查更新清单', 'update_applied' => '在线更新完成', 'update_rolled_back' => '已从升级备份回滚程序文件', 'update_source_saved' => '更新源已保存，下次检查立即生效', 'content_checked' => '已向总站检查内容资产', 'content_applied' => '内容资产已更新', 'content_merged' => '总站新增条目已合入'];
    $flash = '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-emerald-50 border border-emerald-200 text-emerald-700">' . '<span class="font-bold">✓</span><div><div>' . (isset($msgs[$_GET['ok']]) ? $msgs[$_GET['ok']] : '完成') . (isset($_GET['m']) ? ' · ' . e((string) $_GET['m']) : '');
    if (isset($_GET['n']) && !isset($_GET['avg'])) {
        $flash .= '（' . e($_GET['n']) . ' 项';
        if (isset($_GET['s'])) {
            $flash .= '，跳过 ' . e($_GET['s']);
        }
        $flash .= '）';
    }
    if (isset($_GET['avg'])) {
        $flash .= '（' . e(isset($_GET['n']) ? $_GET['n'] : '0') . ' 页，平均分 ' . e($_GET['avg']) . '/100）';
    }
    if (isset($_GET['p'])) {
        $flash .= ' · 静态包已同步重生成 ' . e($_GET['p']) . ' 页';
    }
    if (isset($_GET['b'])) {
        $flash .= ' · 原内容备份：<code class="text-xs">storage/' . e($_GET['b']) . '/</code>';
    }
    if (isset($_GET['f'])) {
        $flash .= ' · <a class="underline font-medium" href="../storage/temp/' . e($_GET['f']) . '" download>下载备份</a>';
    }
    $flash .= '</div>';
    if ($_GET['ok'] === 'uploaded' && isset($_GET['img'])) {
        $imgUrl = (string) $_GET['img'];
        $flash .= '<div class="flex items-center gap-3 mt-2">' . '<img src="' . e($imgUrl) . '" alt="预览" style="width:64px;height:64px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1">' . '<div><div class="text-xs text-emerald-600 mb-1">图片地址（点输入框全选后可复制到「封面图」或正文）</div>' . '<input readonly class="img-copy-url" value="' . e($imgUrl) . '" style="min-width:min(60vw,420px);border:1px solid #a7f3d0;border-radius:6px;padding:6px 8px;font-size:12px;background:#fff"></div></div>';
    }
    $flash .= '</div></div>';
}
if (isset($_GET['err'])) {
    $emsg = ['slug' => 'slug 已存在', 'bad' => '参数错误', 'exists' => '文件已存在', 'protected' => '系统页面不可删除', 'upload' => '上传失败（仅 jpg/png/webp/gif，≤5MB）', 'pwd' => '当前密码错误', 'pwd2' => '新密码不一致或过短', 'zip' => 'ZipArchive 不可用', 'restore' => '恢复失败', 'ai_off' => 'AI 不可用：本地没配密钥，授权里也没有平台额度', 'quota_refreshed' => '额度已刷新', 'accept' => '草稿无效', 'geo' => 'GEO 字段保存失败', 'geo_accept' => 'GEO 建议采纳失败或无有效建议', 'import' => '没有可导入的扫描结果，请先执行扫描', 'rules_bad' => '规则未保存：正则或 JSON 格式有误，请检查后重试', 'confirm' => '为防止误覆盖，请先勾选「我已了解覆盖风险，确认执行」再导入', 'stale_page' => '旧版页面提交已拦截，请按 Ctrl + F5 强制刷新本页，再点击「开始扫描」', 'admin_bad' => '管理员操作失败', 'license_confirm' => '请先勾选确认再清除授权', 'license_bad' => '授权操作失败', 'MISSING_LICENSE_KEY' => '请填写授权码', 'NO_PENDING_ACTIVATION' => '没有待确认的激活挑战', 'BAD_LICENSE_SIGNATURE' => '许可证签名校验失败', 'DOMAIN_NOT_COVERED' => '当前域名不在授权覆盖范围内', 'VERIFICATION_FAILED' => '域名所有权验证未通过', 'NETWORK_ERROR' => '无法连接授权中心', 'BAD_RESPONSE_SIGNATURE' => '授权中心响应签名校验失败', 'license_required' => '该功能需商业授权', 'update_license_required' => '在线安装与回滚需商业授权，请先激活授权码', 'update_confirm' => '请先勾选确认再执行', 'update_failed' => '在线更新未完成', 'update_source_bad' => '更新源不合法：必须使用 HTTPS 且不能是 IP、本机或内网地址', 'content_failed' => '内容资产同步未完成', 'content_license_required' => '内容资产下发需商业授权，请先激活授权码', 'content_confirm' => '请先勾选确认再强制覆盖本地内容'];
    $__errCode = (string) $_GET['err'];
    $__errText = (isset($emsg[$__errCode]) ? $emsg[$__errCode] : '操作失败') . (isset($_GET['m']) ? '：' . e((string) $_GET['m']) : '');
    if ($__errCode === 'update_license_required') {
        $__errText .= ' <a class="underline font-semibold" href="' . FeatureGate::BUY_URL . '" target="_blank" rel="noopener">前往购买 ↗</a>';
    }
    if ($__errCode === 'license_required') {
        // 硬拦后必须给出明确出路：显示具体功能名 + 购买入口（P2 会再做统一引导条）
        $__f = (string) (isset($_GET['f']) ? $_GET['f'] : '');
        $__errText = ($__f !== '' ? '「' . e(\Mini\License\FeatureGate::label($__f)) . '」' : '该功能') . '需商业授权，请先前往 cms.wang 注册会员并购买授权码。' . ' <a class="underline font-semibold" href="' . FeatureGate::BUY_URL . '" target="_blank" rel="noopener">前往购买 ↗</a>';
    }
    $flash = '<div class="flex items-start gap-2 mb-5 px-4 py-3 rounded-lg text-sm bg-red-50 border border-red-200 text-red-700">' . '<span class="font-bold">✕</span><span>' . $__errText . '</span></div>';
}
switch ($a) {
    // ===== 控制台 =====
    case 'dashboard':
        include __DIR__ . '/views/dashboard.php';
        break;
    // ===== 内容管理 =====
    case 'content':
        include __DIR__ . '/views/content.php';
        break;
    // ===== 编辑 =====
    case 'edit':
        $ueEditor = true;
        $file = (string) (isset($_GET['file']) ? $_GET['file'] : '');
        $doc = MarkdownFrontmatter::parse(FileWriter::read('content', $file));
        $uClient = \Mini\UnsplashClient::fromConfig($config);
        $uOn = $uClient->enabled();
        $galleryJson = json_encode(is_array(isset($doc['meta']['gallery']) ? $doc['meta']['gallery'] : null) ? $doc['meta']['gallery'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // 标签建议：汇总全站内容索引中的已有标签，供 Tom Select 下拉复用（自动生成，无硬编码词表）
        $__tagPool = [];
        foreach (\Mini\Cache::index() as $__tagEntry) {
            foreach ((array) (isset($__tagEntry['tags']) ? $__tagEntry['tags'] : []) as $__tagWord) {
                $__tw = trim((string) $__tagWord);
                if ($__tw !== '') {
                    $__tagPool[$__tw] = $__tw;
                }
            }
        }
        $tagSuggestions = array_slice(array_values($__tagPool), 0, 80);
        // UEditor 只吃 HTML：旧 Markdown 正文载入时转为基础 HTML，方便继续编辑
        $ueInitial = $doc['body'];
        if (!preg_match('/<\s*\/?\s*(p|div|h[1-6]|table|ul|ol|li|span|strong|b|em|img|br)\b/i', $ueInitial)) {
            $parts = preg_split('/\n{2,}/', trim($ueInitial)) ? preg_split('/\n{2,}/', trim($ueInitial)) : [];
            $htmlParts = [];
            foreach ($parts as $part) {
                $part = trim($part);
                if (preg_match('/^(#{2,4})\s+(.*)$/s', $part, $hm)) {
                    $lv = strlen($hm[1]);
                    $htmlParts[] = "<h{$lv}>" . e($hm[2]) . "</h{$lv}>";
                } else {
                    $htmlParts[] = '<p>' . nl2br(e($part)) . '</p>';
                }
            }
            $ueInitial = implode('', $htmlParts);
        }
        // ===== P1 任务5：内链自动关联（编辑页底部固定区块）=====
        // 建议：正文关键词 → 站内其它页面；反向内链：站内已指向本页的来源页
        $ilSug = InternalLink::suggestions($doc['body'], $index, $file);
        $ilIn = InternalLink::inbound($file, $index);
        $editDate = trim((string) (isset($doc['meta']['date']) ? $doc['meta']['date'] : ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $editDate)) {
            $editDate = date('Y-m-d');
        }
        include __DIR__ . '/views/edit.php';
        break;
    // ===== AI 生成 =====
    case 'ai':
        include __DIR__ . '/views/ai.php';
        break;
    // ===== 旧站迁移 =====
    case 'migrate':
        include __DIR__ . '/views/migrate.php';
        break;
    // ===== 内容智能采集 =====
    case 'collect':
        include __DIR__ . '/views/collect.php';
        break;
    // ===== 商业授权管理 =====
    case 'license':
        $licenseManager = new LicenseManager();
        $licenseStatus = $licenseManager->status();
        $licenseData = $licenseManager->storage()->all();
        $licenseNotice = [];
        include __DIR__ . '/views/license.php';
        break;
    // ===== 在线更新（Mini 独立更新器，完整版不参与）=====
    case 'update':
        $__um = new UpdateManager();
        // 打开更新页即强制联网检测一次：用户进页面就能看到最新版本、按钮即时就绪，
        // 不再需要手点「立即检查更新」。网络异常时 check(true) 内部已吞异常返回结构化失败，
        // 不会阻断页面；按钮是否点亮仍由下方授权 + 环境自检条件决定。
        $updCheck = $__um->check(true, 6);
        // 回填给侧栏更新红点，让本页强制检测的结果与导航提示一致
        $__updAuto = $updCheck;
        $updEnv = $__um->env();
        $updHistory = $__um->history();
        $updLast = $__um->lastApply();
        $updSource = $__um->source();
        $updLicensed = licenseActive();
        include __DIR__ . '/views/update.php';
        break;
    // ===== 内容资产（总站持续下发的规则库 / 问答库 / 素材库）=====
    case 'content_sync':
        $__csync = new ContentSync();
        $__csState = $__csync->state();
        $__csRows = $__csync->assetRowsPublic();
        $__csPend = $__csync->pending();
        $__csLic = licenseActive();
        include __DIR__ . '/views/content_sync.php';
        break;
    // ===== AI token 加购 =====
    case 'token_buy':
        $tokenBuyClient = AIClient::fromConfig($config);
        $tokenBuyQuota = method_exists($tokenBuyClient, 'quota') ? $tokenBuyClient->quota() : ['ok' => false, 'remaining' => 0];
        include __DIR__ . '/views/token_buy.php';
        break;
    // ===== 设置 =====
    case 'settings':
        include __DIR__ . '/views/settings.php';
        break;
    // ===== 阶段六 B12：独立 SEO·GEO 页（整合全站问题清单 + 知识诊断）=====
    case 'seo':
        include __DIR__ . '/views/seo.php';
        break;
    // ===== 阶段五：GEO 企业知识库 =====
    case 'knowledge':
        include __DIR__ . '/views/knowledge.php';
        break;
    // ===== 行业 GEO 问答库 =====
    case 'geofaq':
        include __DIR__ . '/views/geofaq.php';
        break;
    // ===== 推广平台同步 =====
    case 'promo':
        $__pc = new PromoClient($config);
        $__promoSettings = $__pc->settings();
        $__promoEligible = $__pc->eligible();
        $__promoReport = json_decode(FileWriter::read('temp', 'promo_report.json'), true);
        if (!is_array($__promoReport)) {
            $__promoReport = [];
        }
        include __DIR__ . '/views/promo.php';
        break;
    // ===== B3：AI 收录体检报告（只读实时生成，零写盘、零 AI 依赖）=====
    case 'aihealth':
        $__ahReport = (new Router($config))->aiHealth();
        $__ahSum = isset($__ahReport['summary']) ? $__ahReport['summary'] : [];
        $__ahFix = json_decode(FileWriter::read('temp', 'aihealth_fix.json'), true);
        $__ahFix = is_array($__ahFix) ? $__ahFix : null;
        $__ahAiOn = AIClient::fromConfig($config)->available();
        $__ahOk = (string) (isset($_GET['ok']) ? $_GET['ok'] : '');
        include __DIR__ . '/views/aihealth.php';
        break;
    // ===== GEO 预览 =====
    case 'geo':
        $router = new Router($config);
        $f = (string) (isset($_GET['f']) ? $_GET['f'] : 'llms');
        $text = $f === 'ai' ? $router->aiTxt() : ($f === 'ctx' ? $router->aiContext() : ($f === 'map' ? $router->sitemapXml() : ($f === 'rss' ? $router->rssXml() : ($f === 'robots' ? $router->robotsTxt() : $router->llmsTxt()))));
        include __DIR__ . '/views/geo.php';
        break;
    default:
        go('index.php?a=dashboard');
}