<?php
declare(strict_types=1);

namespace Mini\License;

use Mini\Loader;

/**
 * 客户端域名标准化与严格边界判定。
 *
 * 目标：
 * - 不信任字符串 endsWith；
 * - 使用随包 PSL 快照识别注册主域名；
 * - 同主域的 www / 任意子域 / 多套安装共享授权；
 * - 拒绝 localhost / IP / 单标签 / 公共后缀本身。
 */
final class DomainNormalizer
{
    /** @var array<string,array{normal:array,wildcard:array,exception:array}>|null */
    private ?array $rules = null;

    /** PSL 缺失时的最小兜底，仅覆盖常见 ICANN 后缀 */
    private const FALLBACK_RULES = [
        'com', 'net', 'org', 'edu', 'gov', 'mil', 'int', 'cn',
        'com.cn', 'net.cn', 'org.cn', 'edu.cn', 'gov.cn', 'ac.cn',
        'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'me.uk',
        'com.hk', 'org.hk', 'gov.hk', 'edu.hk',
        'com.tw', 'org.tw', 'gov.tw', 'edu.tw',
        'co.jp', 'ne.jp', 'or.jp', 'ac.jp', 'go.jp',
        'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au',
        'co.nz', 'net.nz', 'org.nz', 'govt.nz',
        'com.sg', 'com.my', 'com.vn', 'co.kr', 'co.in',
    ];

    /** 去掉协议、用户信息、端口、路径，统一为 ascii 小写域名 */
    public function normalize(string $input): string
    {
        $s = strtolower(trim($input));
        if ($s === '') {
            return '';
        }

        // 去协议
        $s = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', $s);
        // 去 userinfo，避免 attacker@real.com 误判
        if (str_contains($s, '@')) {
            $parts = explode('@', $s);
            $s = (string) end($parts);
        }
        // 去路径 / query / fragment（一次完成，避免反复试探）
        $s = (string) preg_replace('~[/?#].*$~', '', $s);
        // 去端口（IPv6 会在后续合法性校验中拒绝）
        if (preg_match('~^(.+):\d+$~', $s, $m)) {
            $s = $m[1];
        }
        // 去尾点
        $s = rtrim($s, '.');

        // IDN → Punycode；intl 不可用时保守拒绝非 ASCII
        if ($s !== '' && preg_match('/[^\x00-\x7F]/', $s)) {
            if (!function_exists('idn_to_ascii')) {
                return '';
            }
            $flags = defined('IDNA_DEFAULT') ? IDNA_DEFAULT : 0;
            $ascii = idn_to_ascii($s, $flags, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($ascii) || $ascii === '') {
                return '';
            }
            $s = strtolower($ascii);
        }

        return $s;
    }

