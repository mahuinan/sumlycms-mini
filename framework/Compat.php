<?php

/**
 * 运行环境兼容层。
 *
 * 补齐 PHP 7.0 ~ 8.4 才引入的标准库函数，使同一份代码在 PHP 5.6 ~ 8.5 上都能运行。
 * 在新版本上这些函数已由内核提供，此处的定义会被跳过，不产生任何额外开销。
 *
 * 本文件刻意不使用命名空间，也不声明 strict_types —— 它必须在任何业务代码之前加载，
 * 且要在 PHP 5.6 上零告警地解析。
 */
/* -------------------------------------------------------------------------
 * 字符串判断（PHP 8.0）
 * ---------------------------------------------------------------------- */
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }
        return strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle)
    {
        $haystack = (string) $haystack;
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }
        $len = strlen($needle);
        if ($len > strlen($haystack)) {
            return false;
        }
        return substr($haystack, -$len) === $needle;
    }
}
/* -------------------------------------------------------------------------
 * 随机数（PHP 7.0）
 *
 * 授权码、会话令牌等安全相关数据必须来自密码学安全的随机源。
 * 这里只使用 openssl 的强随机输出，拿不到强随机时宁可报错，也不退回弱随机。
 * ---------------------------------------------------------------------- */
if (!function_exists('random_bytes')) {
    function random_bytes($length)
    {
        $length = (int) $length;
        if ($length < 1) {
            throw new InvalidArgumentException('长度必须大于 0');
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $strong = false;
            $bytes = openssl_random_pseudo_bytes($length, $strong);
            if ($bytes !== false && strlen($bytes) === $length && $strong) {
                return $bytes;
            }
        }
        throw new RuntimeException('没有可用的密码学安全随机源，请安装 openssl 扩展');
    }
}
if (!function_exists('random_int')) {
    function random_int($min, $max)
    {
        $min = (int) $min;
        $max = (int) $max;
        if ($min > $max) {
            throw new InvalidArgumentException('最小值不得大于最大值');
        }
        if ($min === $max) {
            return $min;
        }
        $range = $max - $min;
        // 拒绝采样：落在区间外的取值直接丢弃，保证分布均匀
        $limit = (int) (floor(2147483647 / $range) * $range);
        do {
            $bytes = random_bytes(4);
            // unpack('N') 在 32 位 PHP 上会溢出为 float，取模结果可能变负数。
            // 只取最高 7 位，保证结果始终落在有符号整数范围内。
            $value = (ord($bytes[0]) & 0x7f) * 16777216
                + ord($bytes[1]) * 65536
                + ord($bytes[2]) * 256
                + ord($bytes[3]);
        } while ($value >= $limit);
        return $min + $value % $range;
    }
}
/* -------------------------------------------------------------------------
 * 数组键（PHP 7.3）
 * ---------------------------------------------------------------------- */
if (!function_exists('array_key_first')) {
    function array_key_first($array)
    {
        foreach ($array as $key => $unused) {
            return $key;
        }
        return null;
    }
}
if (!function_exists('array_key_last')) {
    function array_key_last($array)
    {
        if (empty($array)) {
            return null;
        }
        end($array);
        return key($array);
    }
}