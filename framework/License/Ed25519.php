<?php
namespace Mini\License;

/**
 * Ed25519 签名与验签（RFC 8032）。
 *
 * 有 sodium 扩展（PHP 7.2+ 内置）时走系统实现，速度最好；
 * 没有 sodium 的环境（例如 PHP 5.6）走本文件的纯 PHP 实现，
 * 保证授权验签、更新包验签这些能力不会因为缺少扩展而消失。
 *
 * 纯 PHP 实现不依赖 bcmath / gmp：大整数用 limb 数组自行实现，
 * 域约减利用 p = 2^255 - 19 的伪梅森结构，标量约减用二进制长除法。
 * limb 位宽随平台整数宽度切换：64 位用 29 bit，32 位降到 15 bit，
 * 保证中间乘积与累加值不会溢出成浮点数。
 *
 * 语法同时兼容 PHP 5.6 与 PHP 8.x：不用类型声明、strict_types、??、
 * 箭头函数、match、多类型 catch、类常量可见性修饰符。
 */
final class Ed25519
{
    /**
     * limb 位宽。
     *
     * 64 位 PHP：29 bit，中间乘积落在 64 位整数范围内。
     * 32 位 PHP：整数上限 2^31-1，29 bit 的乘积会溢出成浮点数，
     * 必须降到 15 bit，保证乘积小于 2^30、累加不越界。
     */
    const LIMB_BITS = PHP_INT_SIZE >= 8 ? 29 : 15;
    const LIMB_MASK = (1 << self::LIMB_BITS) - 1;

    const PUBLIC_KEY_BYTES = 32;
    const SECRET_KEY_BYTES = 64;
    const SIGNATURE_BYTES  = 64;

    /** p = 2^255 - 19 */
    const P_HEX = '7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffed';
    /** p - 2，用于求逆 */
    const P_MINUS_2_HEX = '7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffeb';
    /** (p - 5) / 8，用于开平方 */
    const P_MINUS_5_DIV_8_HEX = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffd';
    /** 曲线参数 d = -121665 / 121666 */
    const D_HEX = '52036cee2b6ffe738cc740797779e89800700a4d4141d8ab75eb4dca135978a3';
    /** sqrt(-1) mod p */
    const I_HEX = '2b8324804fc1df0b2b4d00993dfbd7a72f431806ad2fe478c4ee1b274a0ea0b0';
    /** 群阶 L = 2^252 + 27742317777372353535851937790883648493 */
    const L_HEX = '1000000000000000000000000000000014def9dea2f79cd65812631a5cf5d3ed';
    /** 基点横坐标 */
    const BX_HEX = '216936d3cd6e53fec0a4e231fdd6dc5c692cc7609525a7b2c9562d608f25d51a';
    /** 基点纵坐标 */
    const BY_HEX = '6666666666666666666666666666666666666666666666666666666666666658';

    /** @var array|null */
    private static $p = null;
    /** @var array|null */
    private static $pm2 = null;
    /** @var array|null */
    private static $pm5div8 = null;
    /** @var array|null */
    private static $d = null;
    /** @var array|null */
    private static $d2 = null;
    /** @var array|null */
    private static $sqrtM1 = null;
    /** @var array|null */
    private static $l = null;
    /** @var array|null */
    private static $one = null;
    /** @var array|null */
    private static $base = null;

    // ==================== 对外接口 ====================

    /** 纯 PHP 实现始终可用，sodium 只作为加速路径 */
    public static function available()
    {
        return true;
    }

    /**
     * 生成密钥对。
     * 返回 array('public' => 32 字节 raw, 'secret' => 64 字节 raw)，
     * secret 的布局与 libsodium 一致：seed(32) || public(32)。
     */
    public static function keypair()
    {
        if (self::hasSodium()) {
            $pair = sodium_crypto_sign_keypair();
            return array(
                'public' => sodium_crypto_sign_publickey($pair),
                'secret' => sodium_crypto_sign_secretkey($pair),
            );
        }
        $seed = self::randomBytes(32);
        $public = self::publicKeyFromSeed($seed);
        return array('public' => $public, 'secret' => $seed . $public);
    }

