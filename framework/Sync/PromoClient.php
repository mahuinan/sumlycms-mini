<?php

namespace Mini\Sync;

use Mini\FileWriter;
use Mini\GeoFaq;
use Mini\License\LicenseManager;
use Mini\License\LicenseStorage;
use Mini\License\LicenseVerifier;
use Mini\MarkdownFrontmatter;

/**
 * 把本站点数据推送到 sumly.cn 推广平台。
 * 开关保存在 config/promo.json，默认关闭；推送失败只返回结果，不影响站点运行。
 */
final class PromoClient
{
    const PUSH_URL = 'https://sumly.cn/api/sync/push.php';
    const REPORT_URL = 'https://sumly.cn/api/sync/report.php';

    private $config;

    public function __construct($config)
    {
        // 后台传 Config 对象，CLI/探针可能传关联数组，两种都收。
        if (is_object($config) && method_exists($config, 'get')) {
            $config = ['site' => $config->get('site')];
        }
        $this->config = is_array($config) ? $config : [];
    }

    /** @return array{enabled:bool,last_push_at:string,last_result:string,last_error:string} */
    public function settings()
    {
        $raw = json_decode(FileWriter::read('config', 'promo.json'), true);
        if (!is_array($raw)) {
            $raw = [];
        }
        return [
            'enabled' => !empty($raw['enabled']),
            'last_push_at' => (string) (isset($raw['last_push_at']) ? $raw['last_push_at'] : ''),
            'last_result' => (string) (isset($raw['last_result']) ? $raw['last_result'] : ''),
            'last_error' => (string) (isset($raw['last_error']) ? $raw['last_error'] : ''),
        ];
    }

    public function saveSettings($patch)
    {
        $s = $this->settings();
        foreach ($patch as $k => $v) {
            if (array_key_exists($k, $s)) {
                $s[$k] = $v;
            }
        }
        FileWriter::writeJson('config', 'promo.json', $s);
        return $s;
    }

    /** 仅商业授权且有有效许可证的站点可同步 */
    public function eligible()
    {
        $lm = new LicenseManager();
        $st = $lm->status();
        return !empty($st['valid']);
    }

    /** @return array 成功时含 success=true 与平台返回字段 */
    public function push()
    {
        $body = $this->requestBody();
        $res = $this->post(self::PUSH_URL, $body);
        $this->record($res);
        return $res;
    }

    /** @return array */
    public function report()
    {
        $body = $this->requestBody();
        unset($body['payload']);
        return $this->post(self::REPORT_URL, $body);
    }

    private function record($res)
    {
        $ok = !empty($res['success']);
        $this->saveSettings([
            'last_push_at' => date('c'),
            'last_result' => $ok ? 'ok' : (string) (isset($res['code']) ? $res['code'] : 'failed'),
            'last_error' => $ok ? '' : (string) (isset($res['message']) ? $res['message'] : ''),
        ]);
    }

    private function requestBody()
    {
        $storage = new LicenseStorage();
        $inst = $storage->installation();
        $lic = $storage->license();
        if (!is_array($lic)) {
            $lic = [];
        }

        $ts = date('c');
        $nonce = strtoupper(md5(microtime(true) . '|' . mt_rand() . '|' . $inst['installation_id']));
        $domain = strtolower((string) (isset($lic['licensed_domain']) ? $lic['licensed_domain'] : ''));
        if ($domain === '') {
            $domain = (string) (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');
        }
        $signData = [
            'license_id' => (string) (isset($lic['license_id']) ? $lic['license_id'] : ''),
            'installation_id' => $inst['installation_id'],
            'licensed_domain' => $domain,
            'current_host' => $domain,
            'timestamp' => $ts,
            'nonce' => $nonce,
        ];
        $signature = LicenseVerifier::signInstallation($signData, $inst['install_secret_key']);

        return [
            'installation_id' => $inst['installation_id'],
            'domain' => $domain,
            'site_name' => (string) (isset($this->config['site']['name']) ? $this->config['site']['name'] : ''),
            'timestamp' => $ts,
            'nonce' => $nonce,
            'license' => $lic,
            'install_public_key' => $inst['install_public_key'],
            'signature' => $signature,
            'payload' => $this->payload($domain),
        ];
    }

    private function payload($domain)
    {
        $site = is_array(isset($this->config['site']) ? $this->config['site'] : null) ? $this->config['site'] : [];
        $company = is_array(isset($site['company']) ? $site['company'] : null) ? $site['company'] : [];
        $base = 'https://' . $domain . '/';

        $pages = [];
        $dir = dirname(dirname(__DIR__)) . '/storage/content';
        $files = glob($dir . '/*.md');
        if (!is_array($files)) {
            $files = [];
        }
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $doc = MarkdownFrontmatter::parse($raw);
            $meta = is_array(isset($doc['meta']) ? $doc['meta'] : null) ? $doc['meta'] : [];
            $body = (string) (isset($doc['body']) ? $doc['body'] : '');
            $slug = (string) (isset($meta['slug']) ? $meta['slug'] : basename($file, '.md'));
            $url = $base . ($slug === 'home' ? '' : rawurlencode($slug));
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags($body)));
            $text = mb_substr($text, 0, 4000);
            $pages[] = [
                'page_url' => $url,
                'page_hash' => md5($url . '|' . $text),
                'title' => (string) (isset($meta['title']) ? $meta['title'] : $slug),
                'description' => (string) (isset($meta['summary']) ? $meta['summary'] : ''),
                'content_text' => $text,
                'keywords' => (string) (isset($meta['geo_keywords']) ? $meta['geo_keywords'] : ''),
                'json_ld' => '',
            ];
        }

        $faqs = [];
        $faqCfg = GeoFaq::config($site);
        $items = is_array(isset($faqCfg['items']) ? $faqCfg['items'] : null) ? $faqCfg['items'] : [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['enabled'])) {
                continue;
            }
            $q = trim((string) (isset($item['question']) ? $item['question'] : (isset($item['q']) ? $item['q'] : '')));
            $a = trim((string) (isset($item['answer']) ? $item['answer'] : (isset($item['a']) ? $item['a'] : '')));
            if ($q === '' || $a === '') {
                continue;
            }
            $faqs[] = ['question' => $q, 'answer' => $a, 'hash' => md5($q . "\n" . $a)];
        }

        return ['company' => $company, 'pages' => $pages, 'faqs' => $faqs];
    }

    private function post($url, $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body = '';
        $curlError = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $json,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_FOLLOWLOCATION => false,
                ]);
                $raw = curl_exec($ch);
                if (is_string($raw)) {
                    $body = $raw;
                } else {
                    $curlError = (string) curl_error($ch);
                }
                if (PHP_VERSION_ID < 80000) {
                    curl_close($ch);
                }
            }
        }
        if ($body === '' && function_exists('stream_context_create')) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n",
                    'content' => $json,
                    'timeout' => 30,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $raw = @file_get_contents($url, false, $ctx);
            if (is_string($raw)) {
                $body = $raw;
            }
        }
        if ($body === '') {
            $hint = stripos($curlError, 'certificate') !== false ? '推广平台证书校验失败，请检查证书是否有效' : '推广平台无响应';
            return ['success' => false, 'code' => stripos($curlError, 'certificate') !== false ? 'SSL_CERT_ERROR' : 'NETWORK_ERROR', 'message' => $hint];
        }
        $res = json_decode($body, true);
        if (!is_array($res)) {
            return ['success' => false, 'code' => 'BAD_RESPONSE', 'message' => '推广平台返回格式异常'];
        }
        return $res;
    }
}
