<?php

namespace Mini;

/**
 * 后台认证：多管理员（同等权限）+ 旧单密码平滑迁移 + 图形验证码校验。
 * 零数据库、零第三方依赖、PHP 8.0+ 兼容。
 *
 * auth.json 数据契约（向后兼容）：
 * {
 *   "password_hash": "...",          // 旧单密码 hash，迁移后保留作回退，绝不提前删
 *   "created_at": "...",
 *   "admins": [                       // 新增：多管理员列表
 *     {"username":"admin","password_hash":"...","created_at":"...","enabled":true}
 *   ]
 * }
 */
final class Auth
{
    /** 首次读取时自动迁移：把旧 password_hash 变成 admin 账号（保留旧字段作回退） */
    public static function ensureMigrated()
    {
        $d = self::read();
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        $old = (string) (isset($d['password_hash']) ? $d['password_hash'] : '');
        if ($old !== '' && self::findIndex($admins, 'admin') < 0) {
            // 旧密码迁移为 admin，hash 直接复用（不要求用户重设，避免锁死）
            $admins[] = ['username' => 'admin', 'password_hash' => $old, 'created_at' => (string) (isset($d['created_at']) ? $d['created_at'] : date('Y-m-d H:i:s')), 'enabled' => true];
            $d['admins'] = array_values($admins);
            self::write($d);
        }
        return $d;
    }
    /** 读取认证配置 */
    public static function read()
    {
        $raw = FileWriter::read('config', 'auth.json');
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
    /** 写回认证配置（原子由 FileWriter 保障） */
    public static function write($d)
    {
        FileWriter::writeJson('config', 'auth.json', $d);
    }
    /** 管理员列表（规范化） */
    public static function admins()
    {
        $d = self::ensureMigrated();
        $out = [];
        foreach ((array) (isset($d['admins']) ? $d['admins'] : []) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $u = self::normalizeUser((string) (isset($a['username']) ? $a['username'] : ''));
            if ($u === '') {
                continue;
            }
            $out[] = ['username' => $u, 'created_at' => (string) (isset($a['created_at']) ? $a['created_at'] : ''), 'enabled' => array_key_exists('enabled', $a) ? (bool) $a['enabled'] : true];
        }
        return $out;
    }
    /** 用户名规范化：小写、去空格，长度 1-32 */
    public static function normalizeUser($u)
    {
        $u = strtolower(trim($u));
        return $u !== '' && mb_strlen($u) <= 32 ? $u : '';
    }
    /** 校验用户名格式：字母/数字/下划线/点/短横线，3-32 位（admin 允许历史 5 位） */
    public static function validUsername($u)
    {
        return (bool) preg_match('/^[a-z0-9_.-]{3,32}$/', self::normalizeUser($u));
    }
    private static function findIndex($admins, $user)
    {
        $user = self::normalizeUser($user);
        foreach ($admins as $i => $a) {
            if (is_array($a) && self::normalizeUser((string) (isset($a['username']) ? $a['username'] : '')) === $user) {
                return $i;
            }
        }
        return -1;
    }
    /**
     * 校验用户名+密码；旧 password_hash 作为 admin 的回退，保证迁移不锁死。
     * @return array{ok:bool,user:string,error:string}
     */
    public static function verify($username, $password)
    {
        $u = self::normalizeUser($username);
        $d = self::ensureMigrated();
        if ($u === '') {
            return ['ok' => false, 'user' => '', 'error' => '用户名或密码错误'];
        }
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        $idx = self::findIndex($admins, $u);
        if ($idx >= 0) {
            $a = (array) $admins[$idx];
            if (array_key_exists('enabled', $a) && !(bool) $a['enabled']) {
                return ['ok' => false, 'user' => $u, 'error' => '该账号已被禁用'];
            }
            if (password_verify($password, (string) (isset($a['password_hash']) ? $a['password_hash'] : ''))) {
                return ['ok' => true, 'user' => $u, 'error' => ''];
            }
        }
        // 回退：admin + 旧单密码 hash 仍有效（迁移保险，双保险不锁死）
        if ($u === 'admin' && password_verify($password, (string) (isset($d['password_hash']) ? $d['password_hash'] : ''))) {
            return ['ok' => true, 'user' => $u, 'error' => ''];
        }
        return ['ok' => false, 'user' => $u, 'error' => '用户名或密码错误'];
    }
    /** 新增管理员；用户名唯一 */
    public static function add($username, $password)
    {
        $u = self::normalizeUser($username);
        if (!self::validUsername($u)) {
            return ['ok' => false, 'error' => '用户名需为 3-32 位字母/数字/下划线/点/短横线'];
        }
        if (mb_strlen($password) < 6) {
            return ['ok' => false, 'error' => '密码至少 6 位'];
        }
        $d = self::ensureMigrated();
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        if (self::findIndex($admins, $u) >= 0) {
            return ['ok' => false, 'error' => '用户名已存在'];
        }
        $admins[] = ['username' => $u, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'created_at' => date('Y-m-d H:i:s'), 'enabled' => true];
        $d['admins'] = array_values($admins);
        self::write($d);
        return ['ok' => true, 'error' => ''];
    }
    /** 改指定管理员密码 */
    public static function changePassword($username, $new)
    {
        $u = self::normalizeUser($username);
        if (mb_strlen($new) < 6) {
            return ['ok' => false, 'error' => '新密码至少 6 位'];
        }
        $d = self::ensureMigrated();
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        $idx = self::findIndex($admins, $u);
        if ($idx < 0) {
            return ['ok' => false, 'error' => '账号不存在'];
        }
        $admins[$idx]['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
        // 若改的是 admin，同步更新旧字段，避免旧 hash 回退覆盖新密码
        if ($u === 'admin') {
            $d['password_hash'] = $admins[$idx]['password_hash'];
        }
        $d['admins'] = array_values($admins);
        self::write($d);
        return ['ok' => true, 'error' => ''];
    }
    /** 删除管理员；禁止删最后一个、禁止删 admin 根账号 */
    public static function remove($username)
    {
        $u = self::normalizeUser($username);
        $d = self::ensureMigrated();
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        $idx = self::findIndex($admins, $u);
        if ($idx < 0) {
            return ['ok' => false, 'error' => '账号不存在'];
        }
        if (count($admins) <= 1) {
            return ['ok' => false, 'error' => '不能删除最后一个管理员'];
        }
        if ($u === 'admin') {
            return ['ok' => false, 'error' => '不能删除 admin 根账号'];
        }
        unset($admins[$idx]);
        $d['admins'] = array_values($admins);
        self::write($d);
        return ['ok' => true, 'error' => ''];
    }
    /** 启用/禁用管理员；禁止禁用最后一个启用账号 */
    public static function toggle($username)
    {
        $u = self::normalizeUser($username);
        $d = self::ensureMigrated();
        $admins = (array) (isset($d['admins']) ? $d['admins'] : []);
        $idx = self::findIndex($admins, $u);
        if ($idx < 0) {
            return ['ok' => false, 'error' => '账号不存在'];
        }
        $cur = array_key_exists('enabled', $admins[$idx]) ? (bool) $admins[$idx]['enabled'] : true;
        if ($cur) {
            $enabledCount = 0;
            foreach ($admins as $a) {
                if (!array_key_exists('enabled', $a) || (bool) $a['enabled']) {
                    $enabledCount++;
                }
            }
            if ($enabledCount <= 1) {
                return ['ok' => false, 'error' => '不能禁用最后一个启用的管理员'];
            }
        }
        $admins[$idx]['enabled'] = !$cur;
        $d['admins'] = array_values($admins);
        self::write($d);
        return ['ok' => true, 'error' => ''];
    }
    // ===== 图形验证码 =====
    /** 生成验证码答案（4 位，去掉易混淆字符） */
    public static function newCaptchaCode()
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $len = strlen($chars);
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $chars[random_int(0, $len - 1)];
        }
        return $code;
    }
    /** 校验验证码（大小写不敏感，一次性用完即清） */
    public static function checkCaptcha($input)
    {
        $expect = strtoupper(trim((string) (isset($_SESSION['captcha']) ? $_SESSION['captcha'] : '')));
        $got = strtoupper(trim($input));
        unset($_SESSION['captcha']);
        // 一次性
        return $expect !== '' && $got !== '' && hash_equals($expect, $got);
    }
}