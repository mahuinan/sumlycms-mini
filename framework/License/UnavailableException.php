<?php

namespace Mini\License;

/**
 * 运行环境能力不足时抛出（缺 Sodium 扩展、缺 OpenSSL 等）。
 *
 * 与「签名校验不通过」是两回事：前者说明这台机器验不了，
 * 后者说明授权本身有问题。两者在后台需要区分显示。
 */
class UnavailableException extends \RuntimeException
{
}