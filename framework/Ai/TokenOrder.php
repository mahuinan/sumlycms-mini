<?php
declare(strict_types=1);

namespace Mini\Ai;

use Mini\License\LicenseManager;
use Mini\License\LicenseVerifier;
use Mini\License\UnavailableException;

/**
 * 平台 token 加购通道客户端。
 *
 * 用安装实例私钥签名，向 cms.wang 创建 token 订单并轮询到账状态。
 * 签名规范与 AI 代理一致，业务参数进 payload 摘要，中间人改不了套餐/订单号。
 */
final class TokenOrder
{
    public const DEFAULT_ENDPOINT = 'https://cms.wang/api/mini/token';

    private LicenseManager $lm;
    private string $endpoint;
    private string $host;

    public function __construct(?LicenseManager $lm = null, string $endpoint = '')
    {
        $this->lm = $lm ?? new LicenseManager();
        $this->host = $this->lm->host();
        $ep = trim($endpoint);
        $this->endpoint = $ep !== '' ? $ep : self::DEFAULT_ENDPOINT;
    }

    /**
     * 创建 token 订单，返回扫码地址与轮询凭证。
     *
     * @return array{ok:bool,qr_url:string,order_no:string,t:string,tokens:int,price:float,code:string,message:string}
     */
    public function order(string $pack): array
    {
        $pack = preg_match('/^[a-z0-9]+$/', $pack) ? $pack : '';
        if ($pack === '') {
            return $this->fail('BAD_PACK', '套餐无效');
        }
        $res = $this->call('order', 'token_order', $pack);
        if (empty($res['ok'])) {
            return $res;
        }
        return [
            'ok'       => true,
            'qr_url'   => (string) ($res['qr_url'] ?? ''),
            'order_no' => (string) ($res['order_no'] ?? ''),
            't'        => (string) ($res['t'] ?? ''),
            'tokens'   => (int) ($res['tokens'] ?? 0),
            'price'    => (float) ($res['price'] ?? 0),
            'code'     => 'OK',
            'message'  => '',
        ];
    }

    /**
     * 查询订单支付状态。
     *
     * @return array{ok:bool,status:string,tokens:int,code:string,message:string}
     */
    public function status(string $orderNo): array
    {
        if (!preg_match('/^TOK[A-Z0-9]+$/', $orderNo)) {
            return $this->fail('BAD_ORDER', '订单号无效');
        }
        $res = $this->call('status', 'token_status', $orderNo);
        if (empty($res['ok'])) {
            return $res;
        }
        return [
            'ok'     => true,
            'status' => (string) ($res['status'] ?? 'pending'),
            'tokens' => (int) ($res['tokens'] ?? 0),
            'code'   => 'OK',
            'message'=> '',
        ];
    }

    /** @return array<string,mixed> */
    private function call(string $action, string $purpose, string $system): array
    {
        $storage = $this->lm->storage();
        $license = $storage->license();
        $inst = $storage->installation();
        if ($license === null) {
            return $this->fail('NO_LICENSE', '尚未激活授权');
        }
        $licenseId = (string) ($license['license_id'] ?? '');

        $req = [
            'license_id'      => $licenseId,
            'installation_id' => (string) ($inst['installation_id'] ?? ''),
            'licensed_domain' => (string) ($license['licensed_domain'] ?? ''),
            'current_host'    => $this->host,
            'timestamp'       => date('c'),
            'nonce'           => strtoupper(bin2hex(random_bytes(12))),
            'system'          => $system,
            'prompt'          => $licenseId,
            'max_tokens'      => 0,
            'purpose'         => $purpose,
        ];
        $req['payload_sha256'] = LicenseVerifier::payloadSha256(
            $system, $licenseId, 0, $purpose
        );
        try {
            $sig = LicenseVerifier::signAiProxy($req, (string) ($inst['install_secret_key'] ?? ''));
        } catch (UnavailableException $e) {
            return $this->fail('ENV_UNAVAILABLE', $e->getMessage());
        }
        if ($sig === '') {
            return $this->fail('INSTALL_KEY_INVALID', '本机安装密钥无效，无法下单');
        }
        $req['installation_signature'] = $sig;
        $req['pack'] = $system;

        $body = json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return $this->fail('BAD_REQUEST', '请求编码失败');
        }
        if (!function_exists('curl_init')) {
            return $this->fail('ENV_UNAVAILABLE', '缺少 curl 扩展，无法连接平台');
        }
        $ch = curl_init(rtrim($this->endpoint, '/') . '/' . $action);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Sumly-Client: sumlycms-mini'],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        if ($resp === false) {
            return $this->fail('NETWORK_ERROR', '连接平台失败，请检查服务器网络');
        }
        $json = json_decode((string) $resp, true);
        if (!is_array($json)) {
            return $this->fail('UPSTREAM_ERROR', '平台返回内容无法解析（' . $code . '）');
        }
        if (empty($json['ok'])) {
            return [
                'ok' => false,
                'code' => (string) ($json['code'] ?? 'UPSTREAM_ERROR'),
                'message' => (string) ($json['message'] ?? '平台请求失败'),
            ];
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function fail(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