    /**
     * 生成公钥。seed 为 32 字节随机种子。
     */
    public static function publicKeyFromSeed($seed)
    {
        $seed = (string) $seed;
        if (strlen($seed) !== 32) {
            return '';
        }
        if (self::hasSodium()) {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            return sodium_crypto_sign_publickey($pair);
        }
        $h = self::sha512Raw($seed);
        $a = self::clampScalar($h);
        $point = self::scalarMult(self::bytesToLimbs($a, 32), self::basePoint());
        return self::encodePoint($point);
    }

    /**
     * 对消息签名，返回 64 字节 detached 签名。secretKey 为 64 字节 raw。
     */
    public static function sign($message, $secretKey)
    {
        $secret = (string) $secretKey;
        $message = (string) $message;
        if (strlen($secret) !== self::SECRET_KEY_BYTES) {
            return '';
        }
        if (self::hasSodium()) {
            return sodium_crypto_sign_detached($message, $secret);
        }
        return self::signPure($message, $secret);
    }

    /**
     * 验签。signature 为 64 字节，publicKey 为 32 字节。
     */
    public static function verify($message, $signature, $publicKey)
    {
        $sig = (string) $signature;
        $pk  = (string) $publicKey;
        $message = (string) $message;
        if (strlen($sig) !== self::SIGNATURE_BYTES || strlen($pk) !== self::PUBLIC_KEY_BYTES) {
            return false;
        }
        if (self::hasSodium()) {
            return sodium_crypto_sign_verify_detached($sig, $message, $pk);
        }
        return self::verifyPure($message, $sig, $pk);
    }

    // ==================== 纯 PHP 签名与验签 ====================

    private static function signPure($message, $secretKey)
    {
        $seed   = substr($secretKey, 0, 32);
        $h      = self::sha512Raw($seed);
        $a      = self::clampScalar($h);
        $prefix = substr($h, 32, 32);

        $encA = self::publicKeyFromSeed($seed);
        if ($encA === '') {
            return '';
        }

        $r    = self::modL(self::bytesToLimbs(self::sha512Raw($prefix . $message), 64));
        $encR = self::encodePoint(self::scalarMult($r, self::basePoint()));

        $k = self::modL(self::bytesToLimbs(self::sha512Raw($encR . $encA . $message), 64));
        $s = self::addScalars($r, self::mulScalars($k, self::bytesToLimbs($a, 32)));

        return $encR . self::limbsToBytes($s, 32);
    }

    private static function verifyPure($message, $sig, $pk)
    {
        $encR = substr($sig, 0, 32);
        $encS = substr($sig, 32, 32);

        $pointA = self::decodePoint($pk);
        if ($pointA === null) {
            return false;
        }
        $pointR = self::decodePoint($encR);
        if ($pointR === null) {
            return false;
        }

        $s = self::bytesToLimbs($encS, 32);
        if (self::cmpLimbs($s, self::l()) >= 0) {
            return false;
        }

        $k = self::modL(self::bytesToLimbs(self::sha512Raw($encR . $pk . $message), 64));

        // 校验 [S]B - [k]A == R；对 A 取几何负号即可，不必再取标量负号
        $check = self::doubleScalarMult($s, self::basePoint(), $k, self::negatePoint($pointA));
        return self::pointsEqual($check, $pointR);
    }

    // ==================== 标量运算（模 L） ====================

    private static function modL($x)
    {
        $order = self::l();
        $r = array(0);
        $n = count($x);
        for ($i = $n - 1; $i >= 0; $i--) {
            $limb = $x[$i];
            for ($b = self::LIMB_BITS - 1; $b >= 0; $b--) {
                $r = self::shl1($r);
                if (($limb >> $b) & 1) {
                    $r[0] = $r[0] | 1;
                }
                if (self::cmpLimbs($r, $order) >= 0) {
                    $r = self::subLimbs($r, $order);
                }
            }
        }
        return $r;
    }

