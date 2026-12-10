<?php
declare(strict_types=1);

namespace Mini\Update;

/**
 * 版本真源（随更新包一起覆盖）。
 *
 * 发布新版本时只改本文件的 CURRENT，其余逻辑不动；
 * 更新包安装后本文件被覆盖，后台版本号即自动变成新版本。
 */
final class Version
{
    /** 产品标识：manifest.product 必须与此一致，防止误装完整版/其它产品的包 */
    public const PRODUCT = 'sumlycms-mini';

    /** 更新通道 */
    public const CHANNEL = 'stable';

    /** 当前程序版本（语义化版本） */
    public const CURRENT = '1.0.22';
}
