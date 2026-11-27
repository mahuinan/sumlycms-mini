<?php

namespace Mini\License;

use Mini\FileWriter;
/**
 * 客户端授权本地存储：零数据库，全部落 storage/config/*.json。
 *
 * - license.json      安装身份、许可证、激活挑战、运行状态
 * - license_keys.json Ed25519 公钥集合（支持 key_id 轮换）
 */
final class LicenseStorage
{
    const LICENSE_FILE = 'license.json';
    const KEYS_FILE = 'license_keys.json';
    const DEFAULT_KEY_ID = 'mini-ed25519-2026-01';
    /** 服务端第二阶段生成的公钥（base64 raw 32 bytes） */
    const DEFAULT_PUBLIC_KEY = '9edkBVziRH0fnF+NMcSay4SG/3eXqaLbPJFv8X0o6vQ=';
    /** @return array<string,mixed> */
    public function all()
    {
        $d = $this->readJson(self::LICENSE_FILE, $this->emptyLicense());
        // 结构兜底：旧版本文件缺字段时补齐，不覆盖用户已有值
        $base = $this->emptyLicense();
        foreach ($base as $k => $v) {
            if (!array_key_exists($k, $d)) {
                $d[$k] = $v;
            }
        }
        if (!is_array($d['runtime'])) {
            $d['runtime'] = $base['runtime'];
        }
        if (!is_array($d['activation'])) {
            $d['activation'] = $base['activation'];
        }
        return $d;
    }
    /** @return array<string,mixed>|null */
    public function license()
    {
        $d = $this->all();
        $lic = isset($d['license']) ? $d['license'] : null;
        return is_array($lic) && $lic !== [] ? $lic : null;
    }
    /** @return array<string,mixed> */
    public function runtime()
    {
        $d = $this->all();
        return is_array(isset($d['runtime']) ? $d['runtime'] : null) ? $d['runtime'] : [];
    }
    /** @return array<string,mixed> */
    public function activation()
    {
        $d = $this->all();
        return is_array(isset($d['activation']) ? $d['activation'] : null) ? $d['activation'] : [];
    }
    /** @param array<string,mixed> $license */
    public function saveLicense($license)
    {
        $d = $this->all();
        $d['license'] = $license;
        $d['runtime']['status_override'] = '';
        $d['runtime']['sync_error'] = '';
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
    }
    /** 清除本地授权，但保留安装身份与同步记录（不删文件） */
    public function clearLicense()
    {
        $d = $this->all();
        $d['license'] = null;
        $d['activation'] = $this->emptyLicense()['activation'];
        $d['runtime']['status_override'] = '';
        $d['runtime']['sync_error'] = '';
        $d['runtime']['last_sync_at'] = null;
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
    }
    /** @param array<string,mixed> $activation */
    public function saveActivation($activation)
    {
        $d = $this->all();
        $d['activation'] = $activation;
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
    }
    public function clearActivation()
    {
        $d = $this->all();
        $d['activation'] = $this->emptyLicense()['activation'];
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
    }
    /** @param array<string,mixed> $patch */
    public function setRuntime($patch)
    {
        $d = $this->all();
        $d['runtime'] = array_replace(is_array(isset($d['runtime']) ? $d['runtime'] : null) ? $d['runtime'] : [], $patch);
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
    }
    /** 获取或创建安装身份（Ed25519 安装密钥对，非 license 私钥） */
    public function installation()
    {
        $d = $this->all();
        $id = trim((string) (isset($d['installation_id']) ? $d['installation_id'] : ''));
        $pub = trim((string) (isset($d['install_public_key']) ? $d['install_public_key'] : ''));
        $sec = trim((string) (isset($d['install_secret_key']) ? $d['install_secret_key'] : ''));
        if ($id !== '' && $pub !== '' && $sec !== '') {
            return ['installation_id' => $id, 'install_public_key' => $pub, 'install_secret_key' => $sec];
        }
        $pair = LicenseVerifier::generateKeyPair();
        $d['installation_id'] = $this->newInstallationId();
        $d['install_public_key'] = $pair['public'];
        $d['install_secret_key'] = $pair['secret'];
        $d['runtime']['updated_at'] = date('c');
        $this->writeLicense($d);
        return ['installation_id' => $d['installation_id'], 'install_public_key' => $pair['public'], 'install_secret_key' => $pair['secret']];
    }
    /** @return array<string,mixed> */
    public function keys()
    {
        $d = $this->readJson(self::KEYS_FILE, $this->emptyKeys());
        if (!isset($d['keys']) || !is_array($d['keys'])) {
            $d = $this->emptyKeys();
            $this->writeKeys($d);
        }
        if (!isset($d['keys'][self::DEFAULT_KEY_ID])) {
            $d['keys'][self::DEFAULT_KEY_ID] = ['public' => self::DEFAULT_PUBLIC_KEY, 'active' => true, 'added_at' => date('c'), 'source' => 'bundled'];
            $d['default_key'] = self::DEFAULT_KEY_ID;
            $this->writeKeys($d);
        }
        return $d;
    }
    /** 按 key_id 取公钥（base64 raw 32 bytes） */
    public function publicKey($keyId)
    {
        $d = $this->keys();
        $item = isset($d['keys'][$keyId]) ? $d['keys'][$keyId] : null;
        return is_array($item) ? (string) (isset($item['public']) ? $item['public'] : '') : '';
    }
    /** 默认公钥 */
    public function defaultKeyId()
    {
        $d = $this->keys();
        return (string) (isset($d['default_key']) ? $d['default_key'] : self::DEFAULT_KEY_ID);
    }
    /** @param array<string,mixed> $d */
    private function writeLicense($d)
    {
        FileWriter::writeJson('config', self::LICENSE_FILE, $d);
    }
    /** @param array<string,mixed> $d */
    private function writeKeys($d)
    {
        FileWriter::writeJson('config', self::KEYS_FILE, $d);
    }
    /** @param array<string,mixed> $defaults */
    private function readJson($name, $defaults)
    {
        $raw = FileWriter::read('config', $name);
        if ($raw === '') {
            FileWriter::writeJson('config', $name, $defaults);
            return $defaults;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            FileWriter::writeJson('config', $name, $defaults);
            return $defaults;
        }
        return $data;
    }
    /** @return array<string,mixed> */
    private function emptyLicense()
    {
        return ['version' => 1, 'product' => 'sumlycms-mini', 'installation_id' => '', 'install_public_key' => '', 'install_secret_key' => '', 'license' => null, 'activation' => ['challenge_id' => '', 'method' => '', 'record_name' => '', 'record_value' => '', 'well_known_path' => '', 'expires_at' => '', 'license_key' => '', 'licensed_domain_hint' => ''], 'runtime' => ['last_sync_at' => null, 'last_sync_result' => '', 'sync_error' => '', 'status_override' => '', 'updated_at' => '']];
    }
    /** @return array<string,mixed> */
    private function emptyKeys()
    {
        return ['version' => 1, 'default_key' => self::DEFAULT_KEY_ID, 'keys' => [self::DEFAULT_KEY_ID => ['public' => self::DEFAULT_PUBLIC_KEY, 'active' => true, 'added_at' => date('c'), 'source' => 'bundled']]];
    }
    private function newInstallationId()
    {
        try {
            $bytes = random_bytes(16);
        } catch (\Throwable $e) {
            $bytes = md5((string) microtime(true) . (string) mt_rand(), true);
        }
        return 'ins_' . strtoupper(bin2hex($bytes));
    }
}