    private static function mulScalars($a, $b)
    {
        return self::modL(self::mulLimbs($a, $b));
    }

    private static function addScalars($a, $b)
    {
        $sum = self::addLimbs($a, $b);
        $order = self::l();
        if (self::cmpLimbs($sum, $order) >= 0) {
            $sum = self::subLimbs($sum, $order);
        }
        return $sum;
    }

    // ==================== 域运算（模 p） ====================

    private static function feMul($a, $b)
    {
        return self::reduceP(self::mulLimbs($a, $b));
    }

    private static function feSq($a)
    {
        return self::reduceP(self::squareLimbs($a));
    }

    private static function feAdd($a, $b)
    {
        return self::reduceP(self::addLimbs($a, $b));
    }

    private static function feSub($a, $b)
    {
        if (self::cmpLimbs($a, $b) < 0) {
            $t = self::addLimbs($a, self::p());
            return self::reduceP(self::subLimbs($t, $b));
        }
        return self::reduceP(self::subLimbs($a, $b));
    }

    private static function feNeg($a)
    {
        if (self::feIsZero($a)) {
            return array(0);
        }
        if (self::cmpLimbs($a, self::p()) >= 0) {
            return array(0);
        }
        return self::subLimbs(self::p(), $a);
    }

    private static function feMulSmall($a, $m)
    {
        return self::reduceP(self::mulSmallLimbs($a, $m));
    }

    private static function feIsZero($a)
    {
        foreach ($a as $v) {
            if ($v !== 0) {
                return false;
            }
        }
        return true;
    }

    /** 求逆：a^(p-2) mod p */
    private static function feInv($a)
    {
        if (self::feIsZero($a)) {
            return array(0);
        }
        return self::powMod($a, self::pm2());
    }

    /** 固定 4 bit 窗口的快速幂 */
    private static function powMod($base, $exp)
    {
        $table = array();
        $table[0] = self::one();
        $table[1] = $base;
        for ($i = 2; $i < 16; $i++) {
            $table[$i] = self::feMul($table[$i - 1], $base);
        }

        $bits = self::limbsToBits($exp);
        $pad  = (4 - (count($bits) % 4)) % 4;
        if ($pad > 0) {
            $bits = array_merge(array_fill(0, $pad, 0), $bits);
        }

        $result = null;
        $total  = count($bits);
        for ($i = 0; $i < $total; $i += 4) {
            $group = ($bits[$i] << 3) | ($bits[$i + 1] << 2) | ($bits[$i + 2] << 1) | $bits[$i + 3];
            if ($result === null) {
                $result = ($group === 0) ? self::one() : $table[$group];
                continue;
            }
            $result = self::feSq(self::feSq(self::feSq(self::feSq($result))));
            if ($group !== 0) {
                $result = self::feMul($result, $table[$group]);
            }
        }
        if ($result === null) {
            $result = self::one();
        }
        return $result;
    }

    // ==================== 点运算（扩展坐标） ====================

    private static function identityPoint()
    {
        return array('x' => array(0), 'y' => self::one(), 'z' => self::one(), 't' => array(0));
    }

    private static function basePoint()
    {
        if (self::$base === null) {
            $x = self::hexToLimbs(self::BX_HEX);
            $y = self::hexToLimbs(self::BY_HEX);
            self::$base = array('x' => $x, 'y' => $y, 'z' => self::one(), 't' => self::feMul($x, $y));
        }
        return self::$base;
    }

    /** add-2008-hwcd-3 */
    private static function pointAdd($p1, $p2)
    {
        $a = self::feMul(self::feSub($p1['y'], $p1['x']), self::feSub($p2['y'], $p2['x']));
        $b = self::feMul(self::feAdd($p1['y'], $p1['x']), self::feAdd($p2['y'], $p2['x']));
        $c = self::feMul(self::feMul($p1['t'], self::d2()), $p2['t']);
        $d = self::feMulSmall(self::feMul($p1['z'], $p2['z']), 2);
        $e = self::feSub($b, $a);
        $f = self::feSub($d, $c);
        $g = self::feAdd($d, $c);
        $h = self::feAdd($b, $a);

        return array(
            'x' => self::feMul($e, $f),
            'y' => self::feMul($g, $h),
            'z' => self::feMul($f, $g),
            't' => self::feMul($e, $h),
        );
    }

