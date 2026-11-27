<?php
declare(strict_types=1);

namespace Mini\Content;

use Mini\Env;
use Mini\FileWriter;
use Mini\License\DomainNormalizer;
use Mini\License\Ed25519;
use Mini\License\LicenseStorage;
use Mini\License\LicenseVerifier;
use Mini\Update\Version;

/**
 * 内容资产同步 —— 把总站维护的规则库、问答库、素材库按授权增量拉到本站。
 *
 * 授权核验与更新通道同源：请求带安装签名，总站据此判定安装身份、域名覆盖与授权状态；
 * 返回的清单原文用内置公钥再验一次，验不过一律不落地。
 *
 * 资产落地的关键约束：用户能在后台改的资产（规则库）不能被下发覆盖。
 * 做法是留一份「基线」——上一次由总站下发的原样内容，本地文件与基线不一致就说明
 * 用户动过，此时不覆盖，把总站的新版本另存下来，由用户决定合入哪些条目。
 */
final class ContentSync
{
    /** 内容通道地址 */
    public const ENDPOINT = 'https://cms.wang/api/mini/content/manifest';

    /** 运行状态文件 */
    private const STATE_FILE = 'content_sync.json';

    /** 清单体积上限 */
    private const MAX_MANIFEST = 512 * 1024;

    /** 单个资产体积上限 */
    private const MAX_ASSET = 2 * 1024 * 1024;

    /** 网络超时 */
    private const TIMEOUT = 12;

    /**
     * 资产白名单：key 是客户端认识的标识，客户端只处理表里列出的资产。
     * mode 决定落地方式：merge 需要判冲突，overwrite 直接覆盖。
     */
    public const TARGETS = [
        'rules'             => ['config', 'rules.json',             'merge',     'SEO 规则库'],
        'geo-faq-templates' => ['config', 'geo-faq-templates.json', 'overwrite', '行业问答库'],
        'ai_industries'     => ['config', 'ai_industries.json',     'overwrite', 'AI 行业画像'],
        'industries'        => ['config', 'industries.json',        'overwrite', '标准行业表'],
        'regions'           => ['config', 'regions.json',           'overwrite', '地区素材库'],
    ];

    /** 状态里的资产条目 */
    private array $state;

    /** 最近一次清单拿到的原始条目，带下载票据地址，不落盘 */
    private array $remoteItems = [];

    public function __construct()
    {
        $this->state = $this->loadState();
    }

    // ==================== 对外接口 ====================

    /**
     * 拉清单并比版本，不落地任何文件。
     *
     * @return array{ok:bool,code:string,error:string,assets:array,checked_at:string}
     */
    public function check(int $timeout = 0): array
    {
        $res = $this->fetchManifest($timeout > 0 ? $timeout : self::TIMEOUT);
        if (empty($res['ok'])) {
            $this->state['last_check_at'] = date('c');
            $this->state['last_check_result'] = 'fail:' . (string) $res['code'];
            $this->saveState();
            return [
                'ok'         => false,
                'code'       => (string) $res['code'],
                'error'      => (string) $res['error'],
                'assets'     => $this->assetRows([], false),
                'checked_at' => (string) $this->state['last_check_at'],
            ];
        }

        $remote = $this->indexRemote($res['manifest']);
        $rows   = $this->assetRows($remote, true);
        $this->remoteItems = $remote;
        $this->state['last_check_at'] = date('c');
        $this->state['last_check_result'] = 'ok';
        $this->state['remote_manifest'] = [
            'version'      => (string) ($res['manifest']['version'] ?? ''),
            'generated_at' => (string) ($res['manifest']['generated_at'] ?? ''),
            'assets'       => $this->compactRemote($remote),
        ];
        $this->saveState();

        return [
            'ok'         => true,
            'code'       => '',
            'error'      => '',
            'assets'     => $rows,
            'checked_at' => (string) $this->state['last_check_at'],
        ];
    }

