<?php
declare(strict_types=1);

namespace Mini\License;

/**
 * 本地授权状态判定：不联网、不查库，按签名许可证 + 同步快照离线生效。
 */
final class LicenseStatus
{
    /**
     * @param array<string,mixed>|null $license
     * @param array<string,mixed> $runtime
     * @return array<string,mixed>
     */
    public static function evaluate(
        ?array $license,
        array $runtime,
        string $host,
        bool $signatureVerified,
        DomainNormalizer $normalizer
    ): array {
        $base = [
            'state' => 'none',
            'valid' => false,
            'label' => '未授权',
            'reason' => '尚未激活',
            'domain' => '',
            'host' => $normalizer->normalize($host),
            'expires_at' => null,
            'days_left' => null,
            'license_type' => '',
            'license_id' => '',
            'features' => [],
        ];
        if (!is_array($license) || $license === []) {
            return $base;
        }

        $base['license_id'] = (string) ($license['license_id'] ?? '');
        $base['license_type'] = (string) ($license['license_type'] ?? '');
        $base['domain'] = (string) ($license['licensed_domain'] ?? '');
        $base['expires_at'] = $license['expires_at'] ?? null;
        $base['features'] = is_array($license['features'] ?? null) ? $license['features'] : [];

        if (!$signatureVerified) {
            return array_replace($base, [
                'state' => 'invalid_signature',
                'label' => '许可证无效',
                'reason' => '签名校验失败，授权不生效',
            ]);
        }
        if ((string) ($license['product'] ?? '') !== 'sumlycms-mini') {
            return array_replace($base, [
                'state' => 'wrong_product',
                'label' => '许可证无效',
                'reason' => '产品标识不匹配',
            ]);
        }

        $override = (string) ($runtime['status_override'] ?? '');
        $state = $override !== '' ? $override : (string) ($license['status'] ?? '');
        if (in_array($state, ['revoked', 'suspended'], true)) {
            return array_replace($base, [
                'state' => $state,
                'label' => $state === 'revoked' ? '已吊销' : '已暂停',
                'reason' => '授权中心已停止该授权',
            ]);
        }

        if ($base['host'] !== '' && $base['domain'] !== ''
            && !$normalizer->isCovered($base['host'], $base['domain'])) {
            return array_replace($base, [
                'state' => 'domain_mismatch',
                'label' => '域名不匹配',
                'reason' => '当前域名不在授权覆盖范围内',
            ]);
        }

        // 永久授权：长期离线有效，直到同步到 revoked/suspended
        if ($base['license_type'] === 'perpetual') {
            return array_replace($base, [
                'state' => 'active',
                'valid' => true,
                'label' => '永久授权有效',
                'reason' => '本地签名有效',
            ]);
        }

        $expTs = is_string($base['expires_at']) && $base['expires_at'] !== ''
            ? strtotime($base['expires_at']) : false;
        if ($expTs !== false) {
            $now = time();
            $base['days_left'] = max(0, (int) ceil(($expTs - $now) / 86400));
            if ($now > $expTs) {
                $grace = (int) ($license['grace_days'] ?? 7);
                if ($now <= $expTs + $grace * 86400) {
                    return array_replace($base, [
                        'state' => 'grace',
                        'valid' => true,
                        'label' => '宽限期内',
                        'reason' => '授权已过期，但仍在 ' . $grace . ' 天宽限期内',
                    ]);
                }
                return array_replace($base, [
                    'state' => 'expired',
                    'label' => '已过期',
                    'reason' => '授权已过期且超出宽限期',
                ]);
            }
        }

        if ($state === 'expired') {
            return array_replace($base, [
                'state' => 'expired',
                'label' => '已过期',
                'reason' => '授权中心标记为已过期',
            ]);
        }

        return array_replace($base, [
            'state' => 'active',
            'valid' => true,
            'label' => '授权有效',
            'reason' => '本地签名有效',
        ]);
    }
}