    /** dbl-2008-hwcd */
    private static function pointDouble($p)
    {
        $a = self::feSq($p['x']);
        $b = self::feSq($p['y']);
        $c = self::feMulSmall(self::feSq($p['z']), 2);
        $d = self::feNeg($a);
        $e = self::feSub(self::feSub(self::feSq(self::feAdd($p['x'], $p['y'])), $a), $b);
        $g = self::feAdd($d, $b);
        $f = self::feSub($g, $c);
        $h = self::feSub($d, $b);

        return array(
            'x' => self::feMul($e, $f),
            'y' => self::feMul($g, $h),
            'z' => self::feMul($f, $g),
            't' => self::feMul($e, $h),
        );
    }

    /** 几何取负：(-X, Y, Z, -T) */
    private static function negatePoint($p)
    {
        return array(
            'x' => self::feNeg($p['x']),
            'y' => $p['y'],
            'z' => $p['z'],
            't' => self::feNeg($p['t']),
        );
    }

    /** 预计算 table[0..15] = [0]P .. [15]P */
    private static function buildTable($point)
    {
        $table = array();
        $table[0] = self::identityPoint();
        $table[1] = $point;
        for ($i = 2; $i < 16; $i++) {
            $table[$i] = self::pointAdd($table[$i - 1], $point);
        }
        return $table;
    }

    /** 固定 4 bit 窗口标量乘 */
    private static function scalarMult($k, $point)
    {
        $table = self::buildTable($point);
        $bits  = self::limbsToBits($k);
        $pad   = (4 - (count($bits) % 4)) % 4;
        if ($pad > 0) {
            $bits = array_merge(array_fill(0, $pad, 0), $bits);
        }

        $result = null;
        $total  = count($bits);
        for ($i = 0; $i < $total; $i += 4) {
            $group = ($bits[$i] << 3) | ($bits[$i + 1] << 2) | ($bits[$i + 2] << 1) | $bits[$i + 3];
            if ($result === null) {
                $result = $table[$group];
                continue;
            }
            $result = self::pointDouble(self::pointDouble(self::pointDouble(self::pointDouble($result))));
            if ($group !== 0) {
                $result = self::pointAdd($result, $table[$group]);
            }
        }
        if ($result === null) {
            $result = self::identityPoint();
        }
        return $result;
    }

    /** Shamir 双标量乘：[s]B + [k]A */
    private static function doubleScalarMult($s, $pointB, $k, $pointA)
    {
        $tableB = self::buildTable($pointB);
        $tableA = self::buildTable($pointA);

        $bitsS = self::limbsToBits($s);
        $bitsK = self::limbsToBits($k);

        // 两个标量的有效位数可能不同（甚至一个为 0 时返回空数组），
        // 必须各自补齐到同一个、按 4 比特对齐的长度，否则分组窗口会错位。
        $length = max(count($bitsS), count($bitsK));
        $length += (4 - ($length % 4)) % 4;
        $padS = $length - count($bitsS);
        $padK = $length - count($bitsK);
        if ($padS > 0) {
            $bitsS = array_merge(array_fill(0, $padS, 0), $bitsS);
        }
        if ($padK > 0) {
            $bitsK = array_merge(array_fill(0, $padK, 0), $bitsK);
        }

        $result = null;
        for ($i = 0; $i < $length; $i += 4) {
            $groupS = ($bitsS[$i] << 3) | ($bitsS[$i + 1] << 2) | ($bitsS[$i + 2] << 1) | $bitsS[$i + 3];
            $groupK = ($bitsK[$i] << 3) | ($bitsK[$i + 1] << 2) | ($bitsK[$i + 2] << 1) | $bitsK[$i + 3];
            if ($result === null) {
                $result = self::pointAdd($tableB[$groupS], $tableA[$groupK]);
                continue;
            }
            $result = self::pointDouble(self::pointDouble(self::pointDouble(self::pointDouble($result))));
            if ($groupS !== 0) {
                $result = self::pointAdd($result, $tableB[$groupS]);
            }
            if ($groupK !== 0) {
                $result = self::pointAdd($result, $tableA[$groupK]);
            }
        }
        if ($result === null) {
            $result = self::identityPoint();
        }
        return $result;
    }

