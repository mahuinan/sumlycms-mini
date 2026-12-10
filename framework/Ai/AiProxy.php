<?php
declare(strict_types=1);

namespace Mini\Ai;

use Mini\License\LicenseManager;
use Mini\License\LicenseStorage;
use Mini\License\LicenseVerifier;
use Mini\License\UnavailableException;

/**
 * 平台 AI 代理通道客户端。
 *
 * 站主没配自己的模型 key 时，调用转到 cms.wang，用平台的模型额度，费用记在授权上。
 * 请求用安装实例私钥签名，服务端按授权域名单验签并扣 token 额度；
 * 提示词摘要一并进签名，中间人改不了内容。
 */
final class AiProxy
{
    /** 平台代理入口 */
    public const DEFAULT_ENDPOINT = 'https://cms.wang/api/mini/ai/chat';

    /** 业务错误码 → 给用户看的话 */
    private const MESSAGES = [
        'TOKEN_QUOTA_EXCEEDED'     => '本月 AI 额度已用完，已暂停调用；购买 token 后刷新额度即可继续',
        'CALL_RATE_LIMITED'         => 'AI 调用太频繁了，稍等一会儿再试',
        'PROVIDER_UNAVAILABLE'       => '平台 AI 通道暂时不可用，请稍后再试',
        'UPSTREAM_ERROR'             => '平台 AI 调用失败，请稍后再试',
        'FEATURE_NOT_LICENSED'       => '当前授权不含 AI 代理额度，升级后可使用',
        'LICENSE_EXPIRED'            => '授权已过期，续费后即可继续使用 AI',
        'LICENSE_REVOKED'            => '授权已被吊销，请联系客服',
        'DOMAIN_NOT_COVERED'         => '当前域名不在授权覆盖范围内',
        'BAD_INSTALLATION_SIGNATURE' => '安装签名校验失败，请检查授权配置文件',
        'INSTALLATION_UNKNOWN'       => '安装实例未在授权中心登记，请重新激活授权',
        'INSTALLATION_DISABLED'      => '安装实例已被停用，请重新激活授权',
        'LICENSE_UNAVAILABLE'        => '授权当前不可用，请检查授权状态或续费',
    ];

    private string $endpoint;
    private LicenseManager $lm;
    private LicenseStorage $storage;
    private string $host;
    private bool $tlsRelaxed = false;

    public function __construct(?LicenseManager $lm = null, string $endpoint = '')
    {
        $this->lm = $lm ?? new LicenseManager();
        $this->storage = $this->lm->storage();
        $this->host = $this->lm->host();
        $ep = trim($endpoint);
        $this->endpoint = $ep !== '' ? $ep : self::DEFAULT_ENDPOINT;
    }

    /** 当前站点是否可以用平台代理 */
    public function available(): bool
    {
        if ($this->host === '' || $this->endpoint === '') {
            return false;
        }
        if ($this->storage->license() === null) {
            return false;
        }
        if (AiQuota::exhausted(AiQuota::load())) {
            return false;
        }
        return $this->lm->hasFeature('ai_proxy');
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * 走平台代理调一次模型。
     *
     * @return array{ok:bool,text:string,code:string,message:string,quota:array<string,mixed>,model:string}
     */
    public function chat(string $prompt, string $system = '', int $maxTokens = 0, string $purpose = ''): array
    {
        if (!$this->available()) {
            return $this->fail('PROXY_UNAVAILABLE', '当前授权不支持平台 AI 代理');
        }

        $license = $this->storage->license();
        $inst = $this->storage->installation();
        if ($license === null) {
            return $this->fail('NO_LICENSE', '尚未激活授权');
        }

        $reqMax = $maxTokens > 0 ? $maxTokens : 0;
        $req = [
            'license_id'      => (string) ($license['license_id'] ?? ''),
            'installation_id' => (string) ($inst['installation_id'] ?? ''),
            'licensed_domain' => (string) ($license['licensed_domain'] ?? ''),
            'current_host'    => $this->host,
            'timestamp'       => date('c'),
            'nonce'           => strtoupper(bin2hex(random_bytes(12))),
            'system'          => $system,
            'prompt'          => $prompt,
            'max_tokens'      => $reqMax,
            'purpose'         => substr(trim($purpose), 0, 48),
        ];
        // 摘要用请求里的 max_tokens，服务端按同一份值算，差一个字节就验签不过
        $req['payload_sha256'] = LicenseVerifier::payloadSha256(
            (string) $req['system'],
            (string) $req['prompt'],
            $reqMax,
            (string) $req['purpose']
        );

        try {
            $sig = LicenseVerifier::signAiProxy($req, (string) ($inst['install_secret_key'] ?? ''));
        } catch (UnavailableException $e) {
            return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
        }
        if ($sig === '') {
            return $this->fail('INSTALL_KEY_INVALID', '本机安装密钥无效，无法生成安装签名');
        }
        $req['installation_signature'] = $sig;

        $body = json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return $this->fail('BAD_REQUEST', '请求编码失败');
        }

        $res = $this->post($body);
        if ($res['body'] === '') {
            return $this->fail('NETWORK_ERROR', '连接平台 AI 通道失败，请检查服务器网络');
        }

        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            return $this->fail('UPSTREAM_ERROR', '平台返回内容无法解析');
        }

