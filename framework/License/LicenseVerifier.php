<?php
declare(strict_types=1);

namespace Mini\License;

/**
 * Ed25519 本地验签与安装实例签名。
 * 客户端只持有公钥；验签失败一律不生效。
 */
final class LicenseVerifier
{
    /** 与服务端 SigningService::SIGNED_FIELDS 必须完全一致 */
    private const SIGNED_FIELDS = [
        'license_id','product','license_type','licensed_domain',
        'include_www','include_subdomains','max_subdomains','max_installations',
        'issued_at','expires_at','status','features','version_permissions',
        'grace_days','key_id',
    ];

    public static function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached')
            && function_exists('sodium_crypto_sign_detached')
            && defined('SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES');
    }

    /** @return array{public:string,secret:string} base64 raw key */
    public static function generateKeyPair(): array
    {
        self::assertSodium();
        $pair = sodium_crypto_sign_keypair();
        return [
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
    }

    /** 验证许可证签名；公钥按 key_id 从 license_keys.json 取 */
    public static function verifyLicense(array $license, string $publicKeyBase64): bool
    {
        self::assertSodium();
        $kid = (string) ($license['key_id'] ?? '');
        $sigB64 = (string) ($license['signature'] ?? '');
        if ($kid === '' || $sigB64 === '' || $publicKeyBase64 === '') {
            return false;
        }
        $pub = base64_decode($publicKeyBase64, true);
        $sig = base64_decode($sigB64, true);
        if ($pub === false || $sig === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($sig, self::canonical($license), $pub);
    }

    /**
     * 验证 sync/status 响应签名。
     * 服务端 signResponse 后由入口追加 request_id，因此验签时必须忽略 request_id。
     */
    public static function verifyResponse(array $resp, string $publicKeyBase64): bool
    {
        self::assertSodium();
        $kid = (string) ($resp['key_id'] ?? '');
        $sigB64 = (string) ($resp['signature'] ?? '');
        if ($kid === '' || $sigB64 === '' || $publicKeyBase64 === '') {
            return false;
        }
        $pub = base64_decode($publicKeyBase64, true);
        $sig = base64_decode($sigB64, true);
        if ($pub === false || $sig === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($sig, self::responseCanonical($resp), $pub);
    }

    /** 安装实例请求签名（供 sync 请求使用），与服务端 installationCanonical 一致 */
    public static function signInstallation(array $request, string $secretKeyBase64): string
    {
        self::assertSodium();
        $secret = base64_decode($secretKeyBase64, true);
        if ($secret === false) {
            return '';
        }
        return base64_encode(sodium_crypto_sign_detached(self::installationCanonical($request), $secret));
    }

    /** 许可证规范化签名串：字段白名单 + ksort + 固定类型转换 */
    public static function canonical(array $payload): string
    {
        $p = [];
        foreach (self::SIGNED_FIELDS as $f) {
            $v = $payload[$f] ?? null;
            if (is_bool($v)) {
                $v = $v ? '1' : '0';
            } elseif ($v === null) {
                $v = '';
            } elseif (is_array($v)) {
                // 服务端 version_permissions 为空对象，json_decode(assoc) 后变成空数组。
                // 这里按对象序列化，保持与服务端 stdClass 的规范化结果一致。
                if ($f === 'version_permissions' && $v === []) {
                    $v = '{}';
                } else {
                    $v = self::json($v);
                }
            } elseif ($v instanceof \stdClass) {
                $v = self::json($v);
            } elseif (!is_scalar($v)) {
                $v = '';
            } else {
                $v = (string) $v;
            }
            $p[$f] = $v;
        }
        ksort($p, SORT_STRING);
        $parts = [];
        foreach ($p as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode("\n", $parts);
    }

    /** 与服务端 SigningService::signResponse 的规范化算法一致 */
    public static function responseCanonical(array $resp): string
    {
        $r = $resp;
        // request_id 由 API 入口签名后追加，http 由客户端解析时追加，均不参与验签
        unset($r['signature'], $r['key_id'], $r['request_id'], $r['http']);
        ksort($r, SORT_STRING);
        $parts = [];
        foreach ($r as $k => $v) {
            if (is_bool($v)) {
                $v = $v ? '1' : '0';
            } elseif (is_array($v) || $v instanceof \stdClass) {
                $v = self::json($v);
            } elseif ($v === null) {
                $v = '';
            }
            $parts[] = $k . '=' . (string) $v;
        }
        return implode("\n", $parts);
    }

    /** 与服务端 LicenseServiceV2::installationCanonical 一致 */
    public static function installationCanonical(array $in): string
    {
        $keys = ['license_id','installation_id','licensed_domain','current_host','timestamp','nonce'];
        $p = [];
        foreach ($keys as $k) {
            $p[$k] = (string) ($in[$k] ?? '');
        }
        ksort($p, SORT_STRING);
        $parts = [];
        foreach ($p as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode("\n", $parts);
    }

    private static function json($v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function assertSodium(): void
    {
        if (!self::available()) {
            throw new \RuntimeException('当前 PHP 环境缺少 Sodium 扩展，无法校验授权');
        }
    }
}