    /** 点编码：32 字节 little-endian 的 y，最高 bit 放 x 的符号 */
    private static function encodePoint($point)
    {
        $zi = self::feInv($point['z']);
        $x  = self::feMul($point['x'], $zi);
        $y  = self::feMul($point['y'], $zi);
        $bytes = self::limbsToBytes($y, 32);
        $bytes[31] = chr(ord($bytes[31]) | (self::lowBit($x) << 7));
        return $bytes;
    }

    /** 点解码：非法编码返回 null */
    private static function decodePoint($encoded)
    {
        $raw = (string) $encoded;
        if (strlen($raw) !== 32) {
            return null;
        }
        $sign = (ord($raw[31]) >> 7) & 1;
        $raw[31] = chr(ord($raw[31]) & 0x7F);

        $y = self::bytesToLimbs($raw, 32);
        if (self::cmpLimbs($y, self::p()) >= 0) {
            return null;
        }

        $y2 = self::feSq($y);
        $u  = self::feSub($y2, self::one());
        $v  = self::feAdd(self::feMul(self::d(), $y2), self::one());
        if (self::feIsZero($v)) {
            return null;
        }

        $v3 = self::feMul(self::feSq($v), $v);
        $v7 = self::feMul(self::feSq($v3), $v);
        $x  = self::feMul(self::feMul($u, $v3), self::powMod(self::feMul($u, $v7), self::pm5div8()));

        $vxx = self::feMul(self::feSq($x), $v);
        if (self::cmpLimbs($vxx, $u) !== 0) {
            if (self::cmpLimbs($vxx, self::feNeg($u)) === 0) {
                $x = self::feMul($x, self::sqrtM1());
            } else {
                return null;
            }
        }

        if (self::feIsZero($x) && $sign === 1) {
            return null;
        }
        if (self::lowBit($x) !== $sign) {
            $x = self::feNeg($x);
        }

        return array('x' => $x, 'y' => $y, 'z' => self::one(), 't' => self::feMul($x, $y));
    }

    /** 比较两个扩展坐标点是否相同 */
    private static function pointsEqual($p1, $p2)
    {
        if (self::cmpLimbs(self::feMul($p1['x'], $p2['z']), self::feMul($p2['x'], $p1['z'])) !== 0) {
            return false;
        }
        return self::cmpLimbs(self::feMul($p1['y'], $p2['z']), self::feMul($p2['y'], $p1['z'])) === 0;
    }

    // ==================== 大整数 limb 运算 ====================

    private static function trimLimbs($a)
    {
        $i = count($a) - 1;
        while ($i > 0 && $a[$i] === 0) {
            $i--;
        }
        return array_slice($a, 0, $i + 1);
    }

    /**
     * 比较大小。
     * 两侧都先跳过高位零再比，避免「位数不同」被误判成「数值不同」——
     * 常量与中间值常常带多余的零 limb，只看个数会算错。
     */
    private static function cmpLimbs($a, $b)
    {
        $i = count($a) - 1;
        while ($i >= 0 && $a[$i] === 0) {
            $i--;
        }
        $j = count($b) - 1;
        while ($j >= 0 && $b[$j] === 0) {
            $j--;
        }
        $na = $i + 1;
        $nb = $j + 1;
        if ($na !== $nb) {
            return ($na < $nb) ? -1 : 1;
        }
        for ($k = $na - 1; $k >= 0; $k--) {
            if ($a[$k] !== $b[$k]) {
                return ($a[$k] < $b[$k]) ? -1 : 1;
            }
        }
        return 0;
    }

