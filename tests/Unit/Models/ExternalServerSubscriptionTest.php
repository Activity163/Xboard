<?php

namespace Tests\Unit\Models;

use App\Models\Server;
use App\Models\User;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Services\NodeShareLinkParser;
use App\Services\ServerService;
use PHPUnit\Framework\TestCase;

class ExternalServerSubscriptionTest extends TestCase
{
    private const SAMPLE_LINK = 'vless://842697d5-422f-441b-8d4d-d38160b2e0ab@141.101.113.26:8443?security=tls&type=ws&ech=cloudflare-ech.com%2Bhttps%3A%2F%2Fdns.alidns.com%2Fdns-query&host=xql.xql.de5.net&fp=chrome&sni=xql.xql.de5.net&path=%2Fproxyip%3DProxyIP.JP.CMLiussss.net&encryption=none&alpn=#CF%E5%AE%98%E6%96%B9%E4%BC%98%E9%80%8986';

    private function makeServer(array $overrides = []): Server
    {
        $parsed = (new NodeShareLinkParser())->parse(self::SAMPLE_LINK);
        $server = new Server();
        $server->forceFill(array_merge([
            'type' => $parsed['type'],
            'name' => $parsed['name'],
            'host' => $parsed['host'],
            'port' => $parsed['port'],
            'server_port' => $parsed['server_port'],
            'node_source' => Server::SOURCE_EXTERNAL,
            'external_password' => $parsed['external_password'],
            'rate' => 0,
            'rate_time_enable' => false,
        ], $overrides['attrs'] ?? []));
        $server->setAttribute('protocol_settings', $overrides['protocol_settings'] ?? $parsed['protocol_settings']);
        return $server;
    }

    public function test_protocol_settings_cast_keeps_doh_url_and_ws_fields(): void
    {
        $server = $this->makeServer();
        $ps = $server->protocol_settings;

        $this->assertTrue(data_get($ps, 'tls_settings.ech.enabled'));
        $this->assertSame('cloudflare-ech.com', data_get($ps, 'tls_settings.ech.query_server_name'));
        $this->assertSame('https://dns.alidns.com/dns-query', data_get($ps, 'tls_settings.ech.doh_url'));
        $this->assertSame('/proxyip=ProxyIP.JP.CMLiussss.net', data_get($ps, 'network_settings.path'));
        $this->assertSame('xql.xql.de5.net', data_get($ps, 'network_settings.headers.Host'));
        $this->assertSame('chrome', data_get($ps, 'utls.fingerprint'));
    }

    public function test_subscription_uses_fixed_credential_for_external_and_user_uuid_for_local(): void
    {
        $user = (new User())->forceFill(['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']);

        $external = $this->makeServer();
        $formatted = ServerService::formatSubscriptionServer($external, $user);
        $this->assertSame('842697d5-422f-441b-8d4d-d38160b2e0ab', $formatted['password']);
        $this->assertTrue($external->isExternal());
        $this->assertSame(Server::STATUS_EXTERNAL, $external->available_status);
        $this->assertSame(1, $external->is_online);

        $local = $this->makeServer(['attrs' => ['node_source' => Server::SOURCE_LOCAL, 'external_password' => null]]);
        $formattedLocal = ServerService::formatSubscriptionServer($local, $user);
        $this->assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $formattedLocal['password']);
        $this->assertFalse($local->isExternal());
    }

    public function test_strip_unsupported_features_spares_external_nodes(): void
    {
        $externalArr = [
            'type' => 'vless',
            'node_source' => Server::SOURCE_EXTERNAL,
            'protocol_settings' => [
                'multiplex' => ['enabled' => true],
                'tls_settings' => ['ech' => ['enabled' => true]],
            ],
        ];
        $kept = ServerService::stripUnsupportedClientFeatures($externalArr);
        $this->assertTrue(data_get($kept, 'protocol_settings.tls_settings.ech.enabled'));
        $this->assertTrue(data_get($kept, 'protocol_settings.multiplex.enabled'));

        $localArr = $externalArr;
        $localArr['node_source'] = Server::SOURCE_LOCAL;
        $stripped = ServerService::stripUnsupportedClientFeatures($localArr);
        $this->assertFalse(data_get($stripped, 'protocol_settings.tls_settings.ech.enabled'));
        $this->assertFalse(data_get($stripped, 'protocol_settings.multiplex.enabled'));
    }

    public function test_general_link_round_trips_fixed_uuid_ech_and_path(): void
    {
        $user = (new User())->forceFill(['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']);
        $serverArr = ServerService::formatSubscriptionServer($this->makeServer(), $user);
        $uri = trim(General::buildVless($serverArr['password'], $serverArr));

        $this->assertStringStartsWith('vless://842697d5-422f-441b-8d4d-d38160b2e0ab@141.101.113.26:8443?', $uri);
        $this->assertStringContainsString('ech=cloudflare-ech.com%2Bhttps%3A%2F%2Fdns.alidns.com%2Fdns-query', $uri);
        $this->assertStringContainsString('path=%2Fproxyip%3DProxyIP.JP.CMLiussss.net', $uri);

        parse_str(parse_url($uri, PHP_URL_QUERY), $q);
        $this->assertSame('cloudflare-ech.com+https://dns.alidns.com/dns-query', $q['ech']);
        $this->assertSame('/proxyip=ProxyIP.JP.CMLiussss.net', $q['path']);
        $this->assertSame('xql.xql.de5.net', $q['host']);
        $this->assertSame('xql.xql.de5.net', $q['sni']);
        $this->assertSame('chrome', $q['fp']);
        $this->assertSame('tls', $q['security']);
        $this->assertSame('ws', $q['type']);
        $this->assertSame('none', $q['encryption']);
        $this->assertSame('CF官方优选86', rawurldecode(parse_url($uri, PHP_URL_FRAGMENT)));
    }

    public function test_clash_meta_output_contains_fixed_uuid_and_ech_opts(): void
    {
        $user = (new User())->forceFill(['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']);
        $serverArr = ServerService::formatSubscriptionServer($this->makeServer(), $user);
        $proxy = ClashMeta::buildVless($serverArr['password'], $serverArr);

        $this->assertSame('842697d5-422f-441b-8d4d-d38160b2e0ab', $proxy['uuid']);
        $this->assertSame('141.101.113.26', $proxy['server']);
        $this->assertSame(8443, $proxy['port']);
        $this->assertTrue($proxy['tls']);
        $this->assertSame('xql.xql.de5.net', $proxy['servername']);
        $this->assertSame('ws', $proxy['network']);
        $this->assertSame('/proxyip=ProxyIP.JP.CMLiussss.net', $proxy['ws-opts']['path']);
        $this->assertSame('xql.xql.de5.net', $proxy['ws-opts']['headers']['Host']);
        $this->assertSame('chrome', $proxy['client-fingerprint']);
        $this->assertSame('cloudflare-ech.com', $proxy['ech-opts']['query-server-name']);
        $this->assertTrue($proxy['ech-opts']['enable']);
    }
}
