<?php
if (!defined('MINI_ADMIN_VIEW_ENTRY')) { http_response_code(403); exit; }
        headerHtml('dashboard');
        echo '<div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">'
            . '<h2 class="text-sm font-semibold text-slate-800 mb-4 pl-3 border-l-4 border-blue-600">GEO 端点实时预览（与线上同源生成）</h2>'
            . '<pre class="bg-slate-900 text-blue-300 p-4 rounded-lg overflow-auto text-xs max-h-80 leading-relaxed">' . e($text) . '</pre></div>';
        footerHtml();