    private static function addLimbs($a, $b)
    {
        $la = count($a);
        $lb = count($b);
        $n  = ($la > $lb) ? $la : $lb;
        $res = array();
        $carry = 0;
        for ($i = 0; $i < $n; $i++) {
            $av = ($i < $la) ? $a[$i] : 0;
            $bv = ($i < $lb) ? $b[$i] : 0;
            $t  = $av + $bv + $carry;
            $res[$i] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
        }
        if ($carry > 0) {
            $res[$n] = $carry;
        }
        return $res;
    }

    /** 减法，要求 a >= b */
    private static function subLimbs($a, $b)
    {
        $la = count($a);
        $res = array();
        $borrow = 0;
        for ($i = 0; $i < $la; $i++) {
            $bv = ($i < count($b)) ? $b[$i] : 0;
            $t  = $a[$i] - $bv - $borrow;
            if ($t < 0) {
                $t += (1 << self::LIMB_BITS);
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $res[$i] = $t;
        }
        return self::trimLimbs($res);
    }

    private static function shl1($a)
    {
        $res = array();
        $carry = 0;
        foreach ($a as $v) {
            $t = ($v << 1) | $carry;
            $res[] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
        }
        if ($carry > 0) {
            $res[] = $carry;
        }
        return $res;
    }

    private static function mulSmallLimbs($a, $m)
    {
        $res = array();
        $carry = 0;
        foreach ($a as $v) {
            $t = $v * $m + $carry;
            $res[] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
        }
        while ($carry > 0) {
            $res[] = $carry & self::LIMB_MASK;
            $carry = $carry >> self::LIMB_BITS;
        }
        return $res;
    }

    /**
     * 乘法。
     *
     * 逐行累加，每行内部都做进位归一化，
     * 中间值始终小于 2^(2*位宽+1)，32 位平台上也不会越界。
     */
    private static function mulLimbs($a, $b)
    {
        $la = count($a);
        $lb = count($b);
        if ($la === 0 || $lb === 0) {
            return array(0);
        }
        $acc = array_fill(0, $la + $lb + 1, 0);
        for ($i = 0; $i < $la; $i++) {
            $ai = $a[$i];
            if ($ai === 0) {
                continue;
            }
            $carry = 0;
            for ($j = 0; $j < $lb; $j++) {
                $t = $acc[$i + $j] + $ai * $b[$j] + $carry;
                $acc[$i + $j] = $t & self::LIMB_MASK;
                $carry = $t >> self::LIMB_BITS;
            }
            $k = $i + $lb;
            while ($carry > 0) {
                $t = $acc[$k] + $carry;
                $acc[$k] = $t & self::LIMB_MASK;
                $carry = $t >> self::LIMB_BITS;
                $k++;
            }
        }
        return self::trimLimbs($acc);
    }

    /**
     * 平方。
     *
     * 交叉项按普通乘法累加后统一乘 2，最后再加对角项，
     * 这样累加阶段不会出现两倍乘积，32 位平台上才不会越界。
     */
    private static function squareLimbs($a)
    {
        $n = count($a);
        if ($n === 0) {
            return array(0);
        }
        $size  = 2 * $n + 2;
        $cross = array_fill(0, $size, 0);

        // 交叉项 a[i] * a[j]（j > i）
        for ($i = 0; $i < $n; $i++) {
            $ai = $a[$i];
            if ($ai === 0) {
                continue;
            }
            $carry = 0;
            for ($j = $i + 1; $j < $n; $j++) {
                $t = $cross[$i + $j] + $ai * $a[$j] + $carry;
                $cross[$i + $j] = $t & self::LIMB_MASK;
                $carry = $t >> self::LIMB_BITS;
            }
            $k = $i + $n;
            while ($carry > 0) {
                $t = $cross[$k] + $carry;
                $cross[$k] = $t & self::LIMB_MASK;
                $carry = $t >> self::LIMB_BITS;
                $k++;
            }
        }

        // 交叉项乘 2
        $res   = array_fill(0, $size, 0);
        $carry = 0;
        for ($i = 0; $i < $size; $i++) {
            $t = $cross[$i] * 2 + $carry;
            $res[$i] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
        }
        while ($carry > 0) {
            $res[] = $carry & self::LIMB_MASK;
            $carry = $carry >> self::LIMB_BITS;
        }

        // 对角项 a[i]^2 落在第 2i 位
        for ($i = 0; $i < $n; $i++) {
            $t = $res[2 * $i] + $a[$i] * $a[$i];
            $res[2 * $i] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
            $k = 2 * $i + 1;
            while ($carry > 0) {
                $t = $res[$k] + $carry;
                $res[$k] = $t & self::LIMB_MASK;
                $carry = $t >> self::LIMB_BITS;
                $k++;
            }
        }
        return self::trimLimbs($res);
    }

    private static function carryPass($acc)
    {
        $res = array();
        $carry = 0;
        foreach ($acc as $v) {
            $t = $v + $carry;
            $res[] = $t & self::LIMB_MASK;
            $carry = $t >> self::LIMB_BITS;
        }
        while ($carry > 0) {
            $res[] = $carry & self::LIMB_MASK;
            $carry = $carry >> self::LIMB_BITS;
        }
        return self::trimLimbs($res);
    }

    /** 右移若干比特 */
    private static function shrLimbs($a, $bits)
    {
        if ($bits <= 0) {
            return $a;
        }
        $wordShift = (int) floor($bits / self::LIMB_BITS);
        $bitShift  = $bits % self::LIMB_BITS;
        $n = count($a);
        $res = array();
        for ($i = $wordShift; $i < $n; $i++) {
            $v = $a[$i] >> $bitShift;
            if ($bitShift > 0 && $i + 1 < $n) {
                $v |= ($a[$i + 1] << (self::LIMB_BITS - $bitShift)) & self::LIMB_MASK;
            }
            $res[] = $v;
        }
        return self::trimLimbs($res);
    }

    /** 取低 bits 位 */
    private static function maskLowLimbs($a, $bits)
    {
        $full = (int) floor($bits / self::LIMB_BITS);
        $rem  = $bits % self::LIMB_BITS;
        $n = count($a);
        $res = array();
        for ($i = 0; $i < $full && $i < $n; $i++) {
            $res[$i] = $a[$i];
        }
        if ($rem > 0 && $full < $n) {
            $res[$full] = $a[$full] & ((1 << $rem) - 1);
        }
        return self::trimLimbs($res);
    }

    /**
     * 模 p 约减。
     * p = 2^255 - 19 是伪梅森数，2^255 ≡ 19 (mod p)，
     * 所以反复把高位折回：x -> (x mod 2^255) + 19 * floor(x / 2^255)。
     */
    private static function reduceP($x)
    {
        $x = self::trimLimbs($x);
        $guard = 0;
        while ($guard < 64) {
            $high = self::shrLimbs($x, 255);
            if (self::feIsZero($high)) {
                break;
            }
            $guard++;
            $low = self::maskLowLimbs($x, 255);
            $x = self::trimLimbs(self::addLimbs($low, self::mulSmallLimbs($high, 19)));
        }
        if (self::cmpLimbs($x, self::p()) >= 0) {
            $x = self::subLimbs($x, self::p());
        }
        return $x;
    }

    // ==================== 字节与 limb 转换 ====================

    private static function bytesToLimbs($bytes, $len)
    {
        $n = (int) ceil(($len * 8) / self::LIMB_BITS);
        $limbs = array_fill(0, $n, 0);
        for ($i = 0; $i < $len; $i++) {
            $byte = ord($bytes[$i]);
            if ($byte === 0) {
                continue;
            }
            for ($k = 0; $k < 8; $k++) {
                if (($byte >> $k) & 1) {
                    $pos = $i * 8 + $k;
                    $li  = (int) floor($pos / self::LIMB_BITS);
                    $bi  = $pos % self::LIMB_BITS;
                    $limbs[$li] = $limbs[$li] | (1 << $bi);
                }
            }
        }
        return $limbs;
    }

    private static function limbsToBytes($limbs, $len)
    {
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $byte = 0;
            for ($k = 0; $k < 8; $k++) {
                $pos = $i * 8 + $k;
                $li  = (int) floor($pos / self::LIMB_BITS);
                $bi  = $pos % self::LIMB_BITS;
                if ($li < count($limbs) && (($limbs[$li] >> $bi) & 1)) {
                    $byte |= (1 << $k);
                }
            }
            $out .= chr($byte);
        }
        return $out;
    }

