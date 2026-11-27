<?php
/**
 * 首次安装引导：创建目录 → 设置管理员密码 → 生成基础内容 → 跳转后台 → 自删除。
 * 零数据库配置步骤。若已安装（auth 有密码哈希）则拒绝再次执行。
 *
 * 这个文件刻意写成 PHP 5.6 也能解析的样子：用户可能拿着主力包
 * 在 PHP 5.6 的服务器上打开它，这时候要能说清楚「换兼容包」，
 * 而不是甩一个语法错误过去。所以版本门槛放在最前面，
 * 且必须在加载框架之前判断。
 */
$__reqFile = __DIR__ . '/storage/config/requirements.json';
$__minPhp  = '5.6';
$__pkgName = 'SumlyCMS Mini';
$__pkgNote = '';
if (is_file($__reqFile)) {
    $__req = json_decode((string) @file_get_contents($__reqFile), true);
    if (is_array($__req)) {
        if (isset($__req['min_php']) && $__req['min_php'] !== '') { $__minPhp = (string) $__req['min_php']; }
        if (isset($__req['label']) && $__req['label'] !== '') { $__pkgName = (string) $__req['label']; }
        if (isset($__req['note']) && $__req['note'] !== '') { $__pkgNote = (string) $__req['note']; }
    }
}

