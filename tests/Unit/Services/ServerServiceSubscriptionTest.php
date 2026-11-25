<?php

namespace Tests\Unit\Services;

use App\Services\ServerService;
use PHPUnit\Framework\TestCase;

class ServerServiceSubscriptionTest extends TestCase
{
    private function node(string $type, bool $mux, bool $ech): array
    {
        return [
            'type' => $type,
            'protocol_settings' => [
                'multiplex' => ['enabled' => $mux, 'protocol' => 'yamux'],
                'tls_settings' => ['server_name' => 'a.example.com', 'ech' => ['enabled' => $ech, 'config' => 'AEX...']],
            ],
        ];
    }

    public function test_multiplex_and_ech_are_not_sent_for_xrayr_nodes(): void
    {
        foreach (['vmess', 'vless'] as $type) {
            $server = ServerService::stripUnsupportedClientFeatures($this->node($type, true, true));

            $this->assertFalse(data_get($server, 'protocol_settings.multiplex.enabled'), $type);
            $this->assertFalse(data_get($server, 'protocol_settings.tls_settings.ech.enabled'), $type);
            // 其余设置保持原样
            $this->assertSame('yamux', data_get($server, 'protocol_settings.multiplex.protocol'));
            $this->assertSame('a.example.com', data_get($server, 'protocol_settings.tls_settings.server_name'));
        }
    }

    public function test_nodes_without_these_features_are_untouched(): void
    {
        $node = $this->node('vless', false, false);
        $this->assertSame($node, ServerService::stripUnsupportedClientFeatures($node));

        $bare = ['type' => 'vmess', 'protocol_settings' => ['tls' => 1]];
        $this->assertSame($bare, ServerService::stripUnsupportedClientFeatures($bare));
    }

    public function test_other_node_types_are_untouched(): void
    {
        $node = $this->node('shadowsocks', true, true);
        $this->assertSame($node, ServerService::stripUnsupportedClientFeatures($node));
    }
}