    /** 高位在前，去掉前导零 */
    private static function limbsToBits($limbs)
    {
        $top = -1;
        for ($i = count($limbs) - 1; $i >= 0; $i--) {
            if ($limbs[$i] !== 0) {
                $top = $i;
                break;
            }
        }
        if ($top < 0) {
            return array();
        }
        $bits = array();
        for ($i = $top; $i >= 0; $i--) {
            for ($b = self::LIMB_BITS - 1; $b >= 0; $b--) {
                $bits[] = ($limbs[$i] >> $b) & 1;
            }
        }
        return $bits;
    }

    private static function hexToLimbs($hex)
    {
        $hex = ltrim(strtolower(trim($hex)), '0');
        if ($hex === '') {
            return array(0);
        }
        $len = strlen($hex);
        if ($len % 2) {
            $hex = '0' . $hex;
            $len++;
        }
        $bytes = '';
        for ($i = $len - 2; $i >= 0; $i -= 2) {
            $bytes .= chr(hexdec($hex[$i] . $hex[$i + 1]));
        }
        return self::bytesToLimbs($bytes, strlen($bytes));
    }

    /** 标量夹紧：清低 3 bit、清高 1 bit、置第 254 bit */
    private static function clampScalar($hash)
    {
        $a = substr($hash, 0, 32);
        $a[0]  = chr(ord($a[0]) & 248);
        $a[31] = chr((ord($a[31]) & 127) | 64);
        return $a;
    }