if (version_compare(PHP_VERSION, $__minPhp, '<')) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $__ver = htmlspecialchars(PHP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $__min = htmlspecialchars($__minPhp, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $__pkg = htmlspecialchars($__pkgName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $__nt  = htmlspecialchars($__pkgNote, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>PHP 版本过低</title></head>'
        . '<body style="font-family:system-ui,sans-serif;background:#f1f5f9;color:#0f172a;padding:40px">'
        . '<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;padding:28px;'
        . 'box-shadow:0 1px 3px rgba(0,0,0,.1)">'
        . '<h1 style="font-size:20px;margin:0 0 12px">当前 PHP 版本跑不了这个包</h1>'
        . '<p style="line-height:1.8;color:#334155">服务器是 PHP ' . $__ver . '，'
        . $__pkg . ' 需要 PHP ' . $__min . ' 以上。</p>';
    if ($__nt !== '') {
        echo '<p style="line-height:1.8;color:#334155">' . $__nt . '</p>';
    }
    echo '<p style="line-height:1.8;color:#334155">换用兼容包，或让主机商把 PHP 版本升上去，'
        . '站点就能正常装。</p></div></body></html>';
    exit;
}

require __DIR__ . '/framework/Loader.php';
\Mini\Loader::register();

use Mini\Config;
use Mini\FileWriter;

$config = new Config();
$auth = $config->get('auth');
$installed = trim((string) (isset($auth['password_hash']) ? $auth['password_hash'] : '')) !== '';

$error = '';
$done = false;

if ((isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'POST' && !$installed) {
    $pwd = (string) (isset($_POST['password']) ? $_POST['password'] : '');
    $confirm = (string) (isset($_POST['confirm']) ? $_POST['confirm'] : '');
    $name = trim((string) (isset($_POST['company']) ? $_POST['company'] : ''));

    if (strlen($pwd) < 6) {
        $error = '密码至少 6 位';
    } elseif ($pwd !== $confirm) {
        $error = '两次密码不一致';
    } else {
        // 目录
        foreach (['config','content/products','content/services','content/cases','content/articles',
                  'scan/raw','output/products','cache','temp','media'] as $dir) {
            $full = \Mini\Loader::root() . '/storage/' . $dir;
            if (!is_dir($full)) {
                mkdir($full, 0775, true);
            }
        }

        // 管理员（适配最新版多管理员结构，保留 password_hash 作回退）
        $hash = password_hash($pwd, PASSWORD_DEFAULT);
        $now  = date('Y-m-d H:i:s');
        $config->set('auth', [
            'password_hash' => $hash,
            'created_at' => $now,
            'admins' => [[
                'username' => 'admin',
                'password_hash' => $hash,
                'created_at' => $now,
                'enabled' => true,
            ]],
        ]);

        // 站点信息（公司名用输入值，其余留空由后台补全）
        $site = Config::defaults('site');
        if ($name !== '') {
            $site['company']['name'] = $name;
            $site['name'] = $name;
        }
        // 按安装脚本所在目录自动推断 base_url：
        //   根目录部署 /install.php     → base_url = ''
        //   子目录部署 /mini/install.php → base_url = '/mini'
        // 避免装完因前缀未剥离导致前台 404；后台仍可手动修改。
        $self = (string) (isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : (isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : ''));
        $baseDir = str_replace('\\', '/', dirname($self));
        if ($baseDir === '.' || $baseDir === '/' || $baseDir === '') {
            $baseDir = '';
        }
        $site['base_url'] = $baseDir;
        $config->set('site', $site);
        $config->set('ai', Config::defaults('ai'));

        // 基础内容
        $seed = [
            'home.md' => [
                'title' => $name !== '' ? ($name . ' - 首页') : '首页',
                'slug' => 'home', 'type' => 'home', 'date' => date('Y-m-d'),
                'summary' => '专注于为客户提供专业、可靠的产品与服务。', 'image' => '', 'tags' => [],
                'body' => "## 欢迎来到我们的官网\n\n我们致力于以专业的团队和扎实的经验，为客户创造价值。浏览本站了解我们的产品与服务。",
            ],
            'about.md' => [
                'title' => '关于我们', 'slug' => 'about', 'type' => 'page', 'date' => date('Y-m-d'),
                'summary' => '了解我们的团队、使命与优势。', 'image' => '', 'tags' => [],
                'body' => "## 公司简介\n\n请在此填写公司简介。\n\n## 我们的优势\n\n- 专业团队\n- 丰富经验\n- 优质服务",
            ],
            'contact.md' => [
                'title' => '联系我们', 'slug' => 'contact', 'type' => 'page', 'date' => date('Y-m-d'),
                'summary' => '欢迎与我们联系，获取专业咨询。', 'image' => '', 'tags' => [],
                'body' => "## 联系我们\n\n欢迎通过电话、邮箱或下方表单与我们取得联系。",
            ],
            'faq.md' => [
                'title' => '常见问题', 'slug' => 'faq', 'type' => 'faq', 'date' => date('Y-m-d'),
                'summary' => '客户常问问题解答。', 'image' => '', 'tags' => [],
                'body' => "Q: 如何获取报价？\nA: 请通过联系页面提交需求，我们会尽快回复。\n\nQ: 支持哪些服务？\nA: 请浏览产品与服务页面了解详情。",
            ],
        ];
        foreach ($seed as $file => $doc) {
            FileWriter::write('content', $file, \Mini\MarkdownFrontmatter::build(
                ['title'=>$doc['title'],'slug'=>$doc['slug'],'type'=>$doc['type'],'date'=>$doc['date'],
                 'summary'=>$doc['summary'],'image'=>$doc['image'],'tags'=>$doc['tags']],
                $doc['body']
            ));
        }
        \Mini\Cache::clear();

        $done = true;
        @unlink(__FILE__); // 安装后自删除
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>安装 - SumlyCMS Mini</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-100 min-h-screen flex items-center justify-center">
<div class="w-full max-w-md bg-white rounded-xl shadow p-8">
  <h1 class="text-2xl font-bold text-slate-900">SumlyCMS Mini 安装</h1>
  <p class="mt-2 text-sm text-slate-500">纯文件存储，无需数据库。设置管理员密码即可开始。</p>

  <?php if ($done): ?>
    <div class="mt-6 rounded-lg bg-green-50 text-green-700 px-4 py-3">安装完成，正在进入后台…</div>
    <div class="mt-3 rounded-lg bg-amber-50 text-amber-700 px-4 py-3 text-sm">下一步建议先配置 AI：进入后台后按顶部提示，或到「设置 → 🤖 AI 配置」选择服务商（默认 DeepSeek）并填入 API Key。</div>
  <script>setTimeout(function(){location.href='admin/';},1800);</script>
  <?php elseif ($installed): ?>
    <div class="mt-6 rounded-lg bg-amber-50 text-amber-700 px-4 py-3">系统已安装。为安全起见，install.php 应已删除。</div>
  <?php else: ?>
    <?php if ($error): ?><div class="mt-4 rounded-lg bg-red-50 text-red-600 px-4 py-3 text-sm"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="mt-6 space-y-4">
      <input name="company" placeholder="公司名称（选填）" class="w-full border rounded-lg px-4 py-3">
      <input name="password" type="password" required placeholder="管理员密码（至少6位）" class="w-full border rounded-lg px-4 py-3">
      <input name="confirm" type="password" required placeholder="确认密码" class="w-full border rounded-lg px-4 py-3">
      <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-4 py-3 font-semibold">完成安装</button>
    </form>
  <?php endif; ?>
</div>
</body>
</html>
<?php
function e($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
