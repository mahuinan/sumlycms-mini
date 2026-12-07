<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
use Mini\Auth;
use Mini\AIClient;
use Mini\Ai\AiQuota;
use Mini\FileWriter;
use Mini\Runtime;
        headerHtml('settings');
        // 设置页标签导航：仅切换显示/隐藏，所有字段仍在同一个 form 内，避免保存时漏字段（坑库 K8）
        echo '<div class="bg-white rounded-xl border border-slate-200 p-2 mb-5 shadow-sm">'
            . '<div id="miniSettingsTabs" class="flex flex-wrap gap-1">';
        $miniTabs = [
            'site'       => '🏢 站点信息',
            'assets'     => '🖼️ 图片与存储',
            'geo'        => '🗺️ GEO 信息',
            'hours'      => '🕘 营业时间',
            'ai'         => '🤖 AI 配置',
            'system'     => '🔐 安全与维护',
            'rules'      => '🎛️ 系统规则',
            'rules_law'  => '🚫 广告法词表',
        ];
        foreach ($miniTabs as $miniTabKey => $miniTabLabel) {
            echo '<button type="button" data-tab="' . $miniTabKey . '" class="mini-tab-btn px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50">' . $miniTabLabel . '</button>';
        }
        echo '</div></div>';
        $co = $site['company']; $g = $co['geo'];
        $flags = $site['flags'] ?? [];
        // 备份根目录（备份移出 web root）表单回填 + 当前生效路径提示
        $bkRootCur = (string) ($site['backup']['root'] ?? '');
        $bkRootEff = \Mini\Backup::root($site);
        $bkOutside = \Mini\Backup::isOutsideWebRoot($site);
        // Unsplash 图库配置回填
        $uCfg = is_array($site['unsplash'] ?? null) ? $site['unsplash'] : [];
        // 营业时间（v1.2 GEO 字段）表单回填
        $bh = is_array($site['business_hours'] ?? null) ? $site['business_hours'] : [];
        $bhMode = (string) ($bh['mode'] ?? '');
        $bhWd0 = is_array($bh['weekdays'] ?? null) ? array_values($bh['weekdays']) : [];
        $bhWd0 = array_pad($bhWd0, 7, '');
        $bhWd  = (string) ($bhWd0[0] ?? '');
        $bhSat = (string) ($bhWd0[5] ?? '');
        $bhSun = (string) ($bhWd0[6] ?? '');
        // daily 模式回填：daily 模式下 7 天取值一致，取周一值即可
        $bhDaily = $bhWd;
        $bhRange = is_array($bh['holiday_date'] ?? null) ? array_values($bh['holiday_date']) : [];
        $bhNote = (string) ($bh['holiday_note'] ?? '');
        $bhFrom = (string) ($bhRange[0] ?? '');
        $bhTo   = (string) ($bhRange[1] ?? '');
        echo '<form method="post" enctype="multipart/form-data"><input type="hidden" name="do" value="save_settings">';
        echo '<div class="mini-tab-panel" data-panel="site">';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-5 pl-3 border-l-4 border-blue-600">站点信息</h2>'
            . '<div class="mb-4"><label class="block text-xs text-slate-500 mb-1.5">站点名称</label><input name="site_name" class="' . ic() . '" value="' . e($site['name']) . '"></div>';
        // Logo：当前文件预览 + 上传 + 恢复默认；落盘在 save_settings 端点处理（白名单扩展 + 2MB）
        $__logo = trim((string) ($site['logo'] ?? ''));
        echo '<div class="mb-4"><label class="block text-xs text-slate-500 mb-1.5">网站 Logo</label>'
            . '<div class="flex items-center gap-3 flex-wrap">'
            . ($__logo !== ''
                ? '<img src="' . e('/' . ltrim($__logo, '/')) . '" alt="logo" style="width:40px;height:40px;object-fit:contain;border:1px solid #e2e8f0;border-radius:8px;background:#fff;padding:2px">'
                : '<span class="text-xs text-slate-400">未设置，前台显示站点名首字</span>')
            . '<input type="file" name="logo_file" accept=".png,.jpg,.jpeg,.webp,.svg,.ico" class="' . ic() . ' !w-auto">'
            . ($__logo !== '' ? '<label class="text-xs text-slate-500 flex items-center gap-1.5"><input type="checkbox" name="logo_remove" value="1">恢复默认</label>' : '')
            . '</div>'
            . '<p class="text-xs text-slate-400 mt-1.5">支持 PNG / JPG / WebP / SVG / ICO，2MB 内，建议正方形；不选文件则保持当前不变。</p></div>'
            . '<div class="mb-4"><label class="block text-xs text-slate-500 mb-1.5">站点根路径 base_url（根据部署地址自动生成，无需手动填写）</label><input value="' . e($site['base_url'] ?: '/（站点根目录）') . '" readonly class="' . ic() . ' bg-slate-50 text-slate-500 cursor-default"><p class="text-xs text-slate-400 mt-1">系统按当前访问地址自动识别：根站留空，子目录部署（如 /mini/）自动加前缀。迁移目录后自动适配。</p></div>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
        foreach (['name'=>'公司名称','phone'=>'联系电话','email'=>'邮箱','address'=>'详细地址'] as $k=>$label) {
            echo '<div><label class="block text-xs text-slate-500 mb-1.5">' . $label . '</label><input name="c_' . $k . '" class="' . ic() . '" value="' . e($co[$k] ?? '') . '"></div>';
        }
        echo '<div class="md:col-span-2 -mt-1"><p class="text-xs text-slate-400 mb-0">📍 所在城市已统一到下方「GEO 基础信息」的省/市联动中选择，此处不再重复填写。</p></div>'
            . '</div>'
            . '<div class="mt-4"><label class="block text-xs text-slate-500 mb-1.5">公司简介</label><textarea name="c_description" rows="3" class="' . ic() . ' resize-y">' . e($co['description'] ?? '') . '</textarea></div>'
            // 备案信息（工厂合规展示）
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">网站备案号（ICP）</label><input name="c_icp" class="' . ic() . '" value="' . e($co['icp'] ?? '') . '" placeholder="如：粤ICP备12345678号"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">公安部备案号</label><input name="c_police" class="' . ic() . '" value="' . e($co['police'] ?? '') . '" placeholder="如：粤公网安备44030002000000号"></div>'
            . '</div>'
            // 微信二维码（图片上传）
            . '<div class="mt-4"><label class="block text-xs text-slate-500 mb-1.5">微信二维码（上传图片，前台联系页展示）</label>' . imageFieldHtml('social_wechat_qr', $site['social']['wechat_qr'] ?? '') . '</div>'
            // 其他聊天方式
            . '<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">QQ</label><input name="social_qq" class="' . ic() . '" value="' . e($site['social']['qq'] ?? '') . '" placeholder="如：123456789"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">WhatsApp</label><input name="social_whatsapp" class="' . ic() . '" value="' . e($site['social']['whatsapp'] ?? '') . '" placeholder="如：+86 13800138000"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">微信号（选填）</label><input name="weixin" class="' . ic() . '" value="' . e($site['social']['weixin'] ?? '') . '" placeholder="兼容旧版，选填"></div>'
            . '</div>'
            . '</div></div>'; // 站点信息卡片 + panel site 结束
        // ===== 图片与存储标签：图片SEO / 备份目录 / Unsplash =====
        echo '<div class="mini-tab-panel" data-panel="assets" style="display:none">';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-5 pl-3 border-l-4 border-blue-600">🖼️ 图片与存储</h2>'
            // ===== 图片 SEO 增强开关（上传即处理，默认勾选）=====
            . '<div class="mt-5 pt-4 border-t border-slate-100">'
            . '<p class="text-xs text-slate-400 mb-2">🖼️ 图片 SEO 增强（上传即处理 · 原图始终保留）</p>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="flag_optimize_images" value="1"' . (!empty($flags['optimize_images']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 自动优化图片文件名与 Alt 文本</label>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-1"><input type="checkbox" name="flag_generate_webp" value="1"' . (!empty($flags['generate_webp']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 生成 WebP 格式图片</label>'
            . '<p class="text-xs text-slate-400 mt-2">文件名自动转拼音并去特殊字符（设备照片 (3).jpg → shebei-zhaopian-3-xxxxxx.jpg）；上传后自动补 Alt 文本（页面标题 + 图片序号，可手动覆盖）；WebP 副本与原图同目录并存，前台优先加载 WebP、不支持时回落原图。关闭开关即退回旧版行为。</p>'
            . '</div>'
            // ===== 备份根目录（备份移出 web root）=====
            . '<div class="mt-5 pt-4 border-t border-slate-100">'
            . '<p class="text-xs text-slate-400 mb-2">🗄️ 备份根目录（把历史版本备份移出网站根目录）</p>'
            . '<input name="backup_root" class="' . ic() . '" value="' . e($bkRootCur) . '" placeholder="留空 = 使用站点内 storage/（默认）">'
            . '<p class="text-xs text-slate-400 mt-2">当前生效目录：<code class="text-slate-500">' . e($bkRootEff) . '</code>'
            . ($bkOutside ? ' <span class="text-emerald-600">（已在网站根目录之外 ✓）</span>' : ' <span class="text-amber-600">（仍在网站根目录内，建议填站点根之外的绝对路径）</span>')
            . '</p>'
            . '<p class="text-xs text-slate-400 mt-1">备份目录内含旧版入口文件与后台源码，一旦被直接访问等同源码泄露。填入站点根之外的绝对路径（如 /www/backup/mini.cms.wang）即可彻底移出公网可达范围；留空则回退到站点内 storage/，功能不受影响。</p>'
            . '</div>'
            // ===== Unsplash 官方图库（留空/禁用 = 仅手动上传）=====
            . '<div class="mt-5 pt-4 border-t border-slate-100">'
            . '<p class="text-xs text-slate-400 mb-2">🖼️ Unsplash 免费图库（官方 API · 仅文章编辑页使用）</p>'
            . '<label class="block text-xs text-slate-500 mb-1.5">Access Key（留空则文章编辑页只显示手动上传，搜索区自动隐藏）</label>'
            . '<input name="unsplash_key" class="' . ic() . '" value="' . e((string) ($uCfg['access_key'] ?? '')) . '" placeholder="Unsplash Client-ID" autocomplete="off">'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-3">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">下载宽度（px，320-2400）</label>'
            . '<input name="unsplash_max_width" type="number" min="320" max="2400" class="' . ic() . '" value="' . e((int) ($uCfg['max_width'] ?? 1200)) . '"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">每次搜索显示张数（1-30）</label>'
            . '<input name="unsplash_per_page" type="number" min="1" max="30" class="' . ic() . '" value="' . e((int) ($uCfg['per_page'] ?? 6)) . '"></div></div>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-3"><input type="checkbox" name="unsplash_enabled" value="1"' . (!empty($uCfg['enabled']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 启用 Unsplash 搜索</label>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-1"><input type="checkbox" name="unsplash_auto_compress" value="1"' . (($uCfg['auto_compress'] ?? true) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 下载后自动重命名、压缩并生成 WebP 副本</label>'
            . '<p class="text-xs text-slate-400 mt-2">仅调用 Unsplash 官方 API（api.unsplash.com），不做全站抓取。下载图片保存到本地 storage/media/，保留作者与来源标注；Key 未配置时不影响手动上传与已有内容。压缩与 WebP 由站点图片 SEO 开关共同决定。</p>'
            . '</div>'
            . '</div></div>'; // 图片与存储卡片 + panel assets 结束
        // ===== GEO 基础信息分组（v1.1）=====
        $co = $site['company']; $g = $co['geo'] ?? [];
        $flags = $site['flags'] ?? [];
        // 行政区划 / 行业分类：读取本地 JSON（离线可用，随 storage 备份恢复）
        $regionsDoc = json_decode(FileWriter::read('config', 'regions.json'), true) ?: [];
        $provinces = $regionsDoc['provinces'] ?? [];
        $indDoc = json_decode(FileWriter::read('config', 'industries.json'), true) ?: [];
        $indItems = $indDoc['items'] ?? [];
        // 结构：{省名:{region:大区, center:[lng,lat], names:[城市名...], coord:{城市名:[lng,lat]}}}
        $geoMap = [];
        foreach ($provinces as $pr) {
            $pname = (string) $pr['name'];
            $names = [];
            $coord = [];
            foreach (($pr['cities'] ?? []) as $ct) {
                $cn = (string) $ct['name'];
                $names[] = $cn;
                $coord[$cn] = $ct['center'] ?? null;
            }
            if (!$names) { $names[] = $pname; $coord[$pname] = $pr['center'] ?? null; } // 直辖市：城市=省名
            $geoMap[$pname] = [
                'region' => (string) ($pr['region'] ?? ''),
                'center' => $pr['center'] ?? null,
                'names'  => $names,
                'coord'  => $coord,
            ];
        }
        $curProv = (string) ($co['province'] ?? '');
        // 兼容老数据：geo.city 为空时回退到 company.city（统一前只在站点信息填过城市的情况）
        $curCity = (string) (($g['city'] ?? '') !== '' ? $g['city'] : ($co['city'] ?? ''));
        $curInd  = (string) ($co['industry'] ?? '');
        echo '<div class="mini-tab-panel" data-panel="geo" style="display:none">'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-5 pl-3 border-l-4 border-blue-600">🗺️ GEO 基础信息</h2>'
            . '<p class="text-xs text-slate-400 mb-4 -mt-2">用于企业结构化标识、本地搜索可见性与 AI 引用；地区从本地行政区划数据中选择；行业按 GB/T 4754 国家标准门类选择，需要展示细分行业时可切到「自定义 / 手动填写」，均可留空。</p>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">统一社会信用代码</label><input name="c_credit_code" class="' . ic() . '" value="' . e($co['credit_code'] ?? '') . '" placeholder="可选，18位，用于企业结构化标识"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">所属行业</label><select name="c_industry" id="c_industry_sel" class="' . ic() . '"><option value="">请选择行业</option>';
        $indStd      = \Mini\Rules::isStandardIndustry($curInd);
        $indCustomOn = (!$indStd && $curInd !== '');
        $indSuggest  = \Mini\Rules::industrySuggestion($curInd);
        foreach ($indItems as $it) {
            $nm = (string) $it['name'];
            echo '<option value="' . e($nm) . '"' . ($curInd === $nm ? ' selected' : '') . '>' . e((string) $it['code']) . ' · ' . e($nm) . '</option>';
        }
        if (\Mini\Rules::industryAllowCustom()) {
            echo '<option value="__custom__"' . ($indCustomOn ? ' selected' : '') . '>' . e(\Mini\Rules::industryCustomLabel()) . '</option>';
        }
        echo '</select>';
        if (\Mini\Rules::industryAllowCustom()) {
            echo '<input name="c_industry_text" id="c_industry_text" class="' . ic() . ' mt-2" style="display:' . ($indCustomOn ? 'block' : 'none') . '" value="' . e($indCustomOn ? $curInd : '') . '" placeholder="填写细分行业名称">';
            echo '<p class="text-xs text-slate-400 mt-1 mb-0" id="c_industry_note" style="display:' . ($indCustomOn ? 'block' : 'none') . '">'
               . e(\Mini\Rules::industryCustomHint());
            if ($indCustomOn && $indSuggest !== '') {
                echo ' <button type="button" id="ind_use_standard" data-standard="' . e($indSuggest) . '" class="text-blue-600 hover:underline">↩ 采用系统建议「' . e($indSuggest) . '」</button>';
            }
            echo '</p>';
        }
        echo '</div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">国家</label><select name="c_country" class="' . ic() . '"><option value="CN"' . (($co['country'] ?? 'CN') === 'CN' ? ' selected' : '') . '>中国</option></select></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">省份</label><select name="c_province" id="geo_province" class="' . ic() . '"><option value="">请选择省份</option>';
        $provFound = false;
        foreach ($provinces as $pr) {
            $nm = (string) $pr['name'];
            $sel = ($curProv === $nm) ? ' selected' : '';
            if ($sel) { $provFound = true; }
            echo '<option value="' . e($nm) . '"' . $sel . '>' . e($nm) . '</option>';
        }
        if ($curProv !== '' && !$provFound) {
            echo '<option value="' . e($curProv) . '" selected>' . e($curProv) . '（自定义）</option>';
        }
        echo '</select></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">城市 <span class="text-blue-500">·全站唯一城市源</span></label><select name="geo_city" id="geo_city_sel" class="' . ic() . '"><option value="">请选择城市</option></select></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">邮编</label><input name="c_postal_code" class="' . ic() . '" value="' . e($co['postal_code'] ?? '') . '" placeholder="如：200000"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">服务区域（逗号分隔）</label><input name="c_service_area" class="' . ic() . '" value="' . e($co['service_area'] ?? '') . '" placeholder="如：华东,华南,华北,全国"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">全局地区后缀 <span class="text-slate-400">·页面留空时继承</span></label><input name="default_region_suffix" class="' . ic() . '" value="' . e($site['defaults']['region_suffix'] ?? '') . '" placeholder="如：上海本地服务 · 次日上门"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">地图链接（高德/百度分享）</label><input name="c_map_link" class="' . ic() . '" value="' . e($co['map_link'] ?? '') . '" placeholder="https://..."><p class="text-xs text-slate-400 mt-1">填入后 llms.txt 输出「地图」行；留空不输出</p></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">地图服务商</label><select name="c_map_provider" class="' . ic() . '">'
            . '<option value="amap"' . (($co['map_provider'] ?? 'amap') === 'amap' ? ' selected' : '') . '>高德</option>'
            . '<option value="baidu"' . (($co['map_provider'] ?? '') === 'baidu' ? ' selected' : '') . '>百度</option>'
            . '<option value="other"' . (($co['map_provider'] ?? '') === 'other' ? ' selected' : '') . '>其它</option></select></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">纬度 lat <span class="text-blue-500">·选城市自动带出</span></label><input name="geo_lat" id="geo_lat" class="' . ic() . '" value="' . e($g['lat'] ?? '') . '" placeholder="如：31.2304"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">经度 lng <span class="text-blue-500">·选城市自动带出</span></label><input name="geo_lng" id="geo_lng" class="' . ic() . '" value="' . e($g['lng'] ?? '') . '" placeholder="如：121.4737"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">地区（region）<span class="text-blue-500">·选省自动带出</span></label><input name="geo_region" id="geo_region" class="' . ic() . '" value="' . e($g['region'] ?? '') . '" placeholder="如：华东"></div>'
            . '<div class="md:col-span-2 -mt-1"><button type="button" id="geo_autofill" class="text-xs px-3 py-1.5 rounded-lg border border-blue-300 text-blue-600 hover:bg-blue-50">↻ 按当前省/市重新填充经纬度与地区</button><span class="text-xs text-slate-400 ml-2">坐标为城市中心点，可手动微调</span></div>'
            . '</div>'
            . '<div class="mt-4 space-y-2">'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="flag_show_map_contact" value="1"' . (!empty($flags['show_map_contact']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 联系页嵌入地图（经纬度填写后生效）</label>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="flag_show_llms_footer" value="1"' . (!empty($flags['show_llms_footer']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 页脚显示 llms.txt 链接（便于 AI 抓取）</label>'
            . '</div>'
            // ===== 营业时间拆到独立标签：先关闭 GEO 卡片与 panel =====
            . '</div></div>'
            . '<div class="mini-tab-panel" data-panel="hours" style="display:none">'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-2 pl-3 border-l-4 border-blue-600">🕘 营业时间</h2>'
            . '<p class="text-xs text-slate-400 mb-4">与结构化数据 / llms.txt / 联系页 / 页脚 四处同步输出；不启用则四处均不输出。</p>'
            // ===== 营业时间（v1.2 标准 GEO 字段）=====
            . '<div class="mt-1">'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">设置方式</label>'
            . '<select name="bh_mode" id="bh_mode" class="' . ic() . '">'
            . '<option value=""' . ($bhMode === '' ? ' selected' : '') . '>不启用（不输出任何营业时间信息）</option>'
            . '<option value="daily"' . ($bhMode === 'daily' ? ' selected' : '') . '>每天同一时段</option>'
            . '<option value="weekly"' . ($bhMode === 'weekly' ? ' selected' : '') . '>分段设置（周一至周五 / 周六 / 周日）</option>'
            . '</select></div>'
            . '<div id="bh_daily_wrap"><label class="block text-xs text-slate-500 mb-1.5">每日营业时间</label>'
            . '<input name="bh_daily" class="' . ic() . '" value="' . e($bhDaily) . '" placeholder="如：09:00-18:00">'
            . '<p class="text-xs text-slate-400 mt-1">格式 09:00-18:00；留空或填 00:00-00:00 表示休息；一天两段用逗号分隔：08:00-12:00,14:00-18:00</p></div>'
            . '</div>'
            . '<div id="bh_weekly_wrap" class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">周一至周五</label><input name="bh_wd" class="' . ic() . '" value="' . e($bhWd) . '" placeholder="09:00-18:00"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">周六</label><input name="bh_sat" class="' . ic() . '" value="' . e($bhSat) . '" placeholder="09:00-13:00"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">周日</label><input name="bh_sun" class="' . ic() . '" value="' . e($bhSun) . '" placeholder="留空 = 休息"></div>'
            . '</div>'
            . '<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">特殊节假日说明</label><input name="bh_holiday_note" class="' . ic() . '" value="' . e($bhNote) . '" placeholder="如：春节假期暂停营业"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">生效日期（起）</label><input type="date" name="bh_holiday_from" class="' . ic() . '" value="' . e($bhFrom) . '"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">生效日期（止）</label><input type="date" name="bh_holiday_to" class="' . ic() . '" value="' . e($bhTo) . '"></div>'
            . '</div>'
            . '<p class="text-xs text-slate-400 mt-2">留空 = 不输出；启用后自动生成 openingHoursSpecification 结构化数据、llms.txt「### 营业时间」章节、联系页营业时间区块与页脚迷你版。</p>'
            . '</div>'
            . '</div>'
            . '</div>' // 营业时间内容 + hours 卡片 + hours panel 结束
            . '<script>(function(){var m=document.getElementById("bh_mode"),dw=document.getElementById("bh_daily_wrap"),ww=document.getElementById("bh_weekly_wrap");'
            . 'if(!m||!dw||!ww)return;function sync(){dw.style.display=m.value==="daily"?"":"none";ww.style.display=m.value==="weekly"?"":"none";}'
            . 'm.addEventListener("change",sync);sync();})();</script>'
            . '<script>(function(){var map=' . json_encode($geoMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ';'
            . 'var curCity=' . json_encode($curCity, JSON_UNESCAPED_UNICODE) . ';'
            . 'var pv=document.getElementById("geo_province"),cv=document.getElementById("geo_city_sel");'
            . 'var latI=document.getElementById("geo_lat"),lngI=document.getElementById("geo_lng"),regI=document.getElementById("geo_region");'
            . 'if(!pv||!cv)return;'
            . 'function fill(keep){var p=map[pv.value]||{};var list=p.names||[];var keepVal=keep?curCity:"";'
            . 'cv.innerHTML="";var o0=document.createElement("option");o0.value="";o0.textContent="请选择城市";cv.appendChild(o0);'
            . 'var found=false;list.forEach(function(c){var o=document.createElement("option");o.value=c;o.textContent=c;'
            . 'if(keepVal&&c===keepVal){o.selected=true;found=true;}cv.appendChild(o);});'
            . 'if(keepVal&&!found){var ox=document.createElement("option");ox.value=keepVal;ox.textContent=keepVal+"（自定义）";ox.selected=true;cv.appendChild(ox);}}'
            . 'function applyCoord(center){if(!center||center.length<2)return;if(latI)latI.value=center[1];if(lngI)lngI.value=center[0];}'
            . 'function applyProvince(){var p=map[pv.value]||{};if(regI)regI.value=p.region||"";'
            . 'var list=p.names||[];if(list.length===1&&p.coord&&p.coord[list[0]])applyCoord(p.coord[list[0]]);}' // 直辖市：省=市，直接带坐标
            . 'fill(true);' // 初始化只恢复城市下拉，不覆盖已保存的经纬度/地区
            . 'pv.addEventListener("change",function(){fill(false);applyProvince();});'
            . 'cv.addEventListener("change",function(){var p=map[pv.value]||{};applyCoord(p.coord&&p.coord[cv.value]);});'
            . 'var btn=document.getElementById("geo_autofill");if(btn)btn.addEventListener("click",function(){applyProvince();var p=map[pv.value]||{};'
            . 'var city=cv.value||((p.names||[])[0]);applyCoord(p.coord&&p.coord[city]);});})();</script>';
        // 仅保留国内主流服务商预设（端点与模型名按各厂商 2026-11 官方文档核对）；仍可手动输入任意兼容模型名
        // apply = 该服务商 API Key 申请 / 控制台地址，页面上显示为「申请 API Key ↗」
        $aiPresets = [
            ''            => ['label' => '— 自定义 / 手动 —', 'url' => '', 'models' => [], 'default' => '', 'apply' => ''],
            'bailian'     => ['label' => '阿里百炼（通义千问）', 'url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions',
                'models' => ['qwen-plus', 'qwen3-max', 'qwen3-32b', 'qwen-flash', 'qwen-long'], 'default' => 'qwen-plus', 'apply' => 'https://bailian.console.aliyun.com/'],
            'deepseek'    => ['label' => 'DeepSeek 深度求索', 'url' => 'https://api.deepseek.com/v1/chat/completions',
                'models' => ['deepseek-chat', 'deepseek-reasoner'], 'default' => 'deepseek-chat', 'apply' => 'https://platform.deepseek.com/api_keys'],
            'zhipu'       => ['label' => '智谱 GLM（BigModel）', 'url' => 'https://open.bigmodel.cn/api/paas/v4/chat/completions',
                'models' => ['glm-4.7', 'glm-4.6', 'glm-4.5-air', 'glm-4.5-flash'], 'default' => 'glm-4.7', 'apply' => 'https://open.bigmodel.cn/usercenter/apikeys'],
            'moonshot'    => ['label' => '月之暗面 Kimi（Moonshot）', 'url' => 'https://api.moonshot.cn/v1/chat/completions',
                'models' => ['kimi-k2-0711-preview', 'kimi-k2-0905-preview', 'moonshot-v1-128k', 'moonshot-v1-32k'], 'default' => 'kimi-k2-0711-preview', 'apply' => 'https://platform.moonshot.cn/console/api-keys'],
            'doubao'      => ['label' => '字节豆包（火山方舟）', 'url' => 'https://ark.cn-beijing.volces.com/api/v3/chat/completions',
                'models' => ['doubao-seed-1-6-250615', 'doubao-1-5-pro-32k-250115', 'doubao-1-5-lite-32k-250115'], 'default' => 'doubao-seed-1-6-250615', 'apply' => 'https://console.volcengine.com/ark'],
            'qianfan'     => ['label' => '百度千帆（文心）', 'url' => 'https://qianfan.baidubce.com/v2/chat/completions',
                'models' => ['ernie-5.0', 'ernie-4.5-turbo-128k', 'ernie-x1-turbo-32k', 'deepseek-v3.2'], 'default' => 'ernie-5.0', 'apply' => 'https://console.bce.baidu.com/qianfan/'],
            'hunyuan'     => ['label' => '腾讯混元', 'url' => 'https://api.hunyuan.cloud.tencent.com/v1/chat/completions',
                'models' => ['hunyuan-turbo', 'hunyuan-pro', 'hunyuan-standard', 'hunyuan-lite'], 'default' => 'hunyuan-turbo', 'apply' => 'https://cloud.tencent.com/product/hunyuan'],
            'spark'       => ['label' => '讯飞星火', 'url' => 'https://spark-api-open.xf-yun.com/v2/chat/completions',
                'models' => ['spark-x', 'spark-4.0-ultra', 'spark-4.0-pro', 'spark-lite'], 'default' => 'spark-x', 'apply' => 'https://console.xfyun.cn/'],
            'siliconflow' => ['label' => '硅基流动 SiliconFlow', 'url' => 'https://api.siliconflow.cn/v1/chat/completions',
                'models' => ['deepseek-ai/DeepSeek-V3.2', 'Pro/deepseek-ai/DeepSeek-V3.2', 'Qwen/Qwen3-8B', 'Qwen/Qwen2.5-72B-Instruct'], 'default' => 'deepseek-ai/DeepSeek-V3.2', 'apply' => 'https://cloud.siliconflow.cn/account/ak'],
        ];
        // 未配置过时默认 DeepSeek，并预填其端点与推荐模型；用户填好 Key 即可启用
        $curProvider = (string) ($aiCfg['provider'] ?? '');
        if ($curProvider === '' || !isset($aiPresets[$curProvider])) { $curProvider = 'deepseek'; }
        $aiUrl   = (string) ($aiCfg['api_url'] ?? '');
        $aiModel = (string) ($aiCfg['model'] ?? '');
        if ($aiUrl === '')   { $aiUrl = (string) ($aiPresets[$curProvider]['url'] ?? ''); }
        if ($aiModel === '') { $aiModel = (string) ($aiPresets[$curProvider]['default'] ?? ''); }
        $allModels = [];
        foreach ($aiPresets as $preset) { foreach ($preset['models'] as $m) { $allModels[$m] = true; } }
        $allModels = array_keys($allModels);

        echo '<div class="mini-tab-panel" data-panel="ai" style="display:none">';
        // 商业授权自带平台 AI 额度：不填自己的 Key 也能生成，额度记在授权上
        $aiClient = AIClient::fromConfig($config);
        if ($aiClient->proxyAvailable()) {
            $aiQuota = $aiClient->quota();
            echo '<div class="mb-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">'
                . '<div class="font-semibold">这份授权含平台 AI 额度</div>';
            echo '<div class="mt-1">';
            echo $aiClient->enabled()
                ? '你填了自己的 Key，平时走自己的；Key 没配或调用失败时才用平台额度。'
                : '现在没填 Key，AI 走平台额度。';
            echo '</div>';
            if (!empty($aiQuota['ok'])) {
                echo '<div class="mt-1 text-xs">' . e(AiQuota::summary($aiQuota)) . '</div>';
            }
            echo '<div class="mt-1 text-xs">AI token 用完了可以在「AI token」页加购，到账后点刷新就能继续用。</div>';
            echo '<div class="mt-2 flex flex-wrap items-center gap-2">'
                . '<a href="index.php?a=token_buy">'
                . '<button type="button" class="text-xs border border-blue-300 bg-white text-blue-700 rounded px-2 py-1">加购 AI token</button></a>'
                . '<button type="submit" form="aiQuotaRefreshForm" class="text-xs border border-slate-300 bg-white text-slate-600 rounded px-2 py-1">刷新额度</button>'
                . '</div>';
            echo '</div>';
        }
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-2 pl-3 border-l-4 border-blue-600">AI 配置（留空 = 离线手动模式）</h2>'
            . '<p class="text-xs text-slate-400 mb-4 pl-3">统一走 OpenAI 兼容协议；选择服务商会自动填入端点与推荐模型，模型名也可手动输入任意兼容值。</p>'
            . '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">服务商</label>'
            . '<select name="ai_provider" id="ai_provider" class="' . ic() . '">';
        foreach ($aiPresets as $key => $preset) {
            $sel = ($curProvider === $key) ? ' selected' : '';
            echo '<option value="' . e($key) . '"' . $sel . '>' . e($preset['label']) . '</option>';
        }
        $applyUrl = (string) ($aiPresets[$curProvider]['apply'] ?? '');
        echo '</select>'
            . '<p class="text-xs mt-1 mb-0"><a id="ai_apply_link" href="' . e($applyUrl) . '" target="_blank" rel="noopener noreferrer" class="text-blue-600 hover:underline"' . ($applyUrl === '' ? ' style="display:none"' : '') . '>申请 API Key ↗</a></p></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">模型名称（可下拉选 / 手动输入）</label>'
            . '<input name="ai_model" id="ai_model" list="ai_model_list" class="' . ic() . '" value="' . e($aiModel) . '" placeholder="deepseek-chat">'
            . '<datalist id="ai_model_list">';
        foreach ($allModels as $m) { echo '<option value="' . e($m) . '"></option>'; }
        echo '</datalist>'
            . '<p class="text-xs text-slate-400 mt-1">预设模型为快捷选项，实际可用名以服务商当前列表为准</p></div></div>'
            . '<div class="mt-4"><label class="block text-xs text-slate-500 mb-1.5">API URL（OpenAI 兼容 chat/completions 端点）</label>'
            . '<input name="ai_url" id="ai_url" class="' . ic() . '" value="' . e($aiUrl) . '" placeholder="https://api.deepseek.com/v1/chat/completions"></div>'
            . '<div class="mt-4"><label class="block text-xs text-slate-500 mb-1.5">API Key</label>'
            . '<input name="ai_key" type="password" class="' . ic() . '" value="' . e((string) ($aiCfg['api_key'] ?? '')) . '"></div>'
            . '<label class="flex items-center gap-2 text-sm text-slate-600 mt-4"><input type="checkbox" name="ai_enabled" value="1"' . (!empty($aiCfg['enabled']) ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 启用 AI 助手</label>'
            . '<p class="text-xs text-slate-400 mt-2 mb-0 pl-6">全站 AI 总开关。开启后编辑页出现 AI 助手和补全入口；关掉或留空密钥，AI 面板会收起，内容编辑、模板、发布和前台照常按手动模式跑。生成结果先预览、确认后才写入，不会覆盖手动改过的内容。</p>'
            . '<div class="mt-4 border-t border-slate-100 pt-4">'
            . '<div class="text-xs font-semibold text-slate-700 mb-2">▾ AI 内容优化偏好</div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">行业类型</label>'
            . '<select name="ai_industry" class="' . ic() . '">';
        $curIndustry = \Mini\Rules::validIndustry((string) ($site['ai_industry'] ?? 'general'));
        foreach (\Mini\Rules::aiIndustries() as $iKey => $iProfile) {
            echo '<option value="' . e($iKey) . '"' . ($iKey === $curIndustry ? ' selected' : '') . '>' . e((string) $iProfile['label']) . '</option>';
        }
        echo '</select>'
            . '<p class="text-xs text-slate-400 mt-1 mb-0">仅调整 AI 生成建议时的描述侧重点（行业画像与提示词来自系统配置文件，新增行业无需改代码）；不影响已有内容，留空按「通用企业站」处理。</p>'
            . '</div></div>'
            . '</div></div>'; // AI 卡片 + panel ai 结束
        echo '<script>(function(){var presets=' . json_encode($aiPresets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ';'
            . 'var sel=document.getElementById("ai_provider"),url=document.getElementById("ai_url"),model=document.getElementById("ai_model"),apply=document.getElementById("ai_apply_link");'
            . 'if(!sel||!url||!model)return;'
            . 'sel.addEventListener("change",function(){var p=presets[sel.value]||{};'
            . 'if(p.url)url.value=p.url;'
            . 'if(p.default&&(!model.value||(p.models&&p.models.indexOf(model.value)<0)))model.value=p.default;'
            . 'if(apply){if(p.apply){apply.href=p.apply;apply.style.display="";}else{apply.style.display="none";}}'
            . '});})();</script>';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-4 mb-5 shadow-sm flex flex-wrap items-center justify-between gap-3">'
            . '<span class="text-xs text-slate-400">切换标签不会丢失已填内容：站点设置字段同属一个表单；「🎛️ 系统规则 / 🚫 广告法词表」为另一独立表单，需单独保存。</span>'
            . '<button class="' . bc('ok') . '">保存设置</button>'
            . '</div></form>';
        echo '<form id="aiQuotaRefreshForm" method="post" style="display:none"><input type="hidden" name="do" value="ai_quota_refresh"></form>';
        echo '<div class="mini-tab-panel" data-panel="system" style="display:none">';
        // ===== 运行模式卡片（Standalone / Plugin）：纯新增，独立端点切换，不动 save_settings 大表单 =====
        $__rt = Runtime::current();
        $__rtOpts = Runtime::options();
        $__rtBase = (string) ($site['base_url'] ?? '');
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">🔀 运行模式 <span class="text-xs font-normal text-slate-400 ml-2">' . e($__rt['icon'] ?? '') . ' ' . e($__rt['label'] ?? '') . '（当前）</span></h2>'
            . '<p class="text-xs text-slate-500 mt-0 mb-3">' . e($__rt['summary'] ?? '') . '</p>';
        // 模式切换（两个独立表单按钮，走 set_runtime_mode 端点，不进大表单）
        echo '<div class="flex flex-wrap gap-2 mb-4">';
        foreach ($__rtOpts as $__rk => $__ro) {
            $__on = ($__rk === ($__rt['key'] ?? ''));
            echo '<form method="post" class="m-0" onsubmit="return miniConfirm(\'切换运行模式只改变系统行为边界，不改动任何内容数据。确认切换？\')">'
                . '<input type="hidden" name="do" value="set_runtime_mode"><input type="hidden" name="mode" value="' . e($__rk) . '">'
                . '<button class="' . ($__on ? bc('ok') : bc('ghost')) . '">' . ($__on ? '✓ ' : '') . e($__ro['icon'] ?? '') . ' ' . e($__ro['label'] ?? $__rk) . '</button></form>';
        }
        echo '</div>';
        // 当前模式能力清单
        $__rtList = $__rt['features'] ?? ($__rt['guarantees'] ?? []);
        if ($__rtList) {
            echo '<ul class="text-xs text-slate-600 mb-2" style="padding-left:18px">';
            foreach ($__rtList as $__f) { echo '<li class="mb-1">' . e((string) $__f) . '</li>'; }
            echo '</ul>';
        }
        // Plugin 模式：展示"不碰旧站"保证 + 可选接入代码片段（默认不启用）
        if (Runtime::isPlugin()) {
            $__guar = $__rt['guarantees'] ?? [];
            if ($__guar) {
                echo '<div class="mt-3 p-3 rounded-lg bg-emerald-50 border border-emerald-200">'
                    . '<div class="text-xs font-semibold text-emerald-800 mb-2">🛡️ 旧站安全保障（plugin 模式始终生效）</div>'
                    . '<ul class="text-xs text-emerald-700 mb-0" style="padding-left:18px">';
                foreach ($__guar as $__gg) { echo '<li class="mb-1">' . e((string) $__gg) . '</li>'; }
                echo '</ul></div>';
            }
            echo '<div class="mt-3 p-3 rounded-lg bg-amber-50 border border-amber-200">'
                . '<div class="text-xs font-semibold text-amber-800 mb-2">🔌 可选接入（默认不启用）</div>'
                . '<p class="text-xs text-amber-700 mt-0 mb-2">' . e((string) ($__rt['integration_note'] ?? '')) . '</p>'
                . '<textarea readonly rows="4" class="' . ic() . ' font-mono text-xs bg-white" style="resize:vertical">'
                . e(Runtime::integrationSnippet($__rtBase)) . '</textarea>'
                . '<p class="text-xs text-amber-600 mt-1 mb-0">↑ 由旧站站长自行复制添加，本系统不会自动写入旧站任何文件。</p></div>';
        }
        echo '</div>';
        // ===== 管理员管理：多账号 + 修改自己密码 =====
        $__admins = Auth::admins();
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-1 pl-3 border-l-4 border-blue-600">👥 管理员账户</h2>'
            . '<p class="text-[11px] text-slate-400 mb-4 pl-3">当前登录：<b>' . e($__me) . '</b> · 所有管理员权限相同 · admin 为根账号不可删除</p>'
            . '<div class="overflow-x-auto mb-5"><table class="w-full text-xs"><thead><tr class="text-left text-slate-400 border-b border-slate-200">'
            . '<th class="py-2 pr-2">用户名</th><th class="py-2 pr-2">状态</th><th class="py-2 pr-2">创建时间</th><th class="py-2">操作</th></tr></thead><tbody>';
        foreach ($__admins as $__ad) {
            $__au = (string) $__ad['username'];
            $__on = !empty($__ad['enabled']);
            echo '<tr class="border-b border-slate-100">'
                . '<td class="py-2 pr-2 font-medium">' . e($__au) . ($__au === $__me ? ' <span class="text-blue-500 text-[10px]">(你)</span>' : '') . '</td>'
                . '<td class="py-2 pr-2">' . ($__on ? '<span class="text-emerald-600">启用</span>' : '<span class="text-slate-400">禁用</span>') . '</td>'
                . '<td class="py-2 pr-2 text-slate-500">' . e((string) $__ad['created_at']) . '</td>'
                . '<td class="py-2 whitespace-nowrap flex flex-wrap gap-2">'
                . '<form method="post" class="m-0" onsubmit="return miniConfirm(\'确认修改 ' . e($__au) . ' 的密码？\');">'
                . '<input type="hidden" name="do" value="admin_change"><input type="hidden" name="target_user" value="' . e($__au) . '">'
                . '<input name="target_pass" type="password" placeholder="新密码" class="' . ic() . ' w-28" required minlength="6">'
                . '<button class="' . bc('sm-ghost') . '">改密</button></form>'
                . '<form method="post" class="m-0" onsubmit="return miniConfirm(\'确认切换 ' . e($__au) . ' 的启用状态？\');">'
                . '<input type="hidden" name="do" value="admin_toggle"><input type="hidden" name="target_user" value="' . e($__au) . '">'
                . '<button class="' . bc('sm-ghost') . '">' . ($__on ? '禁用' : '启用') . '</button></form>'
                . ($__au === 'admin' ? '' :
                   '<form method="post" class="m-0" onsubmit="return miniConfirm(\'确认删除管理员 ' . e($__au) . '？此操作不可恢复。\');">'
                   . '<input type="hidden" name="do" value="admin_remove"><input type="hidden" name="target_user" value="' . e($__au) . '">'
                   . '<button class="' . bc('sm-ghost') . '">删除</button></form>')
                . '</td></tr>';
        }
        echo '</tbody></table></div>'
            . '<div class="pt-4 border-t border-slate-100">'
            . '<div class="text-xs font-semibold text-slate-700 mb-2">＋ 添加管理员</div>'
            . '<form method="post" class="flex flex-wrap items-end gap-3">'
            . '<input type="hidden" name="do" value="admin_add">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">用户名</label><input name="new_user" placeholder="3-32位字母数字" class="' . ic() . ' w-44" required minlength="3" maxlength="32" pattern="[a-zA-Z0-9_.-]+"></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">密码</label><input name="new_pass" type="password" placeholder="至少6位" class="' . ic() . ' w-44" required minlength="6"></div>'
            . '<button class="' . bc() . '">添加</button></form></div></div>'
            . '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">修改我的密码</h2>'
            . '<form method="post" class="flex flex-wrap items-end gap-3">'
            . '<input type="hidden" name="do" value="password">'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">当前密码</label><input name="old" type="password" placeholder="当前密码" class="' . ic() . ' w-48" required></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">新密码</label><input name="new" type="password" placeholder="新密码" class="' . ic() . ' w-48" required></div>'
            . '<div><label class="block text-xs text-slate-500 mb-1.5">确认新密码</label><input name="confirm" type="password" placeholder="确认新密码" class="' . ic() . ' w-48" required></div>'
            . '<button class="' . bc() . '">修改</button></form></div>';
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-4 pl-3 border-l-4 border-blue-600">数据维护</h2>'
            . '<div class="flex flex-wrap items-center gap-3">'
            . '<form method="post" class="m-0"><button class="' . bc('ghost') . '" name="do" value="clear_cache">清除缓存</button></form>'
            . '<form method="post" class="m-0"><button class="' . bc('ghost') . '" name="do" value="backup">打包备份 storage</button></form>'
            . '</div>'
            . '<div class="mt-5 pt-5 border-t border-slate-100"><label class="block text-xs text-slate-500 mb-2">恢复备份（上传 ZIP，二次确认后覆盖 storage/）</label>'
            . '<form method="post" enctype="multipart/form-data" onsubmit="return miniConfirm(\'恢复将覆盖现有数据，确认继续？\')" class="flex flex-wrap items-center gap-3">'
            . '<input type="hidden" name="do" value="restore"><input type="file" name="restore" accept=".zip" required class="text-sm">'
            . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="confirm_restore" value="1" required class="w-4 h-4 accent-blue-600"> 我已确认覆盖</label>'
            . '<button class="' . bc('danger') . '">恢复</button></form></div></div>';
        echo '</div>'; // panel system 结束
        // ===== 系统规则标签：storage/config/rules.json 可视化编辑 =====
        // 规则按语义拆到两个标签，但同属一个 form：隐藏标签里的字段仍会随表单提交（坑库 K8）。
        // 表单字段由 Rules::all() 的生效规则结构自动生成；新增规则分组/字段无需改代码。
        echo '<form method="post"><input type="hidden" name="do" value="save_rules">';
        $__ruleTabs = [
            'rules'     => ['site_profile', 'seo', 'content', 'ai_prompts', 'nav', 'hub_labels'],
            'rules_law' => ['compliance'],
        ];
        $__saveBar = '<div class="bg-white rounded-xl border border-slate-200 p-4 mb-5 shadow-sm flex flex-wrap items-center justify-between gap-3">'
            . '<span class="text-xs text-slate-400">规则保存后立即生效：前台 head / 导航 / 结构化数据、发布前检查与所有 AI 生成端点都从此处读取，无需改代码。两个规则标签同属一个表单。</span>'
            . '<button class="' . bc('ok') . '">保存系统规则</button></div>';
        foreach ($__ruleTabs as $__tabKey => $__gks) {
        echo '<div class="mini-tab-panel" data-panel="' . $__tabKey . '" style="display:none">';
        $__ruleGroups = [
            'site_profile' => ['title'=>'🪪 站点画像', 'desc'=>'语言、时区、主题色、默认分享图。语言留空时自动取站点配置的 default_lang。'],
            'seo'          => ['title'=>'🔍 SEO 输出规则', 'desc'=>'robots、og:type 取值、页面时间、结构化数据补充、页面类型判定。'],
            'content'      => ['title'=>'📝 正文规范', 'desc'=>'正文格式、发布前检查的违规检测正则、AI 输出正文时必须遵守的细则。'],
            'ai_prompts'   => ['title'=>'🤖 AI 全局提示词', 'desc'=>'自动注入所有 AI 生成端点的全局规则与正文格式前后缀。'],
            'compliance'   => ['title'=>'⚖️ 广告法合规', 'desc'=>'禁用词表、检测正则、规则兜底替换词与合规细则；同时注入所有 AI 生成端点，命中只提醒不阻断。'],
            'nav'          => ['title'=>'🧭 导航规则', 'desc'=>'栏目按内容索引自动筛选；items 为 JSON 数组，可增删栏目与改标签。'],
            'hub_labels'   => ['title'=>'🏷️ 首页栏目标签', 'desc'=>'首页各内容区块的可访问名称，按内容类型键名映射。'],
        ];
        foreach ($__gks as $__gk) {
            $__gm = $__ruleGroups[$__gk] ?? ['title' => $__gk, 'desc' => ''];
            $__fields = \Mini\Rules::get($__gk, []);
            if (!is_array($__fields)) { continue; }
            echo '<div class="bg-white rounded-xl border border-slate-200 p-5 mb-5 shadow-sm">'
               . '<h2 class="text-sm font-semibold text-slate-800 m-0 mb-2 pl-3 border-l-4 border-blue-600">' . e($__gm['title']) . '</h2>'
               . '<p class="text-xs text-slate-400 mb-4">' . e($__gm['desc']) . '</p>';
            foreach ($__fields as $__fk => $__fv) {
                // *_note 是只读说明字段，不参与编辑
                if (strpos((string) $__fk, '_note') !== false) { continue; }
                $__name  = 'r[' . $__gk . '][' . $__fk . ']';
                $__tname = 'rt[' . $__gk . '][' . $__fk . ']';
                echo '<div class="mb-4"><label class="block text-xs font-medium text-slate-500 mb-1.5">' . e((string) $__fk) . '</label>';
                if (is_bool($__fv)) {
                    echo '<input type="hidden" name="' . $__name . '" value="0">'
                       . '<label class="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" name="' . $__name . '" value="1"'
                       . ($__fv ? ' checked' : '') . ' class="w-4 h-4 accent-blue-600"> 启用</label>';
                } elseif (is_array($__fv)) {
                    $__hasNested = false;
                    foreach ($__fv as $__vv) { if (is_array($__vv)) { $__hasNested = true; break; } }
                    $__isList = $__fv === [] || array_keys($__fv) === range(0, count($__fv) - 1);
                    if ($__hasNested) {
                        echo '<textarea name="' . $__name . '" rows="10" class="' . ic() . ' font-mono text-xs">'
                           . e((string) json_encode($__fv, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea>'
                           . '<input type="hidden" name="' . $__tname . '" value="json">'
                           . '<p class="text-xs text-slate-400 mt-1">JSON 数组，保存时校验格式；增删栏目后可到前台导航验证。</p>';
                    } elseif ($__isList) {
                        echo '<textarea name="' . $__name . '" rows="' . min(8, max(3, count($__fv) + 1)) . '" class="' . ic() . ' font-mono text-xs">'
                           . e(implode("\n", array_map(static function ($x) { return is_scalar($x) ? (string) $x : ''; }, $__fv))) . '</textarea>'
                           . '<input type="hidden" name="' . $__tname . '" value="list">'
                           . '<p class="text-xs text-slate-400 mt-1">每行一条；正则需为合法 PHP 正则（含分隔符与修饰符）。</p>';
                    } else {
                        foreach ($__fv as $__mk => $__mv) {
                            echo '<div class="flex items-center gap-2 mb-2"><span class="text-xs text-slate-400 w-24 shrink-0">' . e((string) $__mk) . '</span>'
                               . '<input name="' . $__name . '[' . e((string) $__mk) . ']" class="' . ic() . '" value="' . e((string) $__mv) . '"></div>';
                        }
                        echo '<input type="hidden" name="' . $__tname . '" value="map">';
                    }
                } else {
                    echo '<input name="' . $__name . '" class="' . ic() . '" value="' . e((string) $__fv) . '">';
                }
                echo '</div>';
            }
            echo '</div>';
        }
        echo $__saveBar;
        echo '</div>'; // 当前规则标签 panel 结束
        }
        echo '</form>';
        // 所属行业：标准门类 / 自定义输入切换，以及一键采用系统建议门类
        echo '<script>(function(){'
           . 'var s=document.getElementById("c_industry_sel"),t=document.getElementById("c_industry_text"),n=document.getElementById("c_industry_note"),b=document.getElementById("ind_use_standard");'
           . 'if(!s)return;'
           . 'function sync(){var on=(s.value==="__custom__");if(t)t.style.display=on?"block":"none";if(n)n.style.display=on?"block":"none";}'
           . 's.addEventListener("change",function(){sync();if(s.value==="__custom__"&&t)t.focus();});'
           . 'if(b)b.addEventListener("click",function(){var v=b.getAttribute("data-standard")||"";if(!v)return;for(var i=0;i<s.options.length;i++){if(s.options[i].value===v){s.selectedIndex=i;break;}}sync();});'
           . 'sync();})();</script>';
        // 标签切换：用 inline style 控制显示，不依赖 Tailwind hidden class；记住上次所在标签
        echo '<script>(function(){'
            . 'var nav=document.getElementById("miniSettingsTabs");'
            . 'var btns=nav?nav.querySelectorAll("button[data-tab]"):[];'
            . 'var panels=document.querySelectorAll(".mini-tab-panel");'
            . 'if(!nav||!btns.length||!panels.length)return;'
            . 'function show(name){'
            . 'panels.forEach(function(p){p.style.display=(p.getAttribute("data-panel")===name)?"":"none";});'
            . 'btns.forEach(function(b){var on=b.getAttribute("data-tab")===name;'
            . 'b.className=on?"px-3 py-2 rounded-lg text-sm bg-blue-600 text-white shadow-sm":"px-3 py-2 rounded-lg text-sm text-slate-500 hover:bg-slate-50";});'
            . 'try{sessionStorage.setItem("miniSettingsTab",name);}catch(e){}'
            . '}'
            . 'btns.forEach(function(b){b.addEventListener("click",function(){show(b.getAttribute("data-tab"));});});'
            . 'var urlTab=new URLSearchParams(location.search).get("tab")||"";'
            . 'var last="site";if(urlTab){last=urlTab;}else{try{last=sessionStorage.getItem("miniSettingsTab")||"site";}catch(e){}}'
            . 'var ok=false;btns.forEach(function(b){if(b.getAttribute("data-tab")===last)ok=true;});if(!ok)last="site";'
            . 'show(last);'
            . '})();</script>';
        footerHtml();
