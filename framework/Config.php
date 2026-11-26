<?php
declare(strict_types=1);

namespace Mini;

/**
 * 站点/AI/管理员配置读写。全部落到 storage/config/*.json，无数据库。
 * 首次读取时若文件不存在，自动写入空模板，保证“上传即用”。
 */
final class Config
{
    private array $cache = [];
    private string $configDir;

    public function __construct(?string $configDir = null)
    {
        $this->configDir = $configDir ?? (Loader::root() . '/storage/config');
    }

    /** 各配置的默认骨架（同时用于 install 初始化） */
    public static function defaults(string $name): array
    {
        switch ($name) {
            case 'site':
                return [
                    'name' => '企业官网',
                    'company' => [
                        'name'         => '',
                        'credit_code'  => '',   // GEO: 统一社会信用代码
                        'industry'     => '',
                        'description'  => '',
                        'address'      => '',
                        'province'     => '',   // GEO: 省
                        'city'         => '',
                        'postal_code'  => '',   // GEO: 邮编
                        'country'      => 'CN', // GEO: 国家
                        'phone'        => '',
                        'email'        => '',
                        'service_area' => '',   // 兼容旧版：字符串（逗号分隔），输出时归一化为数组
                        'icp'          => '',   // 网站ICP备案号
                        'police'       => '',   // 公安部备案号
                        'geo'          => ['lat' => '', 'lng' => '', 'region' => '', 'city' => ''],
                    ],
                    'social'       => [
                        'weixin'    => '',      // 兼容旧版：原微信号文本
                        'wechat_qr' => '',      // 微信二维码图片地址
                        'qq'        => '',      // QQ 号
                        'whatsapp'  => '',      // WhatsApp（外贸常用）
                    ],
                    'default_lang' => 'zh-CN',
                    'base_url'     => '',
                    'business_hours' => [       // GEO: 营业时间（标准字段，空值不输出）
                        'mode'         => '',     // ''=未启用 | daily=每天同一时段 | weekly=周一至周五/周六/周日
                        'weekdays'     => ['', '', '', '', '', '', ''],  // 7 项，0=周一…6=周日，格式 "HH:MM-HH:MM"
                        'holiday_note' => '',     // 特殊节假日说明
                        'holiday_date' => ['', ''], // 生效日期区间 [起, 止]，YYYY-MM-DD
                    ],
                    'flags'        => [         // GEO: 前台显示开关
                        'show_map_contact'  => true,
                        'show_llms_footer'  => true,
                        // 图片 SEO 开关（默认勾选；关闭 = 退回旧版行为）
                        'optimize_images'   => true,   // 文件名清理（中文→拼音+短UUID）+ Alt 自动填充
                        'generate_webp'     => true,   // 生成 WebP 副本（quality 85，原图保留）
                    ],
                    'backup'       => [         // 备份根目录（空 = 回退 web root 内 storage/）
                        'root'          => '',   // 可填站点根之外的绝对路径，如 /www/backup/mini.cms.wang
                    ],
                    'unsplash'     => [         // Unsplash 官方图库（留空/禁用 = 仅手动上传）
                        'access_key'    => '',
                        'enabled'       => false,
                        'auto_compress' => true,
                        'max_width'     => 1200,
                        'per_page'      => 6,
                    ],
                ];
            case 'ai':
                return [
                    'provider' => '',
                    'api_key'  => '',
                    'api_url'  => '',
                    'model'    => '',
                    'enabled'  => false,
                ];
            case 'auth':
                return ['password_hash' => '', 'created_at' => ''];
            default:
                return [];
        }
    }

    /**
     * 根据当前请求的入口脚本路径自动推导站点根路径 base_url。
     * 实际推导逻辑已下沉到 Env（唯一的环境适配层），此处保留兼容入口。
     *
     * - 前台 index.php（根站 /index.php、子目录 /mini/index.php）→ 目录即子目录前缀
     * - 后台 admin/index.php（/admin/index.php、/mini/admin/index.php）→ 再去掉 /admin 段
     * - CLI/无 SCRIPT_NAME → 返回 null，调用方回退到 storage 中保存的值
     * 结果无前导协议/域名，形如 '' 或 '/mini'，无尾斜杠。
     */
    public static function detectBaseUrl(): ?string
    {
        return Env::detectBaseUrl();
    }

    /** 读配置；文件缺失时写空模板并返回默认值 */
    public function get(string $name): array
    {
        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }
        $file = $this->configDir . '/' . $name . '.json';
        $data = self::defaults($name);

        if (!is_file($file)) {
            FileWriter::writeJson('config', $name . '.json', $data);
            return $this->cache[$name] = $this->applyRuntimeSite($data, $name);
        }

        $raw = json_decode((string) file_get_contents($file), true);
        if (is_array($raw)) {
            $data = self::deepMerge($data, $raw);
        }
        return $this->cache[$name] = $this->applyRuntimeSite($data, $name);
    }

    /** web 环境下用自动推导值覆盖 site.base_url（仅内存，不写盘；CLI 保留存储值供静态导出） */
    private function applyRuntimeSite(array $data, string $name): array
    {
        if ($name === 'site') {
            $auto = self::detectBaseUrl();
            if ($auto !== null) {
                $data['base_url'] = $auto;
            }
        }
        return $data;
    }

    /** 写配置（原子写入，统一走 FileWriter） */
    public function set(string $name, array $data): bool
    {
        FileWriter::writeJson('config', $name . '.json', $data);
        $this->cache[$name] = $data;
        return true;
    }

    public function file(string $name): string
    {
        return $this->configDir . '/' . $name . '.json';
    }

    private static function deepMerge(array $base, array $override): array
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
                $base[$k] = self::deepMerge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }
}
