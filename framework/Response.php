<?php
declare(strict_types=1);

namespace Mini;

/**
 * HTTP 响应值对象。
 *
 * 把「渲染」与「发送」彻底分离：Router 只负责产出 Response，
 * 由入口（index.php / router.php / CLI）决定如何发送。
 * 这样同一份路由逻辑可以服务于：
 *   - 传统 Web（SAPI 直接发送）
 *   - PHP 内置服务器（router.php）
 *   - CLI（渲染成文件 / 输出到终端）
 */
final class Response
{
    /** @var int HTTP 状态码 */
    public $status = 200;

    /** @var string 响应体 */
    public $body = '';

    /** @var array<string,string> 响应头 */
    public $headers = [];

    /** @param array<string,string> $headers */
    public function __construct($status = 200, $body = '', $headers = [])
    {
        $this->status = $status;
        $this->body = $body;
        $this->headers = $headers;
    }

    /** HTML 响应 */
    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self($status, $body, $headers + [
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    /** 纯文本响应 */
    public static function text(string $body, string $type = 'text/plain', int $status = 200, array $headers = []): self
    {
        return new self($status, $body, $headers + [
            'Content-Type' => $type . '; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** JSON 响应 */
    public static function json(string $body, int $status = 200, array $headers = []): self
    {
        return new self($status, $body, $headers + [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    /** 重定向响应 */
    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, '', [
            'Location' => $location,
        ]);
    }

    /** 追加响应头（返回新实例） */
    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        return new self($this->status, $this->body, $headers);
    }

    /** 发送响应（CLI 下只输出 body） */
    public function send(): void
    {
        Env::send($this);
    }
}
