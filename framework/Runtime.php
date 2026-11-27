<?php

namespace Mini;

/**
 * 运行模式组件（组件扩展，不修改任何既有 framework 文件）。
 *
 * 两种模式共用全部 CMS 核心代码：
 *   - standalone：独立建站，默认模式；
 *   - plugin    ：旧站增强，装到已有网站子目录，只读采集，绝不触碰旧站文件。
 *
 * 配置真源为 storage/config/runtime.json；配置缺失或非法时回退 standalone，
 * 保证「上传即用、升级不改内容」。本类只做读取与展示数据生成，无写盘副作用。
 */
final class Runtime
{
    const CONFIG_FILE = 'runtime.json';
    const DEFAULT_MODE = 'standalone';
    /** 读取完整配置（配置缺失回退内置最小结构） */
    public static function config()
    {
        $file = Loader::root() . '/storage/config/' . self::CONFIG_FILE;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        $data += ['version' => '1.0', 'mode' => self::DEFAULT_MODE, 'modes' => []];
        if (!is_array($data['modes']) || !$data['modes']) {
            $data['modes'] = self::builtinModes();
        }
        return $data;
    }
    /** 当前模式 key（白名单校验，非法回退 standalone） */
    public static function mode()
    {
        $cfg = self::config();
        $mode = (string) (isset($cfg['mode']) ? $cfg['mode'] : self::DEFAULT_MODE);
        return isset($cfg['modes'][$mode]) ? $mode : self::DEFAULT_MODE;
    }
    /** 是否旧站增强模式 */
    public static function isPlugin()
    {
        return self::mode() === 'plugin';
    }
    /** 当前模式展示数据（label/icon/summary/features/...） */
    public static function current()
    {
        $cfg = self::config();
        $mode = self::mode();
        $m = is_array(isset($cfg['modes'][$mode]) ? $cfg['modes'][$mode] : null) ? $cfg['modes'][$mode] : [];
        return ['key' => $mode] + $m;
    }
    /** 所有模式的展示数据（供切换选择器） */
    public static function options()
    {
        $cfg = self::config();
        $out = [];
        foreach ((array) (isset($cfg['modes']) ? $cfg['modes'] : []) as $k => $m) {
            if (is_array($m)) {
                $out[$k] = $m;
            }
        }
        return $out;
    }
    /** 生成可选接入代码片段：把 {{base}} 换成实际 base_url（Plugin 模式用） */
    public static function integrationSnippet($baseUrl = '')
    {
        $cfg = self::config();
        $tpl = (string) (isset($cfg['modes']['plugin']['integration_snippet']) ? $cfg['modes']['plugin']['integration_snippet'] : '');
        $base = rtrim($baseUrl, '/');
        return str_replace('{{base}}', $base, $tpl);
    }
    /** 内置兜底模式（配置缺失时不至于白屏） */
    private static function builtinModes()
    {
        return ['standalone' => ['label' => '独立建站', 'icon' => '🏠', 'summary' => '完整企业官网模式。'], 'plugin' => ['label' => '旧站增强（只读）', 'icon' => '🔌', 'summary' => '安装在已有网站子目录，只读采集。']];
    }
    /**
     * 写入模式（白名单校验 + JSON 校验 + 原子写）。
     * 只改 runtime.json 的 mode 字段，不动 site.json、不动任何内容文件。
     */
    public static function setMode($mode)
    {
        $cfg = self::config();
        if (!isset($cfg['modes'][$mode])) {
            return false;
        }
        $cfg['mode'] = $mode;
        try {
            FileWriter::writeJson('config', self::CONFIG_FILE, $cfg);
        } catch (\Exception $e) {
            return false;
        }
        return true;
    }
}