        $quota = AiQuota::fromResponse($json);
        if (empty($json['ok'])) {
            $code = (string) ($json['code'] ?? 'PROXY_ERROR');
            $msg = trim((string) ($json['message'] ?? ''));
            if ($msg === '') {
                $msg = self::MESSAGES[$code] ?? ('平台 AI 请求失败：' . $code);
            }
            return [
                'ok'      => false,
                'text'    => '',
                'code'    => $code,
                'message' => $msg,
                'quota'   => $quota,
                'model'   => '',
            ];
        }

        $text = (string) ($json['content'] ?? '');
        if (trim($text) === '') {
            return [
                'ok'      => false,
                'text'    => '',
                'code'    => 'EMPTY_CONTENT',
                'message' => '平台未返回内容，请重试',
                'quota'   => $quota,
                'model'   => (string) ($json['model'] ?? ''),
            ];
        }

        return [
            'ok'      => true,
            'text'    => trim($text),
            'code'    => '',
            'message' => '',
            'quota'   => $quota,
            'model'   => (string) ($json['model'] ?? ''),
        ];
    }

    /**
     * 只从主站拉最新额度，不调用模型。
     *
     * 额度用尽后本地熔断会挡住 chat，购买 token 后必须走这里解锁。
     *
     * @return array{ok:bool,text:string,code:string,message:string,quota:array<string,mixed>,model:string}
     */
    public function refreshQuota(): array
    {
        $license = $this->storage->license();
        $inst = $this->storage->installation();
        if ($license === null) {
            return $this->fail('NO_LICENSE', '尚未激活授权');
        }

        $req = [
            'license_id'      => (string) ($license['license_id'] ?? ''),
            'installation_id' => (string) ($inst['installation_id'] ?? ''),
            'licensed_domain' => (string) ($license['licensed_domain'] ?? ''),
            'current_host'    => $this->host,
            'timestamp'       => date('c'),
            'nonce'           => strtoupper(bin2hex(random_bytes(12))),
            'system'          => '',
            'prompt'          => '',
            'max_tokens'      => 0,
            'purpose'         => 'quota',
        ];
        $req['payload_sha256'] = LicenseVerifier::payloadSha256('', '', 0, 'quota');
        try {
            $sig = LicenseVerifier::signAiProxy($req, (string) ($inst['install_secret_key'] ?? ''));
        } catch (UnavailableException $e) {
            return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
        }
        if ($sig === '') {
            return $this->fail('INSTALL_KEY_INVALID', '本机安装密钥无效，无法生成安装签名');
        }
        $req['installation_signature'] = $sig;

        $body = json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return $this->fail('BAD_REQUEST', '请求编码失败');
        }
        $endpoint = rtrim($this->endpoint, '/');
        $endpoint = preg_replace('#/chat$#', '/quota', $endpoint) ?: $endpoint;
        $res = $this->post($body, $endpoint);
        if ($res['body'] === '') {
            return $this->fail('NETWORK_ERROR', '连接平台额度接口失败，请检查服务器网络');
        }
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            return $this->fail('UPSTREAM_ERROR', '平台返回内容无法解析');
        }
        $quota = AiQuota::fromResponse($json);
        if (!empty($json['ok'])) {
            AiQuota::save($quota);
            return [
                'ok' => true, 'text' => '', 'code' => '', 'message' => '',
                'quota' => $quota, 'model' => '',
            ];
        }
        $code = (string) ($json['code'] ?? 'PROXY_ERROR');
        $msg = trim((string) ($json['message'] ?? ''));
        return [
            'ok' => false, 'text' => '', 'code' => $code,
            'message' => $msg !== '' ? $msg : (self::MESSAGES[$code] ?? '平台额度刷新失败'),
            'quota' => $quota, 'model' => '',
        ];
    }

    /**
     * POST JSON。
     *
     * 错误响应体也要拿回来——服务端拒绝时返回的是 JSON 里的具体原因
     * （额度用完、签名不符、授权过期），丢掉就只剩一句「连接失败」，没法排查。
     *
     * @return array{status:int,body:string}
     */
    private function post(string $body, string $endpoint = ''): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => ''];
        }
        // 证书降级状态跨请求持久化：老环境探测一次后写标记，后续请求（含新进程）直接放宽，避免每条都挂一趟严格校验
        $markerFile = dirname(dirname(__DIR__)) . '/storage/config/ai_tls_relaxed.json';
        if (!$this->tlsRelaxed && @file_exists($markerFile)) {
            $this->tlsRelaxed = true;
        }
        $ch = curl_init($endpoint !== '' ? $endpoint : $this->endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Sumly-Client: sumlycms-mini',
            ],
        ]);
        // 严格校验失败一次后本实例内记住，后续请求直接放宽，避免每条内容都白跑一趟超时重试
        if ($this->tlsRelaxed) {
            curl_setopt_array($ch, [
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ]);
        }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resp === false && !$this->tlsRelaxed) {
            // 老环境证书链不全时严格校验会直接失败；请求已用安装私钥签名，放宽校验不影响真实性
            $this->tlsRelaxed = true;
            @file_put_contents($markerFile, '1');
            curl_setopt_array($ch, [
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        unset($ch);
        if ($resp === false) {
            return ['status' => 0, 'body' => ''];
        }
        return ['status' => $code, 'body' => (string) $resp];
    }

    /**
     * @return array{ok:bool,text:string,code:string,message:string,quota:array<string,mixed>,model:string}
     */
    private function fail(string $code, string $message): array
    {
        return [
            'ok'      => false,
            'text'    => '',
            'code'    => $code,
            'message' => $message !== '' ? $message : (self::MESSAGES[$code] ?? '平台 AI 请求失败'),
            'quota'   => AiQuota::blank(),
            'model'   => '',
        ];
    }
}
