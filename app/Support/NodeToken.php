<?php

namespace App\Support;

/**
 * 节点通信密钥的提取与比较。
 *
 * 密钥优先从请求头 `X-Node-Token` 读取（XrayR 1.3 起的 `ApiConfig.TokenInHeader`），
 * 回退到 `token` 查询参数（更早的版本）。查询参数会把密钥写进 URL，进而进入
 * 访问日志、反向代理与 CDN 的记录；请求头不会，所以节点一旦支持就应该走请求头。
 *
 * 两个方法都是纯函数，不依赖框架，便于单元测试覆盖边界。
 */
final class NodeToken
{
    public const HEADER = 'X-Node-Token';

    /**
     * 依次从请求头、查询参数取第一个非空字符串。
     *
     * 非字符串（例如 `token[]=a`）一律视为未提供：既避免数组参与比较，
     * 也让畸形请求走"密钥无效"这一条路径，而不是抛出类型错误。
     */
    public static function fromRequest(mixed $header, mixed $query): ?string
    {
        foreach ([$header, $query] as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $candidate = trim($candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 常量时间比较，避免按字节比较带来的时序差异；
     * 面板未生成密钥或请求未携带密钥时一律不通过。
     */
    public static function matches(?string $presented, mixed $expected): bool
    {
        if ($presented === null || !is_string($expected) || $expected === '') {
            return false;
        }

        return hash_equals($expected, $presented);
    }
}