    /** 合法性：至少两级、标签合规、非 IP、非 localhost */
    public function isValidDomain(string $domain): bool
    {
        $d = $this->normalize($domain);
        if ($d === '' || strlen($d) > 253) {
            return false;
        }
        if ($d === 'localhost' || filter_var($d, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        if (!str_contains($d, '.')) {
            return false;
        }
        foreach (explode('.', $d) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return false;
            }
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 注册主域名（eTLD+1）。
     * 公共后缀本身返回空串，避免授权绑定到 com.cn 这类后缀。
     */
    public function getRegistrableDomain(string $input): string
    {
        $d = $this->normalize($input);
        if (!$this->isValidDomain($d)) {
            return '';
        }
        $labels = explode('.', $d);
        $n = count($labels);
        $best = $this->publicSuffixLabelCount($labels);

        // 未命中 PSL 时保守按最后一段作为公共后缀
        if ($best < 1) {
            $best = 1;
        }
        if ($n <= $best) {
            return '';
        }
        return implode('.', array_slice($labels, -($best + 1)));
    }

    /** 两个输入是否属于同一个注册主域名 */
    public function isSameLicensedDomain(string $host, string $licensedDomain): bool
    {
        $a = $this->getRegistrableDomain($host);
        $b = $this->getRegistrableDomain($licensedDomain);
        return $a !== '' && $b !== '' && hash_equals($b, $a);
    }

    /** host 是否严格为 licensedDomain 的子域（必须有 '.' 边界） */
    public function isSubdomainOf(string $host, string $licensedDomain): bool
    {
        $h = $this->normalize($host);
        $l = $this->normalize($licensedDomain);
        if ($h === '' || $l === '' || $h === $l || !$this->isValidDomain($h)) {
            return false;
        }
        return str_ends_with($h, '.' . $l);
    }

    /** 授权覆盖：完全相等或严格子域；绝不按 endsWith 直接放行 */
    public function isCovered(string $host, string $licensedDomain): bool
    {
        $h = $this->normalize($host);
        $l = $this->normalize($licensedDomain);
        if ($h === '' || $l === '') {
            return false;
        }
        return hash_equals($l, $h)
            || (str_ends_with($h, '.' . $l) && $this->isValidDomain($h));
    }

    /** PSL 快照信息（后台展示用） */
    public function pslInfo(): array
    {
        $file = $this->pslFile();
        return [
            'file'       => $file,
            'exists'     => is_file($file),
            'size'       => is_file($file) ? (int) filesize($file) : 0,
            'updated_at' => is_file($file) ? date('Y-m-d H:i:s', (int) filemtime($file)) : '',
        ];
    }

    private function pslFile(): string
    {
        return Loader::root() . '/storage/config/public_suffix_list.dat';
    }

    /**
     * @param array<int,string> $labels
     * @return array{normal:array,wildcard:array,exception:array}
     */
    private function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $rules = ['normal' => [], 'wildcard' => [], 'exception' => []];
        $file = $this->pslFile();
        $lines = is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if (!is_array($lines) || $lines === []) {
            foreach (self::FALLBACK_RULES as $r) {
                $rules['normal'][] = explode('.', $r);
            }
            return $this->rules = $rules;
        }

        foreach ($lines as $line) {
            $line = strtolower(trim($line));
            if ($line === '' || str_starts_with($line, '//')) {
                continue;
            }
            if (str_starts_with($line, '!')) {
                $rules['exception'][] = explode('.', substr($line, 1));
            } elseif (str_starts_with($line, '*.')) {
                $rules['wildcard'][] = explode('.', substr($line, 2));
            } else {
                $rules['normal'][] = explode('.', $line);
            }
        }

        if ($rules['normal'] === []) {
            foreach (self::FALLBACK_RULES as $r) {
                $rules['normal'][] = explode('.', $r);
            }
        }
        return $this->rules = $rules;
    }

    /**
     * 计算 eTLD 标签数。exception 规则优先且覆盖 wildcard。
     *
     * @param array<int,string> $labels
     */
    private function publicSuffixLabelCount(array $labels): int
    {
        $rules = $this->rules();
        $best = 0;

        foreach ($rules['normal'] as $r) {
            $len = count($r);
            if ($len > $best && $this->endsWith($labels, $r)) {
                $best = $len;
            }
        }
        foreach ($rules['wildcard'] as $base) {
            $len = count($base) + 1; // "*" 占一层
            if ($len > $best && $this->endsWith($labels, $base)) {
                $best = $len;
            }
        }
        foreach ($rules['exception'] as $ex) {
            if ($this->endsWith($labels, $ex)) {
                return max(0, count($ex) - 1);
            }
        }
        return $best;
    }

    /**
     * @param array<int,string> $labels
     * @param array<int,string> $suffix
     */
    private function endsWith(array $labels, array $suffix): bool
    {
        $n = count($labels);
        $m = count($suffix);
        if ($m === 0 || $m > $n) {
            return false;
        }
        for ($i = 1; $i <= $m; $i++) {
            if (!hash_equals($suffix[$m - $i], $labels[$n - $i])) {
                return false;
            }
        }
        return true;
    }
}