    /**
     * 下载并落地需要更新的资产。
     *
     * @return array{ok:bool,code:string,error:string,applied:array,pending:array}
     */
    public function apply(int $timeout = 0): array
    {
        $res = $this->fetchManifest($timeout > 0 ? $timeout : self::TIMEOUT);
        if (empty($res['ok'])) {
            return ['ok' => false, 'code' => (string) $res['code'], 'error' => (string) $res['error'], 'applied' => [], 'pending' => []];
        }
        $remote = $this->indexRemote($res['manifest']);
        if (empty($remote)) {
            return ['ok' => true, 'code' => '', 'error' => '', 'applied' => [], 'pending' => []];
        }
        $this->remoteItems = $remote;

        $applied = [];
        $pending = [];
        foreach ($remote as $key => $item) {
            $target = self::TARGETS[$key] ?? null;
            if ($target === null) {
                continue;
            }
            $status = $this->statusOf($key, $item);
            if ($status !== 'update') {
                continue;
            }

            $dl = $this->downloadAsset($item);
            if (empty($dl['ok'])) {
                return ['ok' => false, 'code' => 'DOWNLOAD_FAILED', 'error' => (string) $dl['error'], 'applied' => $applied, 'pending' => $pending];
            }
            $content = (string) $dl['content'];

            if ($target[2] === 'overwrite') {
                $this->writeTarget($key, $target, $content);
                $this->markApplied($key, $item, $content);
                $applied[] = $key;
                continue;
            }

            // merge 模式：先判本地有没有被用户改过
            $local = FileWriter::read($target[0], $target[1]);
            $base  = $this->baselineContent($key, $target);
            $localSha = hash('sha256', $local);
            $baseSha  = hash('sha256', $base);

            if ($baseSha !== '' && hash_equals($baseSha, $localSha)) {
                // 用户没动过，直接覆盖
                $this->writeTarget($key, $target, $content);
                $this->writeBaseline($key, $target, $content);
                $this->markApplied($key, $item, $content);
                $applied[] = $key;
                continue;
            }

            // 用户动过：不覆盖，把总站新版另存下来，等人工合入
            $this->writeRemote($key, $target, $content);
            $changes = $this->mergePreview($base, $local, $content);
            $this->state['pending'][$key] = [
                'new_version' => (string) $item['version'],
                'label'       => (string) $target[3],
                'added'       => $changes['added'],
                'updated'     => $changes['updated'],
                'kept'        => $changes['kept'],
                'removed'     => $changes['removed'],
                'local_only'  => $changes['local_only'],
                'created_at'  => date('c'),
            ];
            $pending[] = $key;
        }

        $this->saveState();
        return ['ok' => true, 'code' => '', 'error' => '', 'applied' => $applied, 'pending' => $pending];
    }

