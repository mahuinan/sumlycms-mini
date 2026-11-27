<?php
declare(strict_types=1);

namespace Mini\License;

/**
 * 授权中心 HTTP 客户端。
 * 只负责 v1 API 调用与 JSON 解析；验签与业务判断交给 LicenseVerifier / LicenseManager。
 */
final class LicenseClient
{
    private string $server;
    private string $version;

    public function __construct(string $server = 'https://cms.wang', string $version = '1.0.0')
    {
        $server = trim($server);
        $this->server = $server !== '' ? rtrim($server, '/') : 'https://cms.wang';
        $this->version = $version !== '' ? $version : '1.0.0';
    }

    /** @param array<string,mixed> $in */
    public function request(array $in): array
    {
        return $this->post('request', $in);
    }

    /** @param array<string,mixed> $in */
    public function confirm(array $in): array
    {
        return $this->post('confirm', $in);
    }

    /** @param array<string,mixed> $in */
    public function sync(array $in): array
    {
        return $this->post('sync', $in);
    }

    /** @param array<string,mixed> $in */
    public function status(array $in): array
    {
        return $this->post('status', $in);
    }

    /** @param array<string,mixed> $in */
    private function post(string $action, array $in): array
    {
        // sync 请求的安装签名覆盖 timestamp/nonce，必须由调用方先固定；其他端点在此补齐。
        if (!isset($in['timestamp']) || trim((string) $in['timestamp']) === '') {
            $in['timestamp'] = date('c');
        }
        if (!isset($in['nonce']) || trim((string) $in['nonce']) === '') {
            $in['nonce'] = $this->nonce();
        }
        if (!isset($in['client_version']) || trim((string) $in['client_version']) === '') {
            $in['client_version'] = $this->version;
        }
        $url = $this->server . '/api/license/v1/' . $action;
        $json = (string) json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $body = '';
        $http = 0;
        $err = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $json,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json; charset=utf-8',
                        'Accept: application/json',
                        'User-Agent: SumlyCMS-Mini-License/' . $this->version,
                    ],
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_FOLLOWLOCATION => false,
                ]);
                $raw = curl_exec($ch);
                if (is_string($raw)) {
                    $body = $raw;
                } else {
                    $err = (string) curl_error($ch);
                }
                $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            }
        }

        if ($body === '') {
            if (function_exists('http_get_last_response_headers')) {
                // PHP 8.5+：流包装器不再填局部响应头变量，用官方函数取
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => "Content-Type: application/json; charset=utf-8\r\n"
                                  . "Accept: application/json\r\n"
                                  . 'User-Agent: SumlyCMS-Mini-License/' . $this->version . "\r\n",
                        'content' => $json,
                        'timeout' => 20,
                        'ignore_errors' => true,
                    ],
                    'ssl' => [
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                        'allow_self_signed' => false,
                    ],
                ]);
                $raw = @file_get_contents($url, false, $ctx);
                if (is_string($raw)) {
                    $body = $raw;
                } elseif ($err === '') {
                    $err = '网络请求失败';
                }
                $last = http_get_last_response_headers();
                if (is_array($last)) {
                    foreach ($last as $line) {
                        if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $line, $m)) {
                            $http = (int) $m[1];
                        }
                    }
                }
            } else {
                // 低版本：走只在老版本上载入的 LegacyHttp，请求与读响应头在同一作用域
                $r = LegacyHttp::post($url, $json, 'SumlyCMS-Mini-License/' . $this->version);
                $body = $r['body'];
                $http = $r['http'];
                if ($body === '' && $err === '') {
                    $err = $r['error'];
                }
            }
        }

        if ($body === '') {
            return ['ok' => false, 'code' => 'NETWORK_ERROR', 'error' => $err !== '' ? $err : '授权中心无响应'];
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return [
                'ok' => false,
                'code' => 'BAD_RESPONSE',
                'error' => '授权中心返回格式异常',
                'http' => $http,
                'raw' => substr($body, 0, 120),
            ];
        }
        $data['http'] = $http;
        if (!isset($data['code']) && isset($data['error'])) {
            $data['code'] = (string) $data['error'];
        }
        return $data;
    }

    private function nonce(): string
    {
        try {
            return strtoupper(bin2hex(random_bytes(12)));
        } catch (\Throwable $e) {
            return strtoupper(md5((string) microtime(true) . (string) mt_rand()));
        }
    }
}
