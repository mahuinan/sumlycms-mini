<?php

namespace Mini\License;

use Mini\Env;
/**
 * 客户端授权业务编排。
 *
 * 流程：request → 客户放置 HTTP 验证文件 → confirm → 本地验签 → 保存 license.json。
 * 后续 sync/status 只更新远端状态快照，不重写签名许可证本身。
 */
final class LicenseManager
{
    /** @var string 运行环境缺能力时的说明，正常为空 */
    private $unavailableReason = '';
    const VERSION = '1.0.0';
    const SYNC_INTERVAL = 86400;
    private $storage;
    private $client;
    private $normalizer;
    private $host;
    /** 请求级状态缓存：status() 每次要跑 Ed25519 验签，一页内多次判定只算一次 */
    private $statusCache = null;
    public function __construct($storage = null, $client = null, $normalizer = null, $host = '', $serverUrl = '')
    {
        $this->storage = isset($storage) ? $storage : new LicenseStorage();
        $this->normalizer = isset($normalizer) ? $normalizer : new DomainNormalizer();
        $this->host = $this->normalizer->normalize($host !== '' ? $host : Env::host());
        $server = trim($serverUrl);
        if ($server === '') {
            $all = $this->storage->all();
            $server = trim((string) (isset($all['server_url']) ? $all['server_url'] : ''));
        }
        $this->client = isset($client) ? $client : new LicenseClient($server !== '' ? $server : 'https://cms.wang', self::VERSION);
    }
    /** 当前本地状态（含签名校验、域名覆盖、到期/宽限判断）；同实例内请求级 memoize */
    public function status()
    {
        if ($this->statusCache !== null) {
            return $this->statusCache;
        }
        $license = $this->storage->license();
        $runtime = $this->storage->runtime();
        $verified = is_array($license) ? $this->verifyLicense($license) : false;
        $status = LicenseStatus::evaluate($license, $runtime, $this->host, $verified, $this->normalizer);
        if ($this->unavailableReason !== '') {
            $status['state'] = 'unavailable';
            $status['label'] = '授权不可用';
            $status['reason'] = $this->unavailableReason;
        }
        return $this->statusCache = $status;
    }
    /** 任何写盘动作后必须失效缓存，避免同一请求内读到过期状态 */
    private function invalidateStatus()
    {
        $this->statusCache = null;
    }
    /**
     * 已解锁功能集合，统一规范为 name=>bool map（单一真源）。
     * 兼容服务端历史形态：索引数组 ["geo","seo"]（旧控制台签发）、
     * 关联数组 ["ai_fix"=>true,"ai_x"=>false]（现签发）、空数组、混合形态。
     * 注意：只在本层规范化，绝不改动落盘许可证与验签算法，历史许可证仍可验签。
     */
    public function features()
    {
        $st = $this->status();
        if (empty($st['valid'])) {
            return [];
        }
        $raw = is_array(isset($st['features']) ? $st['features'] : null) ? $st['features'] : [];
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_int($k)) {
                // 历史索引数组项：值是功能名，如 ["geo","seo"]
                $name = trim((string) $v);
                if ($name !== '') {
                    $out[$name] = true;
                }
            } elseif (is_string($k) && $k !== '') {
                // 当前关联数组项：键是功能名，值决定是否开启
                $out[$k] = (bool) $v;
            }
        }
        return $out;
    }
    /** 功能开关：status 无效时一律关闭 */
    public function hasFeature($name)
    {
        $features = $this->features();
        return !empty($features[$name]);
    }
    /** 是否需要 24 小时同步 */
    public function needsSync()
    {
        $rt = $this->storage->runtime();
        $last = isset($rt['last_sync_at']) ? $rt['last_sync_at'] : null;
        if (!is_string($last) || $last === '') {
            return true;
        }
        $ts = strtotime($last);
        return $ts === false || time() - $ts >= self::SYNC_INTERVAL;
    }
    /** 第一步：申请激活挑战（仅 HTTP 文件验证） */
    public function requestActivation($licenseKey, $method = 'http_file')
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            return $this->fail('MISSING_LICENSE_KEY', '请填写授权码');
        }
        $method = 'http_file';
        // 验证方式已收敛为仅 HTTP 文件，忽略传入值
        if ($this->host === '') {
            return $this->fail('INVALID_DOMAIN', '无法识别当前站点域名');
        }
        $inst = $this->storage->installation();
        $res = $this->client->request(['license_key' => $licenseKey, 'domain' => $this->host, 'method' => $method, 'installation_id' => $inst['installation_id'], 'install_public_key' => $inst['install_public_key'], 'client_version' => self::VERSION]);
        if (empty($res['ok'])) {
            return $this->failResponse($res);
        }
        // 授权中心只校验注册主域（如 cms.wang）的 /.well-known/...，放 mini 子域无效。
        // 若主站与本站同机同面板，自动把验证文件写进主域 webroot，免去手工放文件的失败循环。
        $auto = $this->autoPlaceVerificationFile((string) (isset($res['licensed_domain_hint']) ? $res['licensed_domain_hint'] : $this->host), (string) (isset($res['record_value']) ? $res['record_value'] : ''), (string) (isset($res['well_known_path']) ? $res['well_known_path'] : '/.well-known/sumly-license-verification.txt'));
        $this->storage->saveActivation(['challenge_id' => (string) (isset($res['challenge_id']) ? $res['challenge_id'] : ''), 'method' => (string) (isset($res['method']) ? $res['method'] : $method), 'record_name' => (string) (isset($res['record_name']) ? $res['record_name'] : ''), 'record_value' => (string) (isset($res['record_value']) ? $res['record_value'] : ''), 'well_known_path' => (string) (isset($res['well_known_path']) ? $res['well_known_path'] : '/.well-known/sumly-license-verification.txt'), 'expires_at' => (string) (isset($res['expires_at']) ? $res['expires_at'] : ''), 'license_key' => $licenseKey, 'licensed_domain_hint' => (string) (isset($res['licensed_domain_hint']) ? $res['licensed_domain_hint'] : $this->host), 'auto_placed' => $auto['ok'], 'auto_place_path' => $auto['path'], 'auto_place_note' => $auto['note'], 'created_at' => date('c')]);
        return ['ok' => true, 'challenge' => $res, 'auto_placed' => $auto['ok'], 'auto_place_note' => $auto['note']];
    }
    /**
     * 自动放置 HTTP 域名验证文件到注册主域的 webroot。
     * 仅当主站与本站同机、且 PHP 进程对该目录有写权限时成功；否则降级为手动放置。
     *
     * @return array{ok:bool,path:string,note:string}
     */
    private function autoPlaceVerificationFile($registrable, $recordValue, $wellKnownPath)
    {
        $registrable = strtolower(trim($registrable));
        if ($registrable === '' || $recordValue === '') {
            return ['ok' => false, 'path' => '', 'note' => '授权中心未返回验证信息'];
        }
        // 域名白名单，杜绝路径穿越
        if (!preg_match('/^[a-z0-9][a-z0-9.-]*$/', $registrable)) {
            return ['ok' => false, 'path' => '', 'note' => '注册主域格式异常，已跳过自动放置'];
        }
        $rel = ltrim($wellKnownPath, '/');
        if ($rel === '' || strpos($rel, '..') !== false) {
            $rel = '.well-known/sumly-license-verification.txt';
        }
        $root = \Mini\Loader::root();
        // 例：/www/wwwroot/mini.cms.wang
        $parent = dirname($root);
        // 例：/www/wwwroot
        $all = $this->storage->all();
        $custom = trim((string) (isset($all['license_verification_webroot']) ? $all['license_verification_webroot'] : ''));
        $candidates = [];
        if ($custom !== '') {
            $candidates[] = $custom;
        }
        // 宝塔/常见面板：兄弟目录即主域；再兼容 www.主域
        $candidates[] = $parent . '/' . $registrable;
        $candidates[] = $parent . '/www.' . $registrable;
        foreach (array_unique($candidates) as $base) {
            $base = rtrim($base, '/');
            if ($base === '' || !is_dir($base)) {
                continue;
            }
            $file = $base . '/' . $rel;
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (!is_dir($dir)) {
                continue;
            }
            if (@file_put_contents($file, $recordValue) !== false) {
                return ['ok' => true, 'path' => $file, 'note' => '验证文件已自动部署到注册主站'];
            }
        }
        return ['ok' => false, 'path' => '', 'note' => '主站不在本机或无写权限，请手动放置验证文件'];
    }
    /** 第三步：客户完成 HTTP 文件验证后确认，验签通过才落盘 */
    public function confirmActivation()
    {
        $act = $this->storage->activation();
        $challengeId = trim((string) (isset($act['challenge_id']) ? $act['challenge_id'] : ''));
        $licenseKey = trim((string) (isset($act['license_key']) ? $act['license_key'] : ''));
        if ($challengeId === '' || $licenseKey === '') {
            return $this->fail('NO_PENDING_ACTIVATION', '没有待确认的激活挑战，请先申请激活');
        }
        $inst = $this->storage->installation();
        $res = $this->client->confirm(['license_key' => $licenseKey, 'challenge_id' => $challengeId, 'domain' => $this->host, 'installation_id' => $inst['installation_id'], 'install_public_key' => $inst['install_public_key'], 'client_version' => self::VERSION]);
        if (empty($res['ok'])) {
            return $this->failResponse($res);
        }
        $license = isset($res['license']) ? $res['license'] : null;
        if (!is_array($license) || $license === []) {
            return $this->fail('LICENSE_MISSING', '授权中心未返回许可证');
        }
        if (!$this->verifyLicense($license)) {
            return $this->fail('BAD_LICENSE_SIGNATURE', '许可证签名校验失败，未写入本地');
        }
        if ((string) (isset($license['product']) ? $license['product'] : '') !== 'sumlycms-mini') {
            return $this->fail('WRONG_PRODUCT', '许可证产品标识不匹配');
        }
        $licensed = (string) (isset($license['licensed_domain']) ? $license['licensed_domain'] : '');
        if ($this->host !== '' && $licensed !== '' && !$this->normalizer->isCovered($this->host, $licensed)) {
            return $this->fail('DOMAIN_NOT_COVERED', '当前域名不在授权覆盖范围内');
        }
        $this->storage->saveLicense($license);
        $this->storage->setRuntime(['last_sync_at' => date('c'), 'last_sync_result' => 'activated', 'sync_error' => '', 'status_override' => '']);
        $this->storage->clearActivation();
        $this->invalidateStatus();
        return ['ok' => true, 'license' => $license, 'status' => $this->status()];
    }
    /** 24 小时同步：验证签名响应，只更新远端状态快照 */
    public function sync()
    {
        $license = $this->storage->license();
        if ($license === null) {
            return $this->fail('NOT_ACTIVATED', '尚未激活授权');
        }
        $inst = $this->storage->installation();
        $ts = date('c');
        $nonce = strtoupper(bin2hex(random_bytes(12)));
        $licensed = (string) (isset($license['licensed_domain']) ? $license['licensed_domain'] : '');
        $req = ['license_id' => (string) (isset($license['license_id']) ? $license['license_id'] : ''), 'installation_id' => $inst['installation_id'], 'licensed_domain' => $licensed, 'current_host' => $this->host, 'timestamp' => $ts, 'nonce' => $nonce, 'client_version' => self::VERSION];
        try {
            try {
                try {
                    try {
                        $req['installation_signature'] = LicenseVerifier::signInstallation($req, $inst['install_secret_key']);
                    } catch (UnavailableException $e) {
                        $this->unavailableReason = $e->getMessage();
                        $this->storage->setRuntime(['sync_error' => 'ENV_UNAVAILABLE']);
                        $this->invalidateStatus();
                        return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
                    }
                } catch (UnavailableException $e) {
                    $this->unavailableReason = $e->getMessage();
                    $this->storage->setRuntime(['sync_error' => 'ENV_UNAVAILABLE']);
                    $this->invalidateStatus();
                    return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
                }
            } catch (UnavailableException $e) {
                $this->unavailableReason = $e->getMessage();
                $this->storage->setRuntime(['sync_error' => 'ENV_UNAVAILABLE']);
                $this->invalidateStatus();
                return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
            }
        } catch (UnavailableException $e) {
            $this->unavailableReason = $e->getMessage();
            $this->storage->setRuntime(['sync_error' => 'ENV_UNAVAILABLE']);
            $this->invalidateStatus();
            return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
        }
        $res = $this->client->sync($req);
        if (empty($res['ok'])) {
            $this->storage->setRuntime(['sync_error' => (string) (isset($res['code']) ? $res['code'] : 'SYNC_FAILED')]);
            $this->invalidateStatus();
            return $this->failResponse($res);
        }
        if (!$this->verifyResponse($res)) {
            $this->storage->setRuntime(['sync_error' => 'BAD_RESPONSE_SIGNATURE']);
            return $this->fail('BAD_RESPONSE_SIGNATURE', '同步响应签名校验失败');
        }
        $remote = strtolower((string) (isset($res['status']) ? $res['status'] : 'active'));
        $override = in_array($remote, ['revoked', 'suspended', 'expired'], true) ? $remote : '';
        $this->storage->setRuntime(['last_sync_at' => (string) (isset($res['server_time']) ? $res['server_time'] : date('c')), 'last_sync_result' => $remote, 'sync_error' => '', 'status_override' => $override]);
        $this->invalidateStatus();
        return ['ok' => true, 'status' => $this->status(), 'remote' => $res];
    }
    /** 强制在线状态查询（后台按钮用） */
    public function onlineStatus()
    {
        $license = $this->storage->license();
        if ($license === null) {
            return $this->fail('NOT_ACTIVATED', '尚未激活授权');
        }
        $inst = $this->storage->installation();
        $res = $this->client->status(['license_id' => (string) (isset($license['license_id']) ? $license['license_id'] : ''), 'installation_id' => $inst['installation_id'], 'client_version' => self::VERSION]);
        if (empty($res['ok'])) {
            return $this->failResponse($res);
        }
        if (!$this->verifyResponse($res)) {
            return $this->fail('BAD_RESPONSE_SIGNATURE', '状态响应签名校验失败');
        }
        $remote = strtolower((string) (isset($res['status']) ? $res['status'] : 'active'));
        $override = in_array($remote, ['revoked', 'suspended', 'expired'], true) ? $remote : '';
        $this->storage->setRuntime(['last_sync_at' => (string) (isset($res['server_time']) ? $res['server_time'] : date('c')), 'last_sync_result' => $remote, 'sync_error' => '', 'status_override' => $override]);
        $this->invalidateStatus();
        return ['ok' => true, 'status' => $this->status(), 'remote' => $res];
    }
    /** 清除本地授权（保留安装身份） */
    public function clearLicense()
    {
        $this->storage->clearLicense();
        $this->invalidateStatus();
        return ['ok' => true, 'status' => $this->status()];
    }
    public function installation()
    {
        return $this->storage->installation();
    }
    public function pslInfo()
    {
        return $this->normalizer->pslInfo();
    }
    public function storage()
    {
        return $this->storage;
    }
    private function verifyLicense($license)
    {
        $keyId = (string) (isset($license['key_id']) ? $license['key_id'] : '');
        $pub = $this->storage->publicKey($keyId);
        try {
            return LicenseVerifier::verifyLicense($license, $pub);
        } catch (UnavailableException $e) {
            $this->unavailableReason = $e->getMessage();
            return false;
        }
    }
    private function verifyResponse($res)
    {
        $keyId = (string) (isset($res['key_id']) ? $res['key_id'] : $this->storage->defaultKeyId());
        $pub = $this->storage->publicKey($keyId);
        try {
            return LicenseVerifier::verifyResponse($res, $pub);
        } catch (UnavailableException $e) {
            $this->unavailableReason = $e->getMessage();
            return false;
        }
    }
    /** @param array<string,mixed> $res */
    private function failResponse($res)
    {
        $code = (string) (isset($res['code']) ? $res['code'] : (isset($res['error']) ? $res['error'] : 'LICENSE_REQUEST_FAILED'));
        $msg = (string) (isset($res['message']) ? $res['message'] : (isset($res['msg']) ? $res['msg'] : $this->messageOfCode($code)));
        return ['ok' => false, 'code' => $code, 'error' => $code, 'message' => $msg, 'response' => $res];
    }
    private function fail($code, $message)
    {
        return ['ok' => false, 'code' => $code, 'error' => $code, 'message' => $message];
    }
    private function messageOfCode($code)
    {
        $map = ['LICENSE_NOT_FOUND' => '授权码不存在', 'LICENSE_EXPIRED' => '授权码已过期', 'DOMAIN_MISMATCH' => '当前域名与授权中心可见域名不一致', 'DOMAIN_ALREADY_BOUND' => '该授权码已绑定其他注册主域名', 'DOMAIN_NOT_COVERED' => '当前域名不在授权覆盖范围内', 'VERIFICATION_FAILED' => 'HTTP 文件所有权验证未通过，请检查文件是否已放到网站根目录', 'CHALLENGE_EXPIRED' => '验证挑战已过期，请重新申请', 'CHALLENGE_USED' => '验证挑战已使用，请重新申请', 'NONCE_REPLAY' => '请求已被使用，请重试', 'BAD_TIMESTAMP' => '请求时间无效，请检查服务器时间', 'NETWORK_ERROR' => '无法连接授权中心'];
        return isset($map[$code]) ? $map[$code] : '授权请求失败：' . $code;
    }
}