    /**
     * 人工合入：把总站新版里用户没改过的条目并进本地，用户改过的条目保留原值。
     *
     * @return array{ok:bool,code:string,error:string,merged:array,kept:array}
     */
    public function merge(string $key): array
    {
        $target = self::TARGETS[$key] ?? null;
        if ($target === null) {
            return ['ok' => false, 'code' => 'UNKNOWN_ASSET', 'error' => '未知的资产', 'merged' => [], 'kept' => []];
        }
        if (empty($this->state['pending'][$key])) {
            return ['ok' => false, 'code' => 'NO_PENDING', 'error' => '没有待合入的内容', 'merged' => [], 'kept' => []];
        }

        $base   = $this->baselineContent($key, $target);
        $local  = FileWriter::read($target[0], $target[1]);
        $remote = $this->remoteContent($key, $target);
        if ($remote === '') {
            return ['ok' => false, 'code' => 'REMOTE_MISSING', 'error' => '待合入的新版本已不在本地', 'merged' => [], 'kept' => []];
        }

        $localJson  = json_decode($local, true);
        $remoteJson = json_decode($remote, true);
        if (!is_array($localJson) || !is_array($remoteJson)) {
            return ['ok' => false, 'code' => 'BAD_CONTENT', 'error' => '资产内容不是合法 JSON', 'merged' => [], 'kept' => []];
        }
        $baseJson = json_decode($base, true);
        $noBase = false;
        if (!is_array($baseJson)) {
            // 基线缺失时以本地自身为基准，但不做删除判定，避免误删用户写的东西
            $baseJson = $localJson;
            $noBase = true;
        }

        $report = ['added' => [], 'updated' => [], 'kept' => [], 'removed' => [], 'local_only' => []];
        $merged = $this->mergeInto($baseJson, $localJson, $remoteJson, '', $report, $noBase);
        $this->writeTarget($key, $target, (string) json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        $this->writeBaseline($key, $target, $remote);
        $pending = $this->state['pending'][$key];
        unset($this->state['pending'][$key]);
        $this->state['assets'][$key] = [
            'version'      => (string) ($pending['new_version'] ?? ''),
            'base_sha256'  => hash('sha256', $remote),
            // 记远端哈希：合入后的本地含用户改动，不等于原样那份，
            // 用它判断「用户有没有动过」才不会把用户改动当成基线
            'local_sha256' => hash('sha256', $remote),
            'merged_sha256'=> hash('sha256', FileWriter::read($target[0], $target[1])),
            'size'         => strlen($remote),
            'applied_at'   => date('c'),
            'status'       => 'applied',
        ];
        $this->saveState();

        return [
            'ok'     => true,
            'code'   => '',
            'error'  => '',
            'merged' => array_values(array_unique(array_merge($report['added'], $report['updated']))),
            'kept'   => array_values(array_unique($report['kept'])),
            'removed' => array_values(array_unique($report['removed'])),
            'local_only' => array_values(array_unique($report['local_only'])),
        ];
    }

    /**
     * 强制覆盖：不管用户改没改过，直接用总站新版盖掉本地。
     *
     * @return array{ok:bool,code:string,error:string}
     */
    public function forceApply(string $key): array
    {
        $target = self::TARGETS[$key] ?? null;
        if ($target === null) {
            return ['ok' => false, 'code' => 'UNKNOWN_ASSET', 'error' => '未知的资产'];
        }
        $res = $this->check(self::TIMEOUT);
        if (empty($res['ok'])) {
            return ['ok' => false, 'code' => (string) $res['code'], 'error' => (string) $res['error']];
        }
        // 下载票据地址只在本次拉到的清单里有效，用完即弃，不落盘
        $item = isset($this->remoteItems[$key]) && is_array($this->remoteItems[$key]) ? $this->remoteItems[$key] : null;
        if ($item === null) {
            return ['ok' => false, 'code' => 'NO_REMOTE', 'error' => '总站没有这个资产的版本'];
        }
        $dl = $this->downloadAsset($item);
        if (empty($dl['ok'])) {
            return ['ok' => false, 'code' => 'DOWNLOAD_FAILED', 'error' => (string) $dl['error']];
        }
        $content = (string) $dl['content'];
        $this->writeTarget($key, $target, $content);
        $this->writeBaseline($key, $target, $content);
        $this->markApplied($key, $item, $content);
        unset($this->state['pending'][$key]);
        $this->saveState();
        return ['ok' => true, 'code' => '', 'error' => ''];
    }

    /** 当前状态快照（后台页面用） */
    public function state(): array
    {
        return $this->state;
    }

    /** 待合入列表 */
    public function pending(): array
    {
        return is_array($this->state['pending'] ?? null) ? $this->state['pending'] : [];
    }

    /** 后台展示用：各资产的本地版本与总站版本 */
    public function assetRowsPublic(): array
    {
        $remote = [];
        $m = isset($this->state['remote_manifest']['assets']) && is_array($this->state['remote_manifest']['assets'])
            ? $this->state['remote_manifest']['assets']
            : [];
        foreach ($m as $k => $v) {
            if (is_array($v)) {
                $remote[$k] = $v;
            }
        }
        return $this->assetRows($remote, true);
    }

    /** 本地资产的当前版本与哈希 */
    public function localInfo(string $key): array
    {
        $target = self::TARGETS[$key] ?? null;
        if ($target === null) {
            return [];
        }
        $content = FileWriter::read($target[0], $target[1]);
        $entry = isset($this->state['assets'][$key]) && is_array($this->state['assets'][$key])
            ? $this->state['assets'][$key]
            : [];
        return [
            'version' => (string) ($entry['version'] ?? ''),
            'sha256'  => hash('sha256', $content),
            'size'    => strlen($content),
            'status'  => (string) ($entry['status'] ?? ''),
        ];
    }

    // ==================== 清单与下载 ====================

    /**
     * 向总站换取内容清单并验签。
     *
     * @return array{ok:bool,code:string,error:string,manifest:array}
     */
    private function fetchManifest(int $timeout): array
    {
        $empty = ['ok' => false, 'code' => '', 'error' => '', 'manifest' => []];

        $ctx = $this->licenseContext();
        if ($ctx === []) {
            return array_merge($empty, ['code' => 'NOT_ACTIVATED', 'error' => '本机未激活授权，内容资产暂不下发']);
        }

        $req = [
            'license_id'      => $ctx['license_id'],
            'installation_id' => $ctx['installation_id'],
            'licensed_domain' => $ctx['licensed_domain'],
            'current_host'    => $ctx['current_host'],
            'timestamp'       => date('c'),
            'nonce'           => strtoupper(bin2hex(random_bytes(12))),
            'client_version'  => Version::CURRENT,
        ];
        try {
            $sig = LicenseVerifier::signInstallation($req, $ctx['install_secret_key']);
        } catch (\Throwable $e) {
            return array_merge($empty, ['code' => 'ENV_UNAVAILABLE', 'error' => $e->getMessage()]);
        }
        if ($sig === '') {
            return array_merge($empty, ['code' => 'INSTALL_KEY_INVALID', 'error' => '本机安装密钥无效，无法生成安装签名']);
        }
        $req['installation_signature'] = $sig;

        $res = $this->httpPostJson(self::ENDPOINT, $req, $timeout, self::MAX_MANIFEST + 8192);
        if (empty($res['ok'])) {
            return array_merge($empty, ['code' => 'SERVER_UNREACHABLE', 'error' => (string) $res['error']]);
        }
        $data = json_decode((string) $res['body'], true);
        if (!is_array($data)) {
            return array_merge($empty, ['code' => 'BAD_RESPONSE', 'error' => '总站返回格式异常']);
        }
        if (empty($data['ok'])) {
            return array_merge($empty, [
                'code'  => (string) ($data['code'] ?? 'DENIED'),
                'error' => (string) ($data['error'] ?? '总站拒绝了本次内容请求'),
            ]);
        }

        $manifest = (string) ($data['manifest'] ?? '');
        $signature = (string) ($data['signature'] ?? '');
        if ($manifest === '' || $signature === '') {
            return array_merge($empty, ['code' => 'BAD_RESPONSE', 'error' => '总站未返回清单或签名']);
        }

        $pk = $this->publicKey();
        if ($pk === '') {
            return array_merge($empty, ['code' => 'KEY_MISSING', 'error' => '缺少验签公钥，内容资产已被拒绝']);
        }
        $raw = base64_decode($signature, true);
        if ($raw === false || strlen($raw) !== Ed25519::SIGNATURE_BYTES) {
            return array_merge($empty, ['code' => 'BAD_SIGNATURE', 'error' => '清单签名格式不合法']);
        }
        if (!Ed25519::verify($manifest, $raw, $pk)) {
            return array_merge($empty, ['code' => 'BAD_SIGNATURE', 'error' => '清单验签未通过，内容资产已被拒绝']);
        }

        $doc = json_decode($manifest, true);
        if (!is_array($doc)) {
            return array_merge($empty, ['code' => 'BAD_RESPONSE', 'error' => '清单内容不是合法 JSON']);
        }
        return ['ok' => true, 'code' => '', 'error' => '', 'manifest' => $doc];
    }

    /** 下载单个资产并校验大小与哈希 */
    private function downloadAsset(array $item): array
    {
        $url    = (string) ($item['url'] ?? '');
        $sha    = strtolower((string) ($item['sha256'] ?? ''));
        $expect = (int) ($item['size'] ?? 0);
        if (!self::safeAssetUrl($url) || !preg_match('/^[a-f0-9]{64}$/', $sha) || $expect <= 0 || $expect > self::MAX_ASSET) {
            return ['ok' => false, 'error' => '清单里的资产信息不合法'];
        }
        $res = $this->httpGet($url, self::TIMEOUT, self::MAX_ASSET);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => '资产下载失败：' . (string) $res['error']];
        }
        $body = (string) $res['body'];
        if (strlen($body) !== $expect || !hash_equals($sha, hash('sha256', $body))) {
            return ['ok' => false, 'error' => '资产校验失败（大小或 SHA256 不符），已拒绝落地'];
        }
        return ['ok' => true, 'error' => '', 'content' => $body];
    }

    /** 只接受总站域名下的资产地址 */
    private static function safeAssetUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2000) {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        return $host === 'cms.wang' || $host === 'www.cms.wang';
    }

    // ==================== 本地状态 ====================

    /**
     * 读取本机授权身份（只读，不创建密钥）。
     *
     * @return array<string,string>
     */
    private function licenseContext(): array
    {
        try {
            $all = (new LicenseStorage())->all();
            $lic = $all['license'] ?? null;
            if (!is_array($lic) || $lic === []) {
                return [];
            }
            $licenseId = trim((string) ($lic['license_id'] ?? ''));
            $instId    = trim((string) ($all['installation_id'] ?? ''));
            $secret    = trim((string) ($all['install_secret_key'] ?? ''));
            if ($licenseId === '' || $instId === '' || $secret === '') {
                return [];
            }
            $host = (new DomainNormalizer())->normalize(Env::host());
            return [
                'license_id'         => $licenseId,
                'installation_id'    => $instId,
                'install_secret_key' => $secret,
                'licensed_domain'    => trim((string) ($lic['licensed_domain'] ?? '')),
                'current_host'       => $host,
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function publicKey(): string
    {
        $ref = dirname(__DIR__) . '/Update/update.pub';
        if (!is_file($ref)) {
            return '';
        }
        $raw = @file_get_contents($ref);
        if ($raw === false) {
            return '';
        }
        // update.pub 存的是 base64 文本，与更新通道同一把公钥
        $pk = base64_decode(trim($raw), true);
        return ($pk !== false && strlen($pk) === Ed25519::PUBLIC_KEY_BYTES) ? $pk : '';
    }

    private function loadState(): array
    {
        $raw = FileWriter::read('config', self::STATE_FILE);
        $d   = json_decode($raw, true);
        if (!is_array($d)) {
            $d = [];
        }
        foreach (['assets', 'pending', 'remote_manifest'] as $k) {
            if (!isset($d[$k]) || !is_array($d[$k])) {
                $d[$k] = [];
            }
        }
        return $d;
    }

    private function saveState(): void
    {
        FileWriter::writeJson('config', self::STATE_FILE, $this->state);
    }

    /** 标记某个资产已应用 */
    private function markApplied(string $key, array $item, string $content): void
    {
        $this->state['assets'][$key] = [
            'version'      => (string) ($item['version'] ?? ''),
            'base_sha256'  => hash('sha256', $content),
            'local_sha256' => hash('sha256', $content),
            'size'         => strlen($content),
            'applied_at'   => date('c'),
            'status'       => 'applied',
        ];
    }

    /** 资产基线副本的文件名 */
    private static function baselineFile(string $key, array $target): string
    {
        $name = (string) $target[1];
        $dot  = strrpos($name, '.');
        $stem = ($dot === false) ? $name : substr($name, 0, $dot);
        return $stem . '.baseline.json';
    }

    /** 远端副本的文件名 */
    private static function remoteFile(string $key, array $target): string
    {
        $name = (string) $target[1];
        $dot  = strrpos($name, '.');
        $stem = ($dot === false) ? $name : substr($name, 0, $dot);
        return $stem . '.remote.json';
    }

    /**
     * 取资产的基线内容：优先用上次应用时存的副本。
     *
     * 副本可能因为异常中断而陈旧——这时它跟状态文件里记的哈希对不上，
     * 拿它当基线会把「用户没改过」误判成「用户改过」。所以副本要和状态记录
     * 自校验，对不上就当没有，退到内置哈希表。
     *
     * 内置哈希表回退：只要本地文件跟历史上任何一个随包发布的版本完全一致，
     * 就说明用户没动过，这份内容可以直接当基线用。
     * 跟哪个已知版本都不一致，就说明用户改过，基线留空，由上层转人工合入。
     */
    private function baselineContent(string $key, array $target): string
    {
        $copy = FileWriter::read('config', self::baselineFile($key, $target));
        if ($copy !== '') {
            $recorded = '';
            $entry = isset($this->state['assets'][$key]) && is_array($this->state['assets'][$key])
                ? $this->state['assets'][$key]
                : array();
            if (isset($entry['base_sha256']) && is_string($entry['base_sha256'])) {
                $recorded = strtolower($entry['base_sha256']);
            }
            // 状态记的哈希与副本一致，这份副本确实是我们自己写下的基线
            if ($recorded !== '' && hash_equals($recorded, hash('sha256', $copy))) {
                return $copy;
            }
        }
        $current = FileWriter::read($target[0], $target[1]);

        // 基线副本缺失或失效，但状态记录显示本地自上次下发后没被动过：
        // 本地现状就是「原样那份」，可以当基线用，总站的增删改都能算准
        if ($this->localUntouched($key, $current)) {
            return $current;
        }

        $known = $this->builtinHashes();
        $list = isset($known[$key]) && is_array($known[$key]) ? $known[$key] : array();
        if (empty($list)) {
            return '';
        }
        $current = FileWriter::read($target[0], $target[1]);
        $sha = hash('sha256', $current);
        foreach ($list as $v => $h) {
            if (is_string($h) && hash_equals($h, $sha)) {
                return $current;
            }
        }
        return '';
    }

    /**
     * 本地文件自上次下发后有没有被改过。
     *
     * 状态里记着上次应用时本地的哈希，跟现在的对上一致就说明没动过。
     * 这一条是「基线副本丢失」时的兜底：没动过就说明本地还是原样那份，
     * 总站的增删改都能算准；动过就不能拿本地当基线。
     */
    private function localUntouched(string $key, string $current): bool
    {
        $entry = isset($this->state['assets'][$key]) && is_array($this->state['assets'][$key])
            ? $this->state['assets'][$key]
            : array();
        if (empty($entry['local_sha256']) || !is_string($entry['local_sha256'])) {
            return false;
        }
        return hash_equals(strtolower($entry['local_sha256']), hash('sha256', $current));
    }

    /**
     * 内置哈希表：资产 key => [版本号 => 原样内容哈希]。
     * 表跟着程序文件走，在线更新会一起覆盖。
     */
    private function builtinHashes(): array
    {
        $ref = __DIR__ . '/builtin_hashes.php';
        if (!is_file($ref)) {
            return array();
        }
        $d = include $ref;
        return is_array($d) ? $d : array();
    }

    private function writeBaseline(string $key, array $target, string $content): void
    {
        FileWriter::write($target[0], self::baselineFile($key, $target), $content);
    }

    private function writeRemote(string $key, array $target, string $content): void
    {
        FileWriter::write($target[0], self::remoteFile($key, $target), $content);
    }

    private function remoteContent(string $key, array $target): string
    {
        return FileWriter::read($target[0], self::remoteFile($key, $target));
    }

    private function writeTarget(string $key, array $target, string $content): void
    {
        FileWriter::write($target[0], $target[1], $content);
    }

    // ==================== 版本比较 ====================

    /**
     * 整理清单里的资产，按白名单过滤。
     */
    private function indexRemote(array $manifest): array
    {
        $out = [];
        $list = isset($manifest['assets']) && is_array($manifest['assets']) ? $manifest['assets'] : [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = trim((string) ($item['key'] ?? ''));
            if ($key === '' || !isset(self::TARGETS[$key])) {
                continue;
            }
            $out[$key] = $item;
        }
        return $out;
    }

    /** 清单里某个资产的原始条目 */
    private function remoteItem(string $key): ?array
    {
        $m = isset($this->state['remote_manifest']['assets']) && is_array($this->state['remote_manifest']['assets'])
            ? $this->state['remote_manifest']['assets']
            : [];
        return isset($m[$key]) && is_array($m[$key]) ? $m[$key] : null;
    }

    /** 存进状态里的远端条目（去掉下载地址，缩短状态文件） */
    private function compactRemote(array $remote): array
    {
        $out = [];
        foreach ($remote as $key => $item) {
            $out[$key] = [
                'version' => (string) ($item['version'] ?? ''),
                'sha256'  => (string) ($item['sha256'] ?? ''),
                'size'    => (int) ($item['size'] ?? 0),
                'mode'    => (string) ($item['mode'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * 判断某个资产的状态：最新 / 有更新。
     *
     * 判据是内容哈希而不是版本号字符串：版本号带日期，同一天内内容变了
     * 版本号也会变，但字符串比较不可靠，直接比哈希最准。
     */
    private function statusOf(string $key, array $item): string
    {
        $remoteSha = strtolower((string) ($item['sha256'] ?? ''));
        if ($remoteSha === '') {
            return 'unknown';
        }
        $entry = isset($this->state['assets'][$key]) && is_array($this->state['assets'][$key])
            ? $this->state['assets'][$key]
            : [];
        $localSha = strtolower((string) ($entry['base_sha256'] ?? ''));
        if ($localSha === '') {
            return 'update';
        }
        return hash_equals($localSha, $remoteSha) ? 'latest' : 'update';
    }

    /**
     * 组装后台要展示的资产行。
     */
    private function assetRows(array $remote, bool $hasRemote): array
    {
        $rows = [];
        foreach (self::TARGETS as $key => $target) {
            $entry = isset($this->state['assets'][$key]) && is_array($this->state['assets'][$key])
                ? $this->state['assets'][$key]
                : [];
            $local = $this->localInfo($key);
            $item = ($hasRemote && isset($remote[$key]) && is_array($remote[$key]))
                ? $remote[$key]
                : $this->remoteItem($key);
            $item = is_array($item) ? $item : [];
            $status = $this->statusOf($key, $item);
            if (isset($this->state['pending'][$key])) {
                $status = 'conflict';
            }
            $rows[] = [
                'key'            => $key,
                'label'          => (string) $target[3],
                'mode'           => (string) $target[2],
                'target'         => (string) $target[1],
                'local_version'  => (string) ($entry['version'] ?? ''),
                'remote_version' => (string) ($item['version'] ?? ''),
                'local_sha256'   => (string) $local['sha256'],
                'local_size'     => (int) $local['size'],
                'status'         => $status,
            ];
        }
        return $rows;
    }

    // ==================== 合并 ====================

    /**
     * 算出总站新版相对本地会有哪些条目变化（不落地）。
     *
     * 基线缺失时以本地自身为基准，但这时分不清「本地多出来的键」是用户自己加的，
     * 还是总站删掉的——没有上次下发的参照就无从判断。这种情况下只报新增和更新，
     * 本地多出来的键一律按用户独有保留，不做删除，避免误删用户写的东西。
     */
    private function mergePreview(string $base, string $local, string $remote): array
    {
        $noBase = ($base === '');
        if ($noBase) {
            $base = $local;
        }
        $baseJson   = json_decode($base, true);
        $localJson  = json_decode($local, true);
        $remoteJson = json_decode($remote, true);
        if (!is_array($baseJson)) { $baseJson = []; }
        if (!is_array($localJson)) { $localJson = []; }
        if (!is_array($remoteJson)) { $remoteJson = []; }
        $report = ['added' => [], 'updated' => [], 'kept' => [], 'removed' => [], 'local_only' => []];
        $this->mergeInto($baseJson, $localJson, $remoteJson, '', $report, $noBase);
        return $report;
    }

    /**
     * 三方合并：基线（上次下发）、本地（用户可能改过）、远端（总站新版）。
     *
     * 规则：本地等于基线的条目取远端；本地改过的条目保留本地；远端新增的条目补进来；
     * 远端删掉的条目同步删掉；本地独有的条目原样留着。
     * 关联数组递归合并，列表数组按整体值处理。
     *
     * $noBase 表示基线缺失（没有上次下发的参照），这时分不清本地多出来的键
     * 是用户自己加的还是总站删的，只报新增与更新，本地多出来的键一律保留。
     */
    private function mergeInto(array $base, array $local, array $remote, string $path, array &$report, bool $noBase = false): array
    {
        $out = $local;
        foreach ($remote as $k => $rv) {
            $full = ($path === '') ? (string) $k : $path . '.' . $k;
            $hasBase = array_key_exists($k, $base);
            $hasLocal = array_key_exists($k, $local);
            $lv = $hasLocal ? $local[$k] : null;
            $bv = $hasBase ? $base[$k] : null;

            if ($hasBase && $hasLocal && is_array($rv) && is_array($lv) && is_array($bv) && $this->isAssoc($rv)) {
                $out[$k] = $this->mergeInto($bv, $lv, $rv, $full, $report, $noBase);
                continue;
            }
            if (!$hasLocal) {
                $out[$k] = $rv;
                $report['added'][] = $full;
                continue;
            }
            if (!$hasBase) {
                // 基线里没有、远端新增同名条目：用户自己也建过同名条目，保留本地
                if (!$this->jsonEq($lv, $rv)) {
                    $report['kept'][] = $full;
                }
                continue;
            }
            if ($this->jsonEq($lv, $bv)) {
                $out[$k] = $rv;
                if (!$this->jsonEq($rv, $bv)) {
                    $report['updated'][] = $full;
                }
                continue;
            }
            // 用户改过，保留本地
            $report['kept'][] = $full;
        }

        // 基线缺失时不做删除判定：本地多出来的键可能只是用户自己加的
        if (!$noBase) {
            // 总站删掉的条目：本地没动过就跟着删，动过就留着
            foreach ($base as $k => $bv) {
                if (array_key_exists($k, $remote)) {
                    continue;
                }
                $full = ($path === '') ? (string) $k : $path . '.' . $k;
                if (!array_key_exists($k, $local)) {
                    continue;
                }
                $lv = $local[$k];
                if (is_array($bv) && is_array($lv) && $this->isAssoc($bv) && $this->isAssoc($lv)) {
                    // 整段被删：逐条往下查，能精确到哪几项被删掉
                    $sub = $this->mergeInto($bv, $lv, [], $full, $report, $noBase);
                    if (empty($sub)) {
                        unset($out[$k]);
                    } else {
                        $out[$k] = $sub;
                    }
                    continue;
                }
                if ($this->jsonEq($lv, $bv)) {
                    unset($out[$k]);
                    $report['removed'][] = $full;
                    continue;
                }
                $report['kept'][] = $full;
            }
        }

        // 本地独有的条目：远端没有的键。基线里也有的说明是总站删掉了，
        // 已在上面按删除处理，不算本地独有
        foreach ($local as $k => $lv) {
            if (array_key_exists($k, $remote)) {
                continue;
            }
            if (!$noBase && array_key_exists($k, $base)) {
                continue;
            }
            $full = ($path === '') ? (string) $k : $path . '.' . $k;
            $report['local_only'][] = $full;
        }

        return $out;
    }

    /** 是否是关联数组 */
    private function isAssoc(array $a): bool
    {
        if (empty($a)) {
            return true;
        }
        return array_keys($a) !== range(0, count($a) - 1);
    }

    /** 结构化比较，忽略键顺序 */
    private function jsonEq($a, $b): bool
    {
        return $this->canonicalJson($a) === $this->canonicalJson($b);
    }

    private function canonicalJson($v): string
    {
        if (is_array($v)) {
            if ($this->isAssoc($v)) {
                $keys = array_keys($v);
                sort($keys, SORT_STRING);
                $parts = [];
                foreach ($keys as $k) {
                    $parts[] = json_encode((string) $k) . ':' . $this->canonicalJson($v[$k]);
                }
                return '{' . implode(',', $parts) . '}';
            }
            $parts = [];
            foreach ($v as $item) {
                $parts[] = $this->canonicalJson($item);
            }
            return '[' . implode(',', $parts) . ']';
        }
        return (string) json_encode($v);
    }

    // ==================== 网络 ====================

    private function httpPostJson(string $url, array $payload, int $timeout, int $maxBytes): array
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n",
                    'content'       => $json,
                    'timeout'       => $timeout,
                    'ignore_errors' => true,
                ],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
            if ($body === false) { return ['ok' => false, 'error' => '网络请求失败']; }
            if (strlen($body) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
            return ['ok' => true, 'body' => $body];
        }
        $buf = '';
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_USERAGENT      => 'SumlyCMS-Mini-Content/' . Version::CURRENT,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$buf, $maxBytes): int {
                $buf .= $chunk;
                return strlen($buf) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string) curl_error($ch);
        if ($ok === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'HTTP ' . $code . ($err !== '' ? ' (' . $err . ')' : '')];
        }
        if (strlen($buf) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
        return ['ok' => true, 'body' => $buf];
    }

    private function httpGet(string $url, int $timeout, int $maxBytes): array
    {
        if (!function_exists('curl_init')) {
            $ctx = stream_context_create([
                'http' => ['timeout' => $timeout, 'ignore_errors' => true],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
            if ($body === false) { return ['ok' => false, 'error' => '网络请求失败']; }
            if (strlen($body) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
            return ['ok' => true, 'body' => $body];
        }
        $buf = '';
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => 'SumlyCMS-Mini-Content/' . Version::CURRENT,
            CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$buf, $maxBytes): int {
                $buf .= $chunk;
                return strlen($buf) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = (string) curl_error($ch);
        if ($ok === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'HTTP ' . $code . ($err !== '' ? ' (' . $err . ')' : '')];
        }
        if (strlen($buf) > $maxBytes) { return ['ok' => false, 'error' => '响应超出大小限制']; }
        return ['ok' => true, 'body' => $buf];
    }
}