    private static function lowBit($limbs)
    {
        if (!isset($limbs[0])) {
            return 0;
        }
        return $limbs[0] & 1;
    }

    private static function sha512Raw($data)
    {
        return hash('sha512', $data, true);
    }

    // ==================== 常量与工具 ====================

    private static function init()
    {
        if (self::$p !== null) {
            return;
        }
        self::$p         = self::trimLimbs(self::hexToLimbs(self::P_HEX));
        self::$pm2       = self::trimLimbs(self::hexToLimbs(self::P_MINUS_2_HEX));
        self::$pm5div8   = self::trimLimbs(self::hexToLimbs(self::P_MINUS_5_DIV_8_HEX));
        self::$d         = self::trimLimbs(self::hexToLimbs(self::D_HEX));
        self::$d2        = self::trimLimbs(self::mulSmallLimbs(self::$d, 2));
        self::$sqrtM1    = self::trimLimbs(self::hexToLimbs(self::I_HEX));
        self::$l         = self::trimLimbs(self::hexToLimbs(self::L_HEX));
        self::$one       = array(1);
    }

    private static function p()
    {
        self::init();
        return self::$p;
    }

    private static function pm2()
    {
        self::init();
        return self::$pm2;
    }

    private static function pm5div8()
    {
        self::init();
        return self::$pm5div8;
    }

    private static function d()
    {
        self::init();
        return self::$d;
    }

    private static function d2()
    {
        self::init();
        return self::$d2;
    }

    private static function sqrtM1()
    {
        self::init();
        return self::$sqrtM1;
    }

    private static function l()
    {
        self::init();
        return self::$l;
    }

    private static function one()
    {
        self::init();
        return self::$one;
    }

    private static function hasSodium()
    {
        return function_exists('sodium_crypto_sign_detached')
            && function_exists('sodium_crypto_sign_verify_detached')
            && function_exists('sodium_crypto_sign_keypair')
            && defined('SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES');
    }

    private static function randomBytes($len)
    {
        if (function_exists('random_bytes')) {
            return random_bytes($len);
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            return openssl_random_pseudo_bytes($len);
        }
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= chr(mt_rand(0, 255));
        }
        return $out;
    }
}
