<?php
declare(strict_types=1);

namespace Mini\License;

/**
 * 低版本 PHP 的 HTTP 流请求兜底（只在没有 http_get_last_response_headers() 时载入）。
 *
 * PHP 8.5 起，函数作用域里的 $http_response_header 不再被填充，
 * 官方改用 http_get_last_response_headers()。这个文件只在 8.5 以下
 * 才会被载入，所以里面可以照常用旧变量。
 *
 * 响应头变量由 HTTP 流包装器写进「发起请求的那个作用域」，
 * 所以请求和读响应头必须放在同一个方法里，不能拆到别处。
 */
final class LegacyHttp
{
    /**
     * POST 一个 JSON 请求，返回响应体与 HTTP 状态码。
     *
     * @return array{body:string,http:int,error:string}
     */
    public static function post(string $url, string $json, string $userAgent): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json; charset=utf-8\r\n"
                          . "Accept: application/json\r\n"
                          . 'User-Agent: ' . $userAgent . "\r\n",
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
        $body = is_string($raw) ? $raw : '';

        $http = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $line, $m)) {
                    $http = (int) $m[1];
                }
            }
        }

        return [
            'body' => $body,
            'http' => $http,
            'error' => $body === '' ? '网络请求失败' : '',
        ];
    }